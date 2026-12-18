<?php
/**
 * Register the Shop CPT and ACF field group.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Shop_Fields {

	/**
	 * Hook into WordPress.
	 */
	/**
	 * Field keys the relationship "Add all" helper applies to.
	 */
	private const RELATIONSHIP_HELPER_KEYS = array(
		'field_ecs_shop_products',
		'field_ecs_charity_product',
	);

	/**
	 * Product-category slug used to mark charity products.
	 * The Charity field shows only products in this category;
	 * the Shop Products field excludes them.
	 */
	private const CHARITY_CATEGORY_SLUG = 'goede-doelen';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_post_type' ), 5 );
		add_action( 'acf/init', array( __CLASS__, 'register_field_group' ) );
		add_action( 'acf/init', array( __CLASS__, 'register_product_field_group' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_schedule_meta_box' ) );
		add_action( 'save_post_shop', array( __CLASS__, 'save_schedule_meta' ), 10, 2 );

		// Relationship helpers (shop + charity products): load up to 1000 choices + "Add all" button.
		add_filter( 'acf/fields/relationship/query', array( __CLASS__, 'extend_relationship_query' ), 10, 3 );
		add_action( 'acf/input/admin_enqueue_scripts', array( __CLASS__, 'enqueue_relationship_helper' ), 20 );

		// Quick-save for the token balance field — lets the admin refresh the
		// budget filter on the products picker without saving the whole post.
		add_action( 'acf/render_field/key=field_ecs_token_balance', array( __CLASS__, 'render_token_balance_save_button' ) );
		add_action( 'wp_ajax_ecs_save_token_balance', array( __CLASS__, 'ajax_save_token_balance' ) );

		// Custom columns on the Shops list table.
		add_filter( 'manage_shop_posts_columns', array( __CLASS__, 'add_admin_columns' ) );
		add_action( 'manage_shop_posts_custom_column', array( __CLASS__, 'render_admin_column' ), 10, 2 );
		add_action( 'admin_print_styles-edit.php', array( __CLASS__, 'print_admin_columns_css' ) );
	}

	/* --------------------------------------------------------
	 * Relationship-field helpers
	 * ------------------------------------------------------ */

	public static function extend_relationship_query( array $args, array $field, $post_id ): array {
		$key = $field['key'] ?? '';

		if ( in_array( $key, self::RELATIONSHIP_HELPER_KEYS, true ) ) {
			$args['posts_per_page'] = 1000;
		}

		// Category scoping: Shop Products excludes the charity category; Charity Products
		// is restricted to it.
		if ( 'field_ecs_shop_products' === $key ) {
			$args['tax_query'] = self::merge_tax_query( $args['tax_query'] ?? array(), array(
				'taxonomy' => 'product_cat',
				'field'    => 'slug',
				'terms'    => self::CHARITY_CATEGORY_SLUG,
				'operator' => 'NOT IN',
			) );
		} elseif ( 'field_ecs_charity_product' === $key ) {
			$args['tax_query'] = self::merge_tax_query( $args['tax_query'] ?? array(), array(
				'taxonomy'         => 'product_cat',
				'field'            => 'slug',
				'terms'            => self::CHARITY_CATEGORY_SLUG,
				'operator'         => 'IN',
				'include_children' => true,
			) );
		}

		// Budget filter: shop products field hides items priced above the shop's
		// token balance. Uses the parent product's `_price` meta, which WooCommerce
		// sets to the lowest variation price for variable products — so a variable
		// product is visible whenever ANY variation is affordable.
		if ( 'field_ecs_shop_products' === $key ) {
			$pid = is_numeric( $post_id ) ? (int) $post_id : 0;
			if ( $pid && 'shop' === get_post_type( $pid ) ) {
				$balance = (int) get_field( 'ecs_token_balance', $pid );
				if ( $balance > 0 ) {
					$max_euros = Employer_Credit_Shop::tokens_to_euros( $balance );

					$price_clause = array(
						'key'     => '_price',
						'value'   => $max_euros,
						'compare' => '<=',
						'type'    => 'DECIMAL(10,2)',
					);

					$args['meta_query'] = isset( $args['meta_query'] ) && is_array( $args['meta_query'] )
						? array_merge( $args['meta_query'], array( $price_clause ) )
						: array( $price_clause );
				}
			}
		}

		// Mutual exclusion: shop products hide charity selections and vice-versa.
		$pid = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $pid && 'shop' === get_post_type( $pid ) ) {
			$exclude = array();

			if ( 'field_ecs_shop_products' === $key ) {
				$exclude = self::normalize_ids( get_field( 'ecs_charity_product', $pid, false ) );
			} elseif ( 'field_ecs_charity_product' === $key ) {
				$exclude = self::normalize_ids( get_field( 'ecs_shop_products', $pid, false ) );
			}

			if ( $exclude ) {
				$existing                = isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array();
				$args['post__not_in']    = array_values( array_unique( array_merge( array_map( 'intval', $existing ), $exclude ) ) );
			}
		}

		return $args;
	}

	private static function merge_tax_query( array $existing, array $new_clause ): array {
		if ( empty( $existing ) ) {
			return array( $new_clause );
		}
		// Preserve any existing relation, then append our clause.
		$existing[] = $new_clause;
		if ( ! isset( $existing['relation'] ) ) {
			$existing['relation'] = 'AND';
		}
		return $existing;
	}

	private static function normalize_ids( $value ): array {
		if ( is_array( $value ) ) {
			return array_values( array_filter( array_map( 'intval', $value ) ) );
		}
		return $value ? array( (int) $value ) : array();
	}

	public static function enqueue_relationship_helper(): void {
		wp_enqueue_script(
			'ecs-acf-relationship-add-all',
			ECS_PLUGIN_URL . 'assets/js/acf-relationship-add-all.js',
			array( 'jquery', 'acf-input' ),
			ECS_VERSION,
			true
		);
		wp_localize_script( 'ecs-acf-relationship-add-all', 'ecsAcfRelAddAll', array(
			'keys'        => array_values( self::RELATIONSHIP_HELPER_KEYS ),
			'label'       => __( 'Add all visible', 'employer-credit-shop' ),
			'removeLabel' => __( 'Remove all', 'employer-credit-shop' ),
		) );

		// Token-balance quick-save is only useful on the Shop edit screen.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'shop' === $screen->post_type ) {
			wp_enqueue_script(
				'ecs-admin-token-balance',
				ECS_PLUGIN_URL . 'assets/js/admin-token-balance.js',
				array( 'jquery', 'acf-input' ),
				ECS_VERSION,
				true
			);
			wp_localize_script( 'ecs-admin-token-balance', 'ecsTokenBalance', array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'nonce'            => wp_create_nonce( 'ecs_admin_shop_fields' ),
				'shopId'           => get_the_ID(),
				'relationshipKeys' => array_values( self::RELATIONSHIP_HELPER_KEYS ),
				'i18n'             => array(
					'saving' => __( 'Saving…', 'employer-credit-shop' ),
					'error'  => __( 'Could not save balance.', 'employer-credit-shop' ),
				),
			) );

			// CSS Grid layout for the Shop Settings field group: Logo and Credit
			// Balance span the full two rows on the sides; Employer Name and
			// Primary Color stack inside the middle column.
			wp_register_style( 'ecs-admin-shop-fields', false, array(), ECS_VERSION );
			wp_enqueue_style( 'ecs-admin-shop-fields' );
			wp_add_inline_style( 'ecs-admin-shop-fields', self::shop_fields_layout_css() );
		}
	}

	/**
	 * Inline CSS that turns the Shop Settings field group into a CSS Grid so
	 * Primary Color stacks under Employer Name in the same visual column.
	 *
	 * Two things worth knowing here:
	 *
	 * 1. Scope selector uses the exact postbox id (`#acf-group_ecs_shop_settings`)
	 *    rather than an `[id*="…"]` attribute match. This is deliberate — the
	 *    site's admin theme applies `display: flex` to `#post-body .acf-fields`
	 *    with specificity (0,1,1,0). An attribute selector on `.acf-postbox`
	 *    yields (0,0,2,1) and loses the cascade, leaving the field group as
	 *    ACF's default float layout. The id selector wins at (0,1,1,1).
	 *
	 * 2. The grid has 6 columns, not 3. Row 1 fields wear `col large-4` (each
	 *    2/6 = 33.33%) and Row 5 fields wear `col large-6` (each 3/6 = 50%),
	 *    so a 6-track grid honours both wrapper.class intents without needing
	 *    row-specific `grid-template-columns` overrides. The wrapper classes
	 *    themselves are kept — under `display: grid` their float/flex
	 *    properties become irrelevant, and they act as a graceful fallback
	 *    if this inline style ever fails to enqueue.
	 */
	private static function shop_fields_layout_css(): string {
		$scope = '#acf-group_ecs_shop_settings';
		return "
			{$scope} .acf-fields {
				display: grid !important;
				grid-template-columns: repeat(6, 1fr);
				grid-auto-flow: row dense;
				gap: 0;
			}
			{$scope} .acf-fields > .acf-field {
				width: 100% !important;
				min-width: 0 !important;
				max-width: none !important;
				float: none !important;
				grid-column: 1 / -1;
			}
			/* Row 1: Logo | Name/Color stack | Balance — each 2 tracks (33%). */
			{$scope} .acf-fields > .acf-field[data-name='ecs_employer_logo']    { grid-column: 1 / span 2; grid-row: span 2; }
			{$scope} .acf-fields > .acf-field[data-name='ecs_employer_name']    { grid-column: 3 / span 2; }
			{$scope} .acf-fields > .acf-field[data-name='ecs_primary_color']    { grid-column: 3 / span 2; }
			{$scope} .acf-fields > .acf-field[data-name='ecs_token_balance']    { grid-column: 5 / span 2; grid-row: span 2; }
			/* Row 5: Delivery + Pickup — each 3 tracks (50%). */
			{$scope} .acf-fields > .acf-field[data-name='ecs_checkout_option']  { grid-column: 1 / span 3; }
			{$scope} .acf-fields > .acf-field[data-name='ecs_locs_options']     { grid-column: 4 / span 3; }
		";
	}

	/* --------------------------------------------------------
	 * Token balance quick-save
	 * ------------------------------------------------------ */

	public static function render_token_balance_save_button( array $field ): void {
		global $post;
		if ( ! $post || 'shop' !== get_post_type( $post ) ) {
			return;
		}
		?>
		<p class="ecs-token-balance-save" style="margin-top:8px;">
			<button type="button" class="button" id="ecs-save-token-balance">
				<?php esc_html_e( 'Save balance', 'employer-credit-shop' ); ?>
			</button>
			<span id="ecs-token-balance-saved" style="display:none;margin-left:8px;color:#00a32a;font-size:13px;">
				<?php esc_html_e( 'Saved — products list refreshed.', 'employer-credit-shop' ); ?>
			</span>
		</p>
		<p class="description" style="margin-top:4px;">
			<?php esc_html_e( 'Click after changing the balance to refresh the budget filter on the products picker', 'employer-credit-shop' ); ?>
		</p>
		<?php
	}

	public static function ajax_save_token_balance(): void {
		check_ajax_referer( 'ecs_admin_shop_fields', 'nonce' );

		$shop_id = absint( $_POST['shop_id'] ?? 0 );
		$balance = absint( $_POST['balance'] ?? 0 );

		if ( ! $shop_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid shop.', 'employer-credit-shop' ) ) );
		}

		if ( ! ECS_Capabilities::can_manage_shop( $shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		update_field( 'ecs_token_balance', $balance, $shop_id );

		wp_send_json_success();
	}

	/* --------------------------------------------------------
	 * Custom Post Type
	 * ------------------------------------------------------ */

	public static function register_post_type(): void {

		$labels = array(
			'name'               => __( 'Shops', 'employer-credit-shop' ),
			'singular_name'      => __( 'Shop', 'employer-credit-shop' ),
			'add_new'            => __( 'Add New', 'employer-credit-shop' ),
			'add_new_item'       => __( 'Add New Shop', 'employer-credit-shop' ),
			'edit_item'          => __( 'Edit Shop', 'employer-credit-shop' ),
			'new_item'           => __( 'New Shop', 'employer-credit-shop' ),
			'view_item'          => __( 'View Shop', 'employer-credit-shop' ),
			'search_items'       => __( 'Search Shops', 'employer-credit-shop' ),
			'not_found'          => __( 'No shops found', 'employer-credit-shop' ),
			'not_found_in_trash' => __( 'No shops found in trash', 'employer-credit-shop' ),
			'menu_name'          => __( 'Credit Shops', 'employer-credit-shop' ),
		);

		register_post_type( 'shop', array(
			'labels'              => $labels,
			'public'              => true,
			'publicly_queryable'  => true,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'menu_icon'           => 'dashicons-store',
			'menu_position'       => 26,
			'supports'            => array( 'title' ),
			'has_archive'         => false,
			'rewrite'             => array( 'slug' => 's', 'with_front' => false ),
			// Shop permissions, held by administrators and shop managers
			// only. See ECS_Capabilities.
			'capability_type'     => array( 'shop', 'shops' ),
			'map_meta_cap'        => true,
			'show_in_rest'        => false,
			'exclude_from_search' => true,
		) );

		// Flush rewrite rules once after activation.
		if ( get_transient( 'ecs_flush_rewrite_rules' ) ) {
			flush_rewrite_rules();
			delete_transient( 'ecs_flush_rewrite_rules' );
		}
	}

	/* --------------------------------------------------------
	 * ACF Field Group
	 * ------------------------------------------------------ */

	public static function register_field_group(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		acf_add_local_field_group( array(
			'key'                   => 'group_ecs_shop_settings',
			'title'                 => __( 'Shop Settings', 'employer-credit-shop' ),
			'fields'                => array(

				// Row 1: Logo + Name + Primary Color + Credit Balance.

				// Employer Logo.
				array(
					'key'           => 'field_ecs_employer_logo',
					'label'         => __( 'Employer Logo', 'employer-credit-shop' ),
					'name'          => 'ecs_employer_logo',
					'type'          => 'image',
					'required'      => 0,
					'return_format' => 'id',
					'preview_size'  => 'medium',
					'instructions'  => __( 'Displayed in the shop header and invite emails.', 'employer-credit-shop' ),
					'wrapper'       => array(
						'class' => 'col large-4',
					),
				),

				// Employer Name.
				array(
					'key'          => 'field_ecs_employer_name',
					'label'        => __( 'Employer Name', 'employer-credit-shop' ),
					'name'         => 'ecs_employer_name',
					'type'         => 'text',
					'required'     => 1,
					'instructions' => __( 'The employer\'s display name shown to employees.', 'employer-credit-shop' ),
					'wrapper'      => array(
						'class' => 'col large-4',
					),
				),

				// Brand: Primary Color (drives the storefront palette).
				array(
					'key'           => 'field_ecs_primary_color',
					'label'         => __( 'Primary Color', 'employer-credit-shop' ),
					'name'          => 'ecs_primary_color',
					'type'          => 'color_picker',
					'required'      => 0,
					'default_value' => '#d78e00',
					'instructions'  => __( 'Brand colour for buttons, balance, gradients and accents across the shop, cart, checkout and order pages. Lighter and darker shades are derived automatically. Leave as the default amber to keep the standard look.', 'employer-credit-shop' ),
					'wrapper'       => array(
						'class' => 'col large-4',
					),
				),

				// Token Balance.
				array(
					'key'           => 'field_ecs_token_balance',
					'label'         => __( 'Credit Balance', 'employer-credit-shop' ),
					'name'          => 'ecs_token_balance',
					'type'          => 'number',
					'required'      => 1,
					'min'           => 1,
					'step'          => 1,
					'default_value' => '',
					'instructions'  => __( 'Number of credits each employee receives. 3 credits = €1.', 'employer-credit-shop' ),
					'wrapper'       => array(
						'class' => 'col large-4',
					),
				),

				// Row 2: Shop Description (full width).
				array(
					'key'          => 'field_ecs_shop_description',
					'label'        => __( 'Shop Description', 'employer-credit-shop' ),
					'name'         => 'ecs_shop_description',
					'type'         => 'wysiwyg',
					'required'     => 0,
					'toolbar'      => 'basic',
					'media_upload' => 0,
					'instructions' => __( 'Optional welcome text shown to employees.', 'employer-credit-shop' ),
				),

				// Row 3: Shop Products (full width). Hidden until Credit Balance
				// is set — the budget filter on this picker reads that balance,
				// so showing the picker first would either list nothing useful
				// or list everything misleadingly.
				array(
					'key'               => 'field_ecs_shop_products',
					'label'             => __( 'Shop Products', 'employer-credit-shop' ),
					'name'              => 'ecs_shop_products',
					'type'              => 'relationship',
					'required'          => 1,
					'post_type'         => array( 'product' ),
					'filters'           => array( 'search', 'taxonomy' ),
					'return_format'     => 'id',
					'min'               => 1,
					'instructions'      => __( 'Select the products available in this shop. Only products priced at or below the shop\'s credit balance are listed.', 'employer-credit-shop' ),
					'conditional_logic' => array(
						array(
							array(
								'field'    => 'field_ecs_token_balance',
								'operator' => '>',
								'value'    => '0',
							),
						),
					),
				),

				// Row 4: Charity Products (full width). Same gate as Shop Products.
				array(
					'key'               => 'field_ecs_charity_product',
					'label'             => __( 'Charity Products', 'employer-credit-shop' ),
					'name'              => 'ecs_charity_product',
					'type'              => 'relationship',
					'required'          => 0,
					'post_type'         => array( 'product' ),
					'filters'           => array( 'search' ),
					'return_format'     => 'id',
					'min'               => 0,
					'instructions'      => __( 'Optional products used to donate remaining credits. If more than one is added, employees choose which charity receives the donation.', 'employer-credit-shop' ),
					'conditional_logic' => array(
						array(
							array(
								'field'    => 'field_ecs_token_balance',
								'operator' => '>',
								'value'    => '0',
							),
						),
					),
				),

				// Row 5: Delivery Options + Pickup Locations (two columns).
				// Delivery Options.
				array(
					'key'      => 'field_ecs_checkout_option',
					'label'    => __( 'Delivery Options', 'employer-credit-shop' ),
					'name'     => 'ecs_checkout_option',
					'type'     => 'checkbox',
					'required' => 0,
					'choices'  => array(
						'huis' => __( 'Home delivery', 'employer-credit-shop' ),
						'locs' => __( 'Pickup at location', 'employer-credit-shop' ),
					),
					'default_value' => array(),
					'return_format' => 'value',
					'layout'        => 'vertical',
					'instructions'  => __( 'Select which delivery methods are available for this shop.', 'employer-credit-shop' ),
					'wrapper'      => array(
						'class' => 'col large-6',  
					),
				),

				// Pickup Locations (repeater, conditional on "locs" selected).
				array(
					'key'               => 'field_ecs_locs_options',
					'label'             => __( 'Pickup Locations', 'employer-credit-shop' ),
					'name'              => 'ecs_locs_options',
					'type'              => 'repeater',
					'required'          => 0,
					'conditional_logic' => array(
						array(
							array(
								'field'    => 'field_ecs_checkout_option',
								'operator' => '==',
								'value'    => 'locs',
							),
						),
					),
					'layout'       => 'table',
					'button_label' => __( 'Add Location', 'employer-credit-shop' ),
					'sub_fields'   => array(
						array(
							'key'   => 'field_ecs_loc_name',
							'label' => __( 'Location', 'employer-credit-shop' ),
							'name'  => 'option',
							'type'  => 'text',
						),
					),
					'instructions' => __( 'Add pickup locations employees can choose from at checkout.', 'employer-credit-shop' ),
					'wrapper'      => array(
						'class' => 'col large-6',  
					),
				),
			),

			'location' => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => 'shop',
					),
				),
			),

			'menu_order'            => 0,
			'position'              => 'normal',
			'style'                 => 'default',
			'label_placement'       => 'top',
			'instruction_placement' => 'label',
			'active'                => true,
		) );
	}

	/* --------------------------------------------------------
	 * Product fields: Supplier + Supplier number (used on PDFs)
	 * ------------------------------------------------------ */

	public static function register_product_field_group(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		acf_add_local_field_group( array(
			'key'      => 'group_ecs_product_fields',
			'title'    => __( 'Supplier info', 'employer-credit-shop' ),
			'fields'   => array(
				array(
					'key'          => 'field_ecs_supplier',
					'label'        => __( 'Supplier', 'employer-credit-shop' ),
					'name'         => 'ecs_supplier',
					'type'         => 'text',
					'instructions' => __( 'Supplier name. Shown on picking slip and order slip PDFs.', 'employer-credit-shop' ),
				),
				array(
					'key'          => 'field_ecs_supplier_number',
					'label'        => __( 'Supplier number', 'employer-credit-shop' ),
					'name'         => 'ecs_supplier_number',
					'type'         => 'text',
					'instructions' => __( 'Reference number used by the supplier. Shown on PDFs next to the supplier name.', 'employer-credit-shop' ),
				),
			),
			'location' => array(
				array(
					array(
						'param'    => 'post_type',
						'operator' => '==',
						'value'    => 'product',
					),
				),
			),
			'position'              => 'side',
			'style'                 => 'default',
			'label_placement'       => 'top',
			'instruction_placement' => 'label',
			'active'                => true,
		) );
	}

	/* --------------------------------------------------------
	 * Schedule meta box (go-live / go-offline dates)
	 * ------------------------------------------------------ */

	public static function register_schedule_meta_box(): void {
		add_meta_box(
			'ecs_shop_schedule',
			__( 'Shop Schedule', 'employer-credit-shop' ),
			array( __CLASS__, 'render_schedule_meta_box' ),
			'shop',
			'side',
			'high'
		);
	}

	public static function render_schedule_meta_box( WP_Post $post ): void {
		wp_nonce_field( 'ecs_save_shop_schedule', 'ecs_shop_schedule_nonce' );

		$go_live    = get_post_meta( $post->ID, 'ecs_go_live', true );
		$go_offline = get_post_meta( $post->ID, 'ecs_go_offline', true );
		$is_live    = self::is_live( $post->ID );
		$today      = current_time( 'Y-m-d' );

		$status_label = $is_live
			? __( 'Live', 'employer-credit-shop' )
			: __( 'Not live', 'employer-credit-shop' );
		$status_class = $is_live ? 'ecs-status--live' : 'ecs-status--offline';
		?>
		<style>
			.ecs-schedule-field { margin: 10px 0; }
			.ecs-schedule-field label { display: block; font-weight: 600; margin-bottom: 4px; }
			.ecs-schedule-field input[type="date"] { width: 100%; }
			.ecs-schedule-status { margin-top: 12px; padding: 8px 10px; border-radius: 4px; font-weight: 600; text-align: center; }
			.ecs-status--live { background: #e6f4ea; color: #137333; }
			.ecs-status--offline { background: #fce8e6; color: #c5221f; }
			.ecs-schedule-help { margin-top: 10px; color: #646970; font-size: 12px; }
		</style>
		<div class="ecs-schedule-field">
			<label for="ecs_go_live"><?php esc_html_e( 'Go live on', 'employer-credit-shop' ); ?></label>
			<input type="date" id="ecs_go_live" name="ecs_go_live" value="<?php echo esc_attr( $go_live ); ?>">
		</div>
		<div class="ecs-schedule-field">
			<label for="ecs_go_offline"><?php esc_html_e( 'Go offline after', 'employer-credit-shop' ); ?></label>
			<input type="date" id="ecs_go_offline" name="ecs_go_offline" value="<?php echo esc_attr( $go_offline ); ?>">
		</div>
		<div class="ecs-schedule-status <?php echo esc_attr( $status_class ); ?>">
			<?php echo esc_html( $status_label ); ?>
			<span style="font-weight: 400; opacity: 0.7;">(<?php echo esc_html( $today ); ?>)</span>
		</div>
		<p class="ecs-schedule-help">
			<?php esc_html_e( 'Shop is live from "go live" through the end of "go offline" day. Leave "go offline" empty to run indefinitely.', 'employer-credit-shop' ); ?>
		</p>
		<?php
	}

	public static function save_schedule_meta( int $post_id, WP_Post $post ): void {
		if ( ! isset( $_POST['ecs_shop_schedule_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ecs_shop_schedule_nonce'] ) ), 'ecs_save_shop_schedule' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! ECS_Capabilities::can_manage_shop( $post_id ) ) {
			return;
		}

		foreach ( array( 'ecs_go_live', 'ecs_go_offline' ) as $key ) {
			$raw = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
			if ( '' === $raw ) {
				delete_post_meta( $post_id, $key );
				continue;
			}
			// Accept only YYYY-MM-DD.
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
				update_post_meta( $post_id, $key, $raw );
			}
		}
	}

	/* --------------------------------------------------------
	 * Admin list columns
	 * ------------------------------------------------------ */

	/**
	 * Insert "Schedule" and "Invited" right after the Title column.
	 */
	public static function add_admin_columns( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['ecs_schedule'] = __( 'Schedule', 'employer-credit-shop' );
				$new['ecs_invited']  = __( 'Invited', 'employer-credit-shop' );
			}
		}
		return $new;
	}

	public static function render_admin_column( string $column, int $post_id ): void {
		if ( 'ecs_schedule' === $column ) {
			$info = self::get_schedule_status_info( $post_id );
			printf(
				'<span class="ecs-status-pill ecs-status--%s">%s</span>',
				esc_attr( $info['class'] ),
				esc_html( $info['label'] )
			);
			if ( $info['date'] ) {
				echo '<span class="ecs-status-date">' . esc_html( $info['date'] ) . '</span>';
			}
			return;
		}

		if ( 'ecs_invited' === $column ) {
			$counts = ECS_Invite::get_counts( $post_id );
			if ( 0 === $counts['total'] ) {
				echo '<span class="ecs-invited-empty">—</span>';
				return;
			}
			printf(
				'<span class="ecs-invited">%d / %d</span>',
				(int) $counts['completed'],
				(int) $counts['total']
			);
		}
	}

	public static function print_admin_columns_css(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit-shop' !== $screen->id ) {
			return;
		}
		?>
		<style>
			.column-ecs_schedule { width: 180px; }
			.column-ecs_invited  { width: 90px; }
			.ecs-status-pill {
				display: inline-block;
				padding: 2px 10px;
				border-radius: 99px;
				font-size: 12px;
				font-weight: 600;
				line-height: 1.7;
			}
			.ecs-status--live      { background: #e6f4ea; color: #137333; }
			.ecs-status--scheduled { background: #fff4e5; color: #8a4b00; }
			.ecs-status--offline   { background: #fce8e6; color: #c5221f; }
			.ecs-status--neutral   { background: #eef0f2; color: #50575e; }
			.ecs-status-date {
				display: block;
				margin-top: 2px;
				color: #646970;
				font-size: 12px;
			}
			.ecs-invited       { font-variant-numeric: tabular-nums; }
			.ecs-invited-empty { color: #a7aaad; }
		</style>
		<?php
	}

	/* --------------------------------------------------------
	 * Live-state helpers
	 * ------------------------------------------------------ */

	/**
	 * Richer schedule-status info used by the admin list column.
	 * Returns ['label' => string, 'class' => string, 'date' => string]
	 * where `class` is the suffix after `ecs-status--`.
	 */
	public static function get_schedule_status_info( int $shop_id ): array {
		$closed_at  = (string) get_post_meta( $shop_id, 'ecs_closed_at', true );
		$go_live    = (string) get_post_meta( $shop_id, 'ecs_go_live', true );
		$go_offline = (string) get_post_meta( $shop_id, 'ecs_go_offline', true );
		$today      = current_time( 'Y-m-d' );

		if ( $closed_at ) {
			return array(
				'label' => __( 'Closed', 'employer-credit-shop' ),
				'class' => 'offline',
				'date'  => substr( $closed_at, 0, 10 ),
			);
		}
		if ( ! $go_live ) {
			return array(
				'label' => __( 'No schedule', 'employer-credit-shop' ),
				'class' => 'neutral',
				'date'  => '',
			);
		}
		if ( $today < $go_live ) {
			return array(
				'label' => __( 'Scheduled', 'employer-credit-shop' ),
				'class' => 'scheduled',
				/* translators: %s: go-live date, e.g. 2026-06-01 */
				'date'  => sprintf( __( 'from %s', 'employer-credit-shop' ), $go_live ),
			);
		}
		if ( $go_offline && $today > $go_offline ) {
			return array(
				'label' => __( 'Ended', 'employer-credit-shop' ),
				'class' => 'offline',
				'date'  => $go_offline,
			);
		}
		return array(
			'label' => __( 'Live', 'employer-credit-shop' ),
			'class' => 'live',
			'date'  => $go_offline
				/* translators: %s: go-offline date, e.g. 2026-06-30 */
				? sprintf( __( 'until %s', 'employer-credit-shop' ), $go_offline )
				: __( 'ongoing', 'employer-credit-shop' ),
		);
	}

	/**
	 * Is the shop currently live based on its go-live / go-offline dates?
	 * Go-offline is inclusive (shop stays open the entire last day).
	 */
	public static function is_live( int $shop_id ): bool {
		// Permanently closed via the "Close shop" admin action — terminal,
		// overrides any schedule.
		if ( get_post_meta( $shop_id, 'ecs_closed_at', true ) ) {
			return false;
		}

		$go_live    = get_post_meta( $shop_id, 'ecs_go_live', true );
		$go_offline = get_post_meta( $shop_id, 'ecs_go_offline', true );
		$today      = current_time( 'Y-m-d' );

		if ( ! $go_live ) {
			return false;
		}
		if ( $today < $go_live ) {
			return false;
		}
		if ( $go_offline && $today > $go_offline ) {
			return false;
		}
		return true;
	}
}
