<?php
/**
 * Klantimport — legt per WP All Import-run vast welke producten zijn
 * aangemaakt, bijgewerkt, overgeslagen en verwijderd.
 *
 * Draait in elke request, ook in de processing-cron (die via wp-load.php
 * binnenkomt en dus niet via wp-admin). De laatste run per import staat in
 * één optie zonder autoload; er komt geen eigen tabel bij.
 *
 * Hooks van WP All Import (gecontroleerd tegen Pro 5.1.0):
 *   - pmxi_before_xml_import( $import_id )                    start van een run
 *   - pmxi_before_post_import( $import_id )                   start van elk blok
 *   - pmxi_saved_post( $post_id, $xml, $is_update )           aangemaakt / bijgewerkt
 *   - wp_all_import_post_skipped( $post_id, $import_id, ... ) overgeslagen
 *   - pmxi_delete_post( $ids, $import )                       verwijderd, vóór het wissen
 *   - wp_all_import_is_post_to_change_missing( $change, $post_id, $import )
 *                                                             ontbrekend, vóór de statuswijziging
 *   - pmxi_missing_post( $post_id )                           ontbrekend, na de statuswijziging
 *
 * pmxi_saved_post geeft het import-ID niet mee; dat komt uit
 * pmxi_before_post_import, dat aan het begin van elk blok afgaat.
 * Niet elke reden om over te slaan vuurt wp_all_import_post_skipped af
 * (o.a. filters en "specified records"), dus de lijst overgeslagen kan
 * korter zijn dan de teller in pmxi_imports.
 *
 * Ontbrekende records die WP All Import niet wist maar op concept zet
 * ("Instead of deletion, change post status"), komen in `missing`.
 * pmxi_missing_post geeft geen import-ID mee en gaat ook af voor producten
 * die al concept waren: WP All Import pakt die elke run opnieuw op, want
 * hij filtert niet op status. Daarom leggen we vlak vóór de wijziging de
 * status vast en noteren we alleen producten waarvan de status echt is
 * veranderd. De status komt rechtstreeks uit de database, omdat
 * WP All Import hem met een kale UPDATE wijzigt en de postcache dan nog
 * de oude waarde heeft.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Client_Import_Log {

	const OPTION_PREFIX = 'ecs_client_import_run_';

	/** @var int Import die deze request verwerkt. */
	private static $current_import = 0;

	/** @var array Wijzigingen van deze request per import-ID, weggeschreven bij shutdown. */
	private static $pending = array();

	/** @var array Ontbrekende producten vóór hun statuswijziging: post-ID => [import-ID, status]. */
	private static $missing_before = array();

	public static function init(): void {
		add_action( 'pmxi_before_xml_import', array( __CLASS__, 'start_run' ) );
		add_action( 'pmxi_before_post_import', array( __CLASS__, 'set_current_import' ) );
		add_action( 'pmxi_saved_post', array( __CLASS__, 'record_saved' ), 10, 3 );
		add_action( 'wp_all_import_post_skipped', array( __CLASS__, 'record_skipped' ), 10, 2 );
		add_action( 'pmxi_delete_post', array( __CLASS__, 'record_deleted' ), 10, 2 );
		add_filter( 'wp_all_import_is_post_to_change_missing', array( __CLASS__, 'remember_missing' ), PHP_INT_MAX, 3 );
		add_action( 'pmxi_missing_post', array( __CLASS__, 'record_missing' ) );

		// Wegschrijven aan het eind van elk blok, en direct na het vastleggen
		// van verwijderingen: allebei vóór WP All Import `triggered` op 0 zet.
		// Zo zijn de lijsten compleet zodra de statuspoll "klaar" ziet.
		// Shutdown vangt de rest op.
		add_action( 'pmxi_after_post_import', array( __CLASS__, 'flush' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
	}

	/**
	 * Laatste run van een import, of null als er nog niets is vastgelegd.
	 *
	 * @return array{started:int,created:int[],updated:int[],skipped:int[],skipped_unknown:int,deleted:array,missing:int[]}|null
	 */
	public static function get_run( int $import_id ): ?array {
		$run = get_option( self::OPTION_PREFIX . $import_id );
		return is_array( $run ) ? wp_parse_args( $run, self::empty_run() ) : null;
	}

	private static function empty_run(): array {
		return array(
			'started'         => 0,
			'created'         => array(),
			'updated'         => array(),
			'skipped'         => array(),
			'skipped_unknown' => 0,
			'deleted'         => array(),
			'missing'         => array(),
		);
	}

	/* --------------------------------------------------------
	 * Hooks
	 * ------------------------------------------------------ */

	public static function start_run( $import_id ): void {
		$import_id = (int) $import_id;
		self::$current_import = $import_id;

		// Een nieuwe run vervangt de vorige bij het wegschrijven.
		self::$pending[ $import_id ]            = self::empty_run();
		self::$pending[ $import_id ]['started'] = time();
		self::$pending[ $import_id ]['reset']   = true;
	}

	public static function set_current_import( $import_id ): void {
		self::$current_import = (int) $import_id;
	}

	public static function record_saved( $post_id, $xml = null, $is_update = false ): void {
		if ( ! self::$current_import || (int) $post_id <= 0 ) {
			return;
		}
		$run = &self::pending( self::$current_import );
		$run[ $is_update ? 'updated' : 'created' ][] = (int) $post_id;
	}

	public static function record_skipped( $post_id, $import_id ): void {
		$run = &self::pending( (int) $import_id );
		if ( (int) $post_id > 0 ) {
			$run['skipped'][] = (int) $post_id;
		} else {
			$run['skipped_unknown']++;
		}
	}

	/**
	 * Gaat af vóór WP All Import de posts wist; titel en SKU worden nu
	 * bewaard omdat ze daarna weg zijn.
	 */
	public static function record_deleted( $ids, $import = null ): void {
		$import_id = is_object( $import ) && isset( $import->id ) ? (int) $import->id : self::$current_import;
		$ids       = array_filter( array_map( 'intval', (array) $ids ) );
		if ( ! $import_id || ! $ids ) {
			return;
		}

		global $wpdb;
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results(
			"SELECT p.ID, p.post_title, sku.meta_value AS sku
			   FROM {$wpdb->posts} p
			   LEFT JOIN {$wpdb->postmeta} sku ON sku.post_id = p.ID AND sku.meta_key = '_sku'
			  WHERE p.ID IN ( {$in} )",
			OBJECT_K
		);

		$run = &self::pending( $import_id );
		foreach ( $ids as $id ) {
			$run['deleted'][ $id ] = array(
				'title' => isset( $rows[ $id ] ) ? (string) $rows[ $id ]->post_title : '',
				'sku'   => isset( $rows[ $id ] ) ? (string) $rows[ $id ]->sku : '',
			);
		}
		unset( $run );

		self::flush();
	}

	/**
	 * Filter die WP All Import vlak vóór het wijzigen van een ontbrekend
	 * record aanroept. Geeft de waarde ongewijzigd terug; legt alleen import
	 * en huidige status vast.
	 */
	public static function remember_missing( $to_change, $post_id = 0, $import = null ) {
		$post_id   = (int) $post_id;
		$import_id = is_object( $import ) && isset( $import->id ) ? (int) $import->id : self::$current_import;
		if ( $post_id > 0 && $import_id ) {
			self::$missing_before[ $post_id ] = array( $import_id, self::db_post_status( $post_id ) );
		}
		return $to_change;
	}

	/**
	 * Gaat af nadat WP All Import een ontbrekend record heeft gewijzigd in
	 * plaats van gewist. Alleen een echte statuswijziging telt; zie de
	 * uitleg bovenaan.
	 */
	public static function record_missing( $post_id ): void {
		$post_id = (int) $post_id;
		if ( ! isset( self::$missing_before[ $post_id ] ) ) {
			return;
		}
		list( $import_id, $before ) = self::$missing_before[ $post_id ];
		unset( self::$missing_before[ $post_id ] );

		$after = self::db_post_status( $post_id );
		if ( '' === $after || $after === $before ) {
			return;
		}

		$run              = &self::pending( $import_id );
		$run['missing'][] = $post_id;
		unset( $run );

		// Direct wegschrijven: er komt geen hook meer vóór WP All Import
		// `triggered` op 0 zet. Alleen echte wijzigingen komen hier, dus
		// het blijft bij een handvol schrijfacties per run.
		self::flush();
	}

	private static function db_post_status( int $post_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	}

	/**
	 * Schrijft de wijzigingen van deze request weg. Eén keer per request in
	 * plaats van per record; ook bij de exit van de processing-cron.
	 */
	public static function flush(): void {
		foreach ( self::$pending as $import_id => $changes ) {
			$option = self::OPTION_PREFIX . $import_id;
			$run    = empty( $changes['reset'] ) ? ( self::get_run( $import_id ) ?? self::empty_run() ) : self::empty_run();

			if ( ! empty( $changes['started'] ) ) {
				$run['started'] = (int) $changes['started'];
			}
			foreach ( array( 'created', 'updated', 'skipped', 'missing' ) as $key ) {
				$run[ $key ] = array_values( array_unique( array_merge( $run[ $key ], $changes[ $key ] ) ) );
			}
			$run['skipped_unknown'] += (int) $changes['skipped_unknown'];
			$run['deleted']          = $changes['deleted'] + $run['deleted'];

			update_option( $option, $run, false );
		}
		self::$pending = array();
	}

	private static function &pending( int $import_id ): array {
		if ( ! isset( self::$pending[ $import_id ] ) ) {
			self::$pending[ $import_id ] = self::empty_run();
		}
		return self::$pending[ $import_id ];
	}
}
