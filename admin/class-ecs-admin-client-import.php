<?php
/**
 * Klantimport — beheerpagina waarmee shopmanagers een WP All Import-run
 * starten en de voortgang live volgen.
 *
 * Werking:
 *   - De knop roept de trigger-URL van de import aan (wp-load.php?action=trigger).
 *     Daarmee zet WP All Import de import alleen klaar; het echte werk doet
 *     een server-cron die elke 1–2 minuten de PROCESSING-URL van de import
 *     aanroept (Scheduling Options > manual cron). Zonder die cron blijft de
 *     import in de wachtrij staan.
 *   - De capability `run_client_import` wordt on the fly toegekend via
 *     `user_has_cap` aan de ingestelde rollen en aan beheerders. Er wordt
 *     niets in de database opgeslagen.
 *   - De voortgang komt uit {$wpdb->prefix}pmxi_imports en wordt elke paar
 *     seconden via admin-ajax opgehaald zolang er een run loopt.
 *
 * Kolommen in pmxi_imports (gecontroleerd tegen WP All Import Pro 5.1.0):
 *   - `imported` is created + updated; overgeslagen records tellen daar NIET
 *     in mee. "Verwerkt" is daarom imported + skipped, net als WP All Import
 *     zelf rekent om te bepalen of een run klaar is.
 *   - `count` is het totaal aantal records in de feed. Na een trigger staat
 *     hier nog het totaal van de vorige run, tot de eerste processing-aanroep
 *     de feed opnieuw telt.
 *   - Datums worden in UTC weggeschreven.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Admin_Client_Import {

	/** Capability voor pagina, trigger en statusendpoint. */
	const CAPABILITY = 'run_client_import';

	const PAGE_SLUG = 'ecs-client-import';

	/** Query-arg waarmee de redirect na het starten een melding meegeeft. */
	const NOTICE_ARG = 'ecs_import';

	/** Pollinterval van de voortgangsbalk, in milliseconden. */
	const POLL_INTERVAL = 3000;

	/** @var string Hook-suffix van de beheerpagina, gevuld bij admin_menu. */
	private $page_hook = '';

	public function __construct() {
		add_filter( 'user_has_cap', array( $this, 'grant_capability' ), 10, 4 );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_ecs_run_client_import', array( $this, 'handle_run_import' ) );
		add_action( 'wp_ajax_ecs_client_import_status', array( $this, 'ajax_status' ) );
		add_action( 'wp_ajax_ecs_client_import_items', array( $this, 'ajax_items' ) );
	}

	/* --------------------------------------------------------
	 * Configuratie
	 * ------------------------------------------------------ */

	/**
	 * Instellingen van de klantimport. Per site aan te passen via de filter
	 * `ecs_client_import_config`, bijvoorbeeld vanuit een mu-plugin:
	 *
	 *     add_filter( 'ecs_client_import_config', function ( $config ) {
	 *         $config['import_id'] = 3;
	 *         return $config;
	 *     } );
	 *
	 * De import_key is standaard de cron-sleutel uit de instellingen van
	 * WP All Import zelf, zodat hij niet in de code hoeft te staan en meeloopt
	 * als hij daar opnieuw wordt gegenereerd.
	 */
	public static function config(): array {
		$defaults = array(
			'import_id'     => 1,
			'import_key'    => self::wpai_cron_key(),
			'trigger_file'  => 'wp-load.php',
			'roles'         => array( 'shop_manager' ),
			'menu_title'    => __( 'Product import', 'employer-credit-shop' ),
			'page_title'    => __( 'Import products', 'employer-credit-shop' ),
			'stall_minutes' => 5,
		);

		$config = apply_filters( 'ecs_client_import_config', $defaults );

		return wp_parse_args( is_array( $config ) ? $config : array(), $defaults );
	}

	private static function wpai_cron_key(): string {
		if ( ! class_exists( 'PMXI_Plugin' ) ) {
			return '';
		}
		try {
			return (string) PMXI_Plugin::getInstance()->getOption( 'cron_job_key' );
		} catch ( \Exception $e ) {
			// getOption() gooit een exception als de optie onbekend is.
			return '';
		}
	}

	/* --------------------------------------------------------
	 * Capability
	 * ------------------------------------------------------ */

	/**
	 * Geeft de ingestelde rollen en beheerders de capability, alleen voor de
	 * duur van de check. Er wordt niets in de database opgeslagen.
	 */
	public function grant_capability( array $allcaps, array $caps, array $args, $user ): array {
		if ( ! in_array( self::CAPABILITY, $caps, true ) || ! $user instanceof \WP_User ) {
			return $allcaps;
		}

		$roles = (array) self::config()['roles'];
		if ( array_intersect( $roles, (array) $user->roles ) || ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ self::CAPABILITY ] = true;
		}

		return $allcaps;
	}

	/* --------------------------------------------------------
	 * Menu & assets
	 * ------------------------------------------------------ */

	public function register_page(): void {
		$config = self::config();

		$this->page_hook = (string) add_menu_page(
			$config['page_title'],
			$config['menu_title'],
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-update',
			58
		);
	}

	/**
	 * Laat WordPress de melding-arg na het laden uit de adresbalk halen, zodat
	 * een refresh de "gestart"-melding niet opnieuw toont.
	 */
	public function removable_query_args( array $args ): array {
		$args[] = self::NOTICE_ARG;
		return $args;
	}

	public function enqueue_assets( string $hook ): void {
		if ( ! $this->page_hook || $hook !== $this->page_hook ) {
			return;
		}

		$status  = self::get_status();
		$running = $status && $status['running'];
		$started = 'started' === self::notice_key();

		wp_enqueue_style(
			'ecs-admin-client-import',
			ECS_PLUGIN_URL . 'assets/css/admin-client-import.css',
			array(),
			ECS_VERSION
		);
		wp_enqueue_script(
			'ecs-admin-client-import',
			ECS_PLUGIN_URL . 'assets/js/admin-client-import.js',
			array(),
			ECS_VERSION,
			true
		);
		wp_localize_script( 'ecs-admin-client-import', 'ecsClientImport', array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'ecs_client_import_status' ),
			'interval' => self::POLL_INTERVAL,
			'running'  => $running,
			// Direct na een geslaagde trigger ook pollen.
			'poll'     => $running || $started,
			'i18n'     => array(
				'phases'      => self::phase_labels(),
				/* translators: 1: records processed so far, 2: total records in the feed */
				'processed'   => __( 'Processed: %1$s of %2$s', 'employer-credit-shop' ),
				/* translators: 1: created, 2: updated, 3: skipped, 4: deleted record counts */
				'counts'      => __( 'Created: %1$s · Updated: %2$s · Skipped: %3$s · Deleted: %4$s', 'employer-credit-shop' ),
				/* translators: 1: created, 2: updated, 3: skipped, 4: deleted record counts */
				'finished'    => __( 'Import finished: %1$s created, %2$s updated, %3$s skipped, %4$s deleted.', 'employer-credit-shop' ),
				'stopped'     => __( 'The import stopped before it finished. Please contact your developer.', 'employer-credit-shop' ),
				'runLabel'    => __( 'Run import now', 'employer-credit-shop' ),
				'busyLabel'   => __( 'Import running…', 'employer-credit-shop' ),
				'statusError' => __( 'Could not load the import status.', 'employer-credit-shop' ),
			),
		) );
	}

	/* --------------------------------------------------------
	 * Pagina
	 * ------------------------------------------------------ */

	public function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'employer-credit-shop' ) );
		}

		$config  = self::config();
		$status  = self::get_status();
		$running = $status && $status['running'];

		$messages = array(
			'started' => array( 'success', __( 'Import started. It runs in the background and may take a few minutes.', 'employer-credit-shop' ) ),
			'running' => array( 'warning', __( 'An import is already running. Please wait until it finishes.', 'employer-credit-shop' ) ),
			'error'   => array( 'error', __( 'The import could not be started. Please contact your developer.', 'employer-credit-shop' ) ),
		);
		$message = $messages[ self::notice_key() ] ?? null;
		?>
		<div class="wrap" id="ecs-client-import">
			<h1><?php echo esc_html( $config['page_title'] ); ?></h1>

			<?php if ( $message ) : ?>
				<div class="notice notice-<?php echo esc_attr( $message[0] ); ?> is-dismissible"><p><?php echo esc_html( $message[1] ); ?></p></div>
			<?php endif; ?>

			<div id="ecs-import-notices" aria-live="polite"></div>

			<?php if ( ! class_exists( 'PMXI_Plugin' ) ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'WP All Import is not active.', 'employer-credit-shop' ); ?></p></div>
			<?php elseif ( ! $status ) : ?>
				<div class="notice notice-error inline"><p>
					<?php
					/* translators: %d: WP All Import import ID */
					printf( esc_html__( 'Import #%d not found.', 'employer-credit-shop' ), (int) $config['import_id'] );
					?>
				</p></div>
			<?php else : ?>
				<?php $this->render_status( $status, (int) $config['stall_minutes'] ); ?>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="ecs-run-import-form">
				<input type="hidden" name="action" value="ecs_run_client_import">
				<?php wp_nonce_field( 'ecs_run_client_import' ); ?>
				<?php
				submit_button(
					$running ? __( 'Import running…', 'employer-credit-shop' ) : __( 'Run import now', 'employer-credit-shop' ),
					'primary',
					'ecs-run-import',
					true,
					( $running || ! $status ) ? array( 'disabled' => 'disabled' ) : array()
				);
				?>
			</form>

			<?php if ( $status ) : ?>
				<div id="ecs-import-items">
					<?php $this->render_items( (int) $config['import_id'], $status ); ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Vier kolommen met de producten uit de laatste run. Ook gebruikt door het
	 * AJAX-endpoint, zodat het script de lijsten na afloop kan verversen.
	 */
	private function render_items( int $import_id, array $status ): void {
		$run = ECS_Client_Import_Log::get_run( $import_id );
		if ( ! $run ) {
			echo '<p class="description ecs-import-items__empty">' . esc_html__( 'The product lists appear here after the next import run.', 'employer-credit-shop' ) . '</p>';
			return;
		}

		$products = self::lookup_products( array_merge( $run['created'], $run['updated'], $run['skipped'], $run['missing'] ) );

		// "Verwijderd" toont zowel gewiste producten als producten die
		// WP All Import in plaats daarvan op concept heeft gezet; die laatste
		// bestaan nog, dus met link en hun huidige status.
		$removed = self::sort_items( array_merge(
			self::deleted_items( $run['deleted'] ),
			self::product_items( $run['missing'], $products, true )
		) );

		$columns = array(
			'created' => array( __( 'Created', 'employer-credit-shop' ), self::product_items( $run['created'], $products ) ),
			'updated' => array( __( 'Updated', 'employer-credit-shop' ), self::product_items( $run['updated'], $products ) ),
			'skipped' => array( __( 'Skipped', 'employer-credit-shop' ), self::product_items( $run['skipped'], $products ) ),
			'deleted' => array( __( 'Deleted', 'employer-credit-shop' ), $removed ),
		);

		// Niet elke reden om over te slaan geeft een product-ID door; toon het
		// verschil met de teller van WP All Import, maar alleen na afloop.
		$unlisted = $status['running'] ? 0 : max( 0, (int) $status['skipped'] - count( $columns['skipped'][1] ) );

		// WP All Import telt ook producten mee die al concept waren en die hij
		// elke run opnieuw op concept zet; die staan bewust niet in de lijst.
		$unlisted_removed = $status['running'] ? 0 : max( 0, (int) $status['deleted'] - count( $removed ) );
		?>
		<h2 class="ecs-import-items__title">
			<?php
			if ( $run['started'] ) {
				printf(
					/* translators: %s: date and time the import run started */
					esc_html__( 'Products in the run of %s', 'employer-credit-shop' ),
					esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $run['started'] ) )
				);
			} else {
				esc_html_e( 'Products in the last run', 'employer-credit-shop' );
			}
			?>
		</h2>
		<?php if ( $status['running'] ) : ?>
			<p class="description"><?php esc_html_e( 'The lists are updated when the import has finished.', 'employer-credit-shop' ); ?></p>
		<?php endif; ?>

		<div class="ecs-import-items">
			<?php foreach ( $columns as $key => list( $label, $items ) ) : ?>
				<div class="ecs-import-items__col ecs-import-items__col--<?php echo esc_attr( $key ); ?>">
					<h3>
						<?php echo esc_html( $label ); ?>
						<span class="count">(<?php echo esc_html( number_format_i18n( count( $items ) ) ); ?>)</span>
					</h3>

					<?php if ( $items ) : ?>
						<ul>
							<?php foreach ( $items as $item ) : ?>
								<li>
									<?php if ( $item['url'] ) : ?>
										<a href="<?php echo esc_url( $item['url'] ); ?>"><?php echo esc_html( $item['title'] ); ?></a>
									<?php else : ?>
										<?php echo esc_html( $item['title'] ); ?>
									<?php endif; ?>
									<?php if ( '' !== $item['status'] ) : ?>
										<span class="ecs-import-items__status"><?php echo esc_html( $item['status'] ); ?></span>
									<?php endif; ?>
									<?php if ( '' !== $item['sku'] ) : ?>
										<span class="ecs-import-items__sku"><?php echo esc_html( $item['sku'] ); ?></span>
									<?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<p class="description"><?php esc_html_e( 'None', 'employer-credit-shop' ); ?></p>
					<?php endif; ?>

					<?php if ( 'skipped' === $key && $unlisted ) : ?>
						<p class="description">
							<?php
							/* translators: %d: number of skipped records that have no product to list */
							printf( esc_html__( 'Not listed here: %d skipped record(s) without a matching product or skipped by a filter rule.', 'employer-credit-shop' ), (int) $unlisted );
							?>
						</p>
					<?php endif; ?>

					<?php if ( 'deleted' === $key && $unlisted_removed ) : ?>
						<p class="description">
							<?php
							/* translators: %d: number of products missing from the import file that were already unpublished before this run */
							printf( esc_html__( 'Not listed here: %d product(s) that were already unpublished in an earlier run.', 'employer-credit-shop' ), (int) $unlisted_removed );
							?>
						</p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Titel, SKU en type van alle producten in één query, op ID.
	 */
	private static function lookup_products( array $ids ): array {
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return array();
		}

		global $wpdb;
		$in = implode( ',', array_unique( $ids ) );

		return (array) $wpdb->get_results(
			"SELECT p.ID, p.post_title, p.post_type, p.post_parent, p.post_status, sku.meta_value AS sku
			   FROM {$wpdb->posts} p
			   LEFT JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku'
			  WHERE p.ID IN ( {$in} )",
			OBJECT_K
		);
	}

	/**
	 * Lijstregels voor bestaande producten, op titel gesorteerd. Een variatie
	 * linkt naar het hoofdproduct; een product dat inmiddels weg is, krijgt
	 * alleen zijn ID. Met $with_status komt de huidige poststatus erbij
	 * (bijv. "Concept"), voor producten die niet gewist maar gedepubliceerd
	 * zijn.
	 */
	private static function product_items( array $ids, array $products, bool $with_status = false ): array {
		$items = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( ! isset( $products[ $id ] ) ) {
				$items[] = array(
					/* translators: %d: product ID */
					'title'  => sprintf( __( '#%d (no longer exists)', 'employer-credit-shop' ), $id ),
					'sku'    => '',
					'url'    => '',
					'status' => '',
				);
				continue;
			}

			$post    = $products[ $id ];
			$edit_id = 'product_variation' === $post->post_type && $post->post_parent ? (int) $post->post_parent : $id;
			$status  = $with_status ? get_post_status_object( (string) $post->post_status ) : null;
			$items[] = array(
				'title'  => '' !== (string) $post->post_title ? (string) $post->post_title : '#' . $id,
				'sku'    => (string) $post->sku,
				'url'    => admin_url( 'post.php?post=' . $edit_id . '&action=edit' ),
				'status' => $status ? (string) $status->label : '',
			);
		}

		return self::sort_items( $items );
	}

	private static function deleted_items( array $deleted ): array {
		$items = array();
		foreach ( $deleted as $id => $info ) {
			$items[] = array(
				'title'  => '' !== (string) ( $info['title'] ?? '' ) ? (string) $info['title'] : '#' . (int) $id,
				'sku'    => (string) ( $info['sku'] ?? '' ),
				'url'    => '',
				'status' => '',
			);
		}

		return self::sort_items( $items );
	}

	private static function sort_items( array $items ): array {
		usort( $items, static function ( $a, $b ) {
			return strnatcasecmp( $a['title'], $b['title'] );
		} );
		return $items;
	}

	/**
	 * Statusblok met voortgangsbalk. De server rendert de beginstand; het
	 * script werkt dezelfde elementen bij tijdens het pollen.
	 */
	private function render_status( array $status, int $stall_minutes ): void {
		$classes = 'card ecs-import-status';
		if ( $status['running'] ) {
			$classes .= ' is-running';
		} elseif ( 'done' === $status['phase'] ) {
			$classes .= ' is-done';
		}
		$labels = self::phase_labels();
		?>
		<div class="<?php echo esc_attr( $classes ); ?>">
			<p class="ecs-import-status__phase">
				<?php esc_html_e( 'Status:', 'employer-credit-shop' ); ?>
				<strong data-ecs-import="phase"><?php echo esc_html( $labels[ $status['phase'] ] ?? '' ); ?></strong>
			</p>

			<div class="ecs-import-progress">
				<div class="ecs-import-progress__track" role="progressbar"
				     aria-valuemin="0" aria-valuemax="100"
				     aria-valuenow="<?php echo esc_attr( $status['percent'] ); ?>"
				     aria-label="<?php esc_attr_e( 'Import progress', 'employer-credit-shop' ); ?>">
					<div class="ecs-import-progress__fill" style="width:<?php echo esc_attr( $status['percent'] ); ?>%;"></div>
				</div>
				<span class="ecs-import-progress__percent" data-ecs-import="percent"><?php echo esc_html( $status['percent'] ); ?>%</span>
			</div>

			<p data-ecs-import="processed">
				<?php
				printf(
					/* translators: 1: records processed so far, 2: total records in the feed */
					esc_html__( 'Processed: %1$s of %2$s', 'employer-credit-shop' ),
					esc_html( number_format_i18n( $status['processed'] ) ),
					esc_html( number_format_i18n( $status['total'] ) )
				);
				?>
			</p>
			<p data-ecs-import="counts">
				<?php
				printf(
					/* translators: 1: created, 2: updated, 3: skipped, 4: deleted record counts */
					esc_html__( 'Created: %1$s · Updated: %2$s · Skipped: %3$s · Deleted: %4$s', 'employer-credit-shop' ),
					esc_html( number_format_i18n( $status['created'] ) ),
					esc_html( number_format_i18n( $status['updated'] ) ),
					esc_html( number_format_i18n( $status['skipped'] ) ),
					esc_html( number_format_i18n( $status['deleted'] ) )
				);
				?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Last activity:', 'employer-credit-shop' ); ?>
				<span data-ecs-import="last-activity"><?php echo esc_html( $status['last_activity'] ?: '—' ); ?></span>
			</p>

			<div class="notice notice-warning inline" id="ecs-import-stalled"<?php echo $status['stalled'] ? '' : ' hidden'; ?>>
				<p>
					<?php
					/* translators: %d: number of minutes without import progress */
					printf( esc_html__( 'No progress for more than %d minutes. The processing cron may not be running. Please contact your developer.', 'employer-credit-shop' ), (int) $stall_minutes );
					?>
				</p>
			</div>
		</div>
		<?php
	}

	/* --------------------------------------------------------
	 * Import starten (admin-post)
	 * ------------------------------------------------------ */

	public function handle_run_import(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'employer-credit-shop' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'ecs_run_client_import' );

		$config   = self::config();
		$import   = (int) $config['import_id'];
		$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		$row = self::get_import_row();
		if ( ! $row || '' === (string) $config['import_key'] ) {
			error_log( sprintf( '[ecs-client-import] Import %d not started: import or cron key not found', $import ) );
			self::redirect_with_notice( $redirect, 'error' );
		}
		if ( self::is_running( $row ) ) {
			self::redirect_with_notice( $redirect, 'running' );
		}

		$url = add_query_arg(
			array(
				'import_key' => rawurlencode( (string) $config['import_key'] ),
				'import_id'  => $import,
				'action'     => 'trigger',
			),
			site_url( $config['trigger_file'] )
		);

		$response = wp_remote_get( $url, array( 'timeout' => 20 ) );

		// WP All Import antwoordt altijd met HTTP 200, ook bij een foute sleutel
		// of een geweigerde trigger. Of de run echt klaarstaat lezen we daarom
		// af aan de `triggered`-vlag, die de trigger zet vóór hij antwoordt.
		$row = self::get_import_row();
		$ok  = $row && (int) $row->triggered;

		if ( $ok ) {
			error_log( sprintf( '[ecs-client-import] Import %d triggered by user %d', $import, get_current_user_id() ) );
		} else {
			if ( is_wp_error( $response ) ) {
				$reason = $response->get_error_message();
			} else {
				$body   = json_decode( wp_remote_retrieve_body( $response ), true );
				$reason = is_array( $body ) && isset( $body['message'] )
					? (string) $body['message']
					: sprintf( 'HTTP %d, no WP All Import response (check the cron key)', (int) wp_remote_retrieve_response_code( $response ) );
			}
			error_log( sprintf( '[ecs-client-import] Import %d not started by user %d: %s', $import, get_current_user_id(), $reason ) );
		}

		self::redirect_with_notice( $redirect, $ok ? 'started' : 'error' );
	}

	private static function redirect_with_notice( string $url, string $notice ): void {
		wp_safe_redirect( add_query_arg( self::NOTICE_ARG, $notice, $url ) );
		exit;
	}

	/* --------------------------------------------------------
	 * Status (AJAX)
	 * ------------------------------------------------------ */

	public function ajax_status(): void {
		check_ajax_referer( 'ecs_client_import_status', 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		$status = self::get_status();
		if ( ! $status ) {
			wp_send_json_error( array(
				'message' => sprintf(
					/* translators: %d: WP All Import import ID */
					__( 'Import #%d not found.', 'employer-credit-shop' ),
					(int) self::config()['import_id']
				),
			) );
		}

		wp_send_json_success( $status );
	}

	/**
	 * Productlijsten als HTML, voor het verversen na afloop van een run.
	 */
	public function ajax_items(): void {
		check_ajax_referer( 'ecs_client_import_status', 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		$status = self::get_status();
		if ( ! $status ) {
			wp_send_json_error();
		}

		ob_start();
		$this->render_items( (int) self::config()['import_id'], $status );
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	/* --------------------------------------------------------
	 * Data
	 * ------------------------------------------------------ */

	/**
	 * Ruwe rij uit pmxi_imports, of null als WP All Import niet actief is of
	 * de import niet bestaat.
	 */
	private static function get_import_row(): ?object {
		if ( ! class_exists( 'PMXI_Plugin' ) ) {
			return null;
		}

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT triggered, processing, executing, canceled, failed, count, imported,
			        created, updated, skipped, deleted, changed_missing, registered_on, last_activity
			   FROM %i
			  WHERE id = %d",
			$wpdb->prefix . 'pmxi_imports',
			(int) self::config()['import_id']
		) );

		return $row ?: null;
	}

	private static function is_running( $row ): bool {
		return $row && ( (int) $row->triggered || (int) $row->processing || (int) $row->executing );
	}

	/**
	 * Status zoals de pagina en het AJAX-endpoint hem tonen.
	 */
	public static function get_status(): ?array {
		$row = self::get_import_row();
		if ( ! $row ) {
			return null;
		}

		$running   = self::is_running( $row );
		$total     = (int) $row->count;
		$processed = (int) $row->imported + (int) $row->skipped;
		$percent   = $total > 0 ? (int) max( 0, min( 100, round( $processed / $total * 100 ) ) ) : 0;

		// Hartslag voor de stall-check: last_activity verspringt na elk verwerkt
		// blok, registered_on bij elke processing-aanroep die aan de slag gaat.
		// Tijdens het opruimen van ontbrekende records verandert alleen die
		// laatste, dus alleen op last_activity letten zou daar vals alarm geven.
		$last_activity = self::utc_timestamp( $row->last_activity );
		$heartbeat     = max( $last_activity, self::utc_timestamp( $row->registered_on ) );
		$stall_seconds = max( 1, (int) self::config()['stall_minutes'] ) * MINUTE_IN_SECONDS;

		return array(
			'running'       => $running,
			'phase'         => self::phase( $row, $running, $processed, $total ),
			'percent'       => $percent,
			'processed'     => $processed,
			'total'         => $total,
			'created'       => (int) $row->created,
			'updated'       => (int) $row->updated,
			'skipped'       => (int) $row->skipped,
			// Gewist plus "in plaats van wissen gewijzigd" (bijv. op concept).
			'deleted'       => self::removed_count( $row ),
			'last_activity' => $last_activity
				? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_activity )
				: '',
			'stalled'       => $running && $heartbeat && ( time() - $heartbeat ) > $stall_seconds,
		);
	}

	/**
	 * queued    — getriggerd, nog niets verwerkt (wacht op de processing-cron)
	 * importing — records worden verwerkt
	 * finishing — alle records verwerkt maar de run loopt nog (afronden,
	 *             ontbrekende records verwijderen)
	 * done      — afgerond, met resultaten van de laatste run
	 * idle      — geen run actief en geen resultaten (nooit gedraaid,
	 *             geannuleerd, mislukt of een lege feed)
	 */
	private static function phase( $row, bool $running, int $processed, int $total ): string {
		if ( $running ) {
			if ( 0 === $processed ) {
				return 'queued';
			}
			return ( $total > 0 && $processed >= $total ) ? 'finishing' : 'importing';
		}

		if ( (int) $row->canceled || (int) $row->failed ) {
			return 'idle';
		}

		return ( $processed > 0 || self::removed_count( $row ) > 0 ) ? 'done' : 'idle';
	}

	/**
	 * Ontbrekende records van de laatste run: gewist (`deleted`) of in plaats
	 * daarvan gewijzigd, zoals op concept gezet (`changed_missing`).
	 */
	private static function removed_count( $row ): int {
		return (int) $row->deleted + (int) ( $row->changed_missing ?? 0 );
	}

	private static function phase_labels(): array {
		return array(
			'queued'    => __( 'Queued: waiting for the processing cron', 'employer-credit-shop' ),
			'importing' => __( 'Importing', 'employer-credit-shop' ),
			'finishing' => __( 'Finishing up (removing missing items)', 'employer-credit-shop' ),
			'done'      => __( 'Finished', 'employer-credit-shop' ),
			'idle'      => __( 'Idle', 'employer-credit-shop' ),
		);
	}

	/**
	 * WP All Import schrijft datums in UTC; de lege waarde is 0000-00-00.
	 */
	private static function utc_timestamp( $datetime ): int {
		$datetime = (string) $datetime;
		if ( '' === $datetime || 0 === strpos( $datetime, '0000-00-00' ) ) {
			return 0;
		}
		$timestamp = strtotime( $datetime . ' UTC' );
		return $timestamp ? (int) $timestamp : 0;
	}

	private static function notice_key(): string {
		return isset( $_GET[ self::NOTICE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_ARG ] ) ) : '';
	}
}

new ECS_Admin_Client_Import();
