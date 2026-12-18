<?php
/**
 * Checkout delivery options — home delivery and/or pickup at location.
 *
 * Reads delivery config from the Shop CPT ACF fields and dynamically adjusts
 * the WooCommerce checkout fields accordingly.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Checkout_Delivery {

	public function __construct() {
		add_filter( 'woocommerce_checkout_fields', array( $this, 'customize_checkout_fields' ) );
		add_action( 'woocommerce_checkout_process', array( $this, 'validate_delivery_choice' ) );
		add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'save_delivery_meta' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'show_delivery_in_admin' ) );

		// JS/CSS for live toggle of address vs location fields.
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render_delivery_wrapper' ), 5 );
		add_action( 'wp_footer', array( $this, 'render_delivery_js' ) );
		add_action( 'wp_head', array( $this, 'render_delivery_css' ) );

		// Checkout look & feel.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_checkout_styles' ), 20 );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'render_checkout_intro' ), 5 );
	}

	/* --------------------------------------------------------
	 * Checkout look & feel
	 * ------------------------------------------------------ */

	public function enqueue_checkout_styles(): void {
		if ( ! is_checkout() || is_order_received_page() ) {
			return;
		}
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}
		wp_enqueue_style(
			'ecs-checkout',
			ECS_PLUGIN_URL . 'assets/css/checkout.css',
			array(),
			ECS_VERSION
		);
	}

	public function render_checkout_intro(): void {
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}
		$shop_id  = self::get_shop_id();
		$shop_url = $shop_id ? get_permalink( $shop_id ) : '';
		?>
		<div class="ecs-checkout-intro">
			<?php if ( $shop_url ) : ?>
				<a href="<?php echo esc_url( $shop_url ); ?>" class="ecs-checkout-intro__back">
					<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
					<?php esc_html_e( 'Back to shop', 'employer-credit-shop' ); ?>
				</a>
			<?php endif; ?>
			<h1 class="ecs-checkout-intro__title"><?php esc_html_e( 'Almost there!', 'employer-credit-shop' ); ?></h1>
			<p class="ecs-checkout-intro__subtitle"><?php esc_html_e( 'Just a few details and your gift is on its way.', 'employer-credit-shop' ); ?></p>
		</div>
		<?php
	}

	/* --------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------ */

	private static function get_shop_id(): int {
		if ( ! is_user_logged_in() ) {
			return 0;
		}
		return (int) ECS_Shop_Context::current();
	}

	private static function get_checkout_options(): array {
		$shop_id = self::get_shop_id();
		if ( ! $shop_id || ! function_exists( 'get_field' ) ) {
			return array();
		}

		$value = get_field( 'ecs_checkout_option', $shop_id );
		if ( ! $value ) {
			return array();
		}

		return is_array( $value ) ? $value : array( $value );
	}

	private static function get_location_options(): array {
		$shop_id = self::get_shop_id();
		if ( ! $shop_id || ! function_exists( 'get_field' ) ) {
			return array();
		}

		$options    = array();
		$locs_field = get_field( 'ecs_locs_options', $shop_id );
		if ( $locs_field ) {
			foreach ( $locs_field as $row ) {
				if ( ! empty( $row['option'] ) ) {
					$val             = trim( $row['option'] );
					$options[ $val ] = $val;
				}
			}
		}

		return $options;
	}

	/* --------------------------------------------------------
	 * Customize checkout fields
	 * ------------------------------------------------------ */

	public function customize_checkout_fields( array $fields ): array {
		$options  = self::get_checkout_options();
		$has_huis = in_array( 'huis', $options, true );
		$has_locs = in_array( 'locs', $options, true );

		if ( ! $has_huis && ! $has_locs ) {
			return $fields;
		}

		$locs_options = self::get_location_options();

		if ( $has_huis && $has_locs ) {
			// Both options — add delivery method selector.
			$fields['billing']['delivery_choice'] = array(
				'type'     => 'select',
				'label'    => __( 'Choose delivery method', 'employer-credit-shop' ),
				'required' => true,
				'options'  => array(
					''     => __( 'Make a choice', 'employer-credit-shop' ),
					'huis' => __( 'Home delivery', 'employer-credit-shop' ),
					'locs' => __( 'Pickup at location', 'employer-credit-shop' ),
				),
				'class'    => array( 'form-row-wide' ),
				'clear'    => true,
				'priority' => 5,
			);

			// Location field.
			$this->add_location_field( $fields, $locs_options, 6 );

			// Make address fields optional (JS will toggle required).
			foreach ( array( 'billing_country', 'billing_address_1', 'billing_postcode', 'billing_city', 'billing_phone' ) as $key ) {
				if ( isset( $fields['billing'][ $key ] ) ) {
					$fields['billing'][ $key ]['required'] = false;
				}
			}

		} elseif ( $has_huis ) {
			// Home delivery only — standard checkout, no changes needed.

		} elseif ( $has_locs ) {
			// Pickup only — remove address fields, add location picker.
			unset( $fields['shipping'] );
			$keep = array( 'billing_first_name', 'billing_last_name', 'billing_email', 'billing_company', 'order_comments' );
			foreach ( $fields['billing'] as $key => $field ) {
				if ( ! in_array( $key, $keep, true ) ) {
					unset( $fields['billing'][ $key ] );
				}
			}

			$this->add_location_field( $fields, $locs_options, 1 );
		}

		return $fields;
	}

	/**
	 * Add the location picker field (select or hidden if only one location).
	 */
	private function add_location_field( array &$fields, array $locs_options, int $priority ): void {
		if ( count( $locs_options ) === 1 ) {
			$single_key = array_keys( $locs_options )[0];

			$fields['billing']['billing_locs_option'] = array(
				'type'     => 'hidden',
				'label'    => '',
				'required' => true,
				'default'  => $single_key,
				'priority' => $priority,
			);

			$fields['billing']['billing_locs_option_note'] = array(
				'type'              => 'text',
				'label'             => __( 'Pickup location', 'employer-credit-shop' ),
				'default'           => $single_key,
				'custom_attributes' => array( 'readonly' => 'readonly' ),
				'class'             => array( 'form-row-wide' ),
				'clear'             => true,
				'priority'          => $priority + 1,
			);
		} else {
			$fields['billing']['billing_locs_option'] = array(
				'type'     => 'select',
				'label'    => __( 'Select a location', 'employer-credit-shop' ),
				'required' => true,
				'options'  => array( '' => __( 'Make a choice', 'employer-credit-shop' ) ) + $locs_options,
				'class'    => array( 'form-row-wide' ),
				'clear'    => true,
				'priority' => $priority,
			);
		}
	}

	/* --------------------------------------------------------
	 * Validation
	 * ------------------------------------------------------ */

	public function validate_delivery_choice(): void {
		$options  = self::get_checkout_options();
		$has_huis = in_array( 'huis', $options, true );
		$has_locs = in_array( 'locs', $options, true );

		if ( $has_huis && $has_locs ) {
			$choice = sanitize_text_field( $_POST['delivery_choice'] ?? '' );

			if ( '' === $choice ) {
				wc_add_notice( __( 'Please choose a delivery method.', 'employer-credit-shop' ), 'error' );
			}

			if ( 'huis' === $choice ) {
				foreach ( array( 'billing_address_1', 'billing_postcode', 'billing_city' ) as $key ) {
					if ( empty( $_POST[ $key ] ) ) {
						wc_add_notice( __( 'Address details are required for home delivery.', 'employer-credit-shop' ), 'error' );
						break;
					}
				}
			}

			if ( 'locs' === $choice && empty( $_POST['billing_locs_option'] ) ) {
				wc_add_notice( __( 'Please select a pickup location.', 'employer-credit-shop' ), 'error' );
			}
		}

		if ( $has_locs && ! $has_huis ) {
			if ( empty( $_POST['billing_locs_option'] ) ) {
				wc_add_notice( __( 'Please select a pickup location.', 'employer-credit-shop' ), 'error' );
			}
		}
	}

	/* --------------------------------------------------------
	 * Save meta
	 * ------------------------------------------------------ */

	public function save_delivery_meta( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$dirty = false;

		if ( ! empty( $_POST['delivery_choice'] ) ) {
			$order->update_meta_data( 'delivery_choice', sanitize_text_field( wp_unslash( $_POST['delivery_choice'] ) ) );
			$dirty = true;
		} elseif ( self::get_shop_id() && ! in_array( ECS_Delivery::PICKUP, self::get_checkout_options(), true ) ) {
			// A shop without pickup shows no choice: every order is Home delivery.
			$order->update_meta_data( 'delivery_choice', ECS_Delivery::HOME );
			$dirty = true;
		}

		// Determine whether this order is actually for pickup. WC's customer
		// session can replay a stale `billing_locs_option` value (e.g., when
		// the admin renamed a pickup location after the form was first
		// rendered) so we validate against the shop's current config on save
		// rather than trusting the POST verbatim.
		$options  = self::get_checkout_options();
		$has_huis = in_array( 'huis', $options, true );
		$has_locs = in_array( 'locs', $options, true );

		$delivery_choice = isset( $_POST['delivery_choice'] ) ? sanitize_text_field( wp_unslash( $_POST['delivery_choice'] ) ) : '';
		$is_pickup       = ( $has_locs && ! $has_huis ) || ( $has_huis && $has_locs && 'locs' === $delivery_choice );

		if ( $is_pickup ) {
			$configured = array_keys( self::get_location_options() );
			if ( $configured ) {
				$submitted = isset( $_POST['billing_locs_option'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_locs_option'] ) ) : '';
				$location  = in_array( $submitted, $configured, true ) ? $submitted : $configured[0];

				$order->update_meta_data( 'billing_locs_option', $location );
				$dirty = true;
			}
		}

		if ( $dirty ) {
			$order->save();
		}
	}

	/* --------------------------------------------------------
	 * Admin display
	 * ------------------------------------------------------ */

	public function show_delivery_in_admin( $order ): void {
		// Orders placed outside an employer shop have no Delivery method.
		if ( ! $order->get_meta( 'ecs_shop_id' ) ) {
			return;
		}

		$delivery = ECS_Delivery::for_order( $order );
		$label    = ECS_Delivery::PICKUP === $delivery['method']
			? __( 'Pickup at location', 'employer-credit-shop' )
			: __( 'Home delivery', 'employer-credit-shop' );
		echo '<p><strong>' . esc_html__( 'Delivery method', 'employer-credit-shop' ) . ':</strong> ' . esc_html( $label ) . '</p>';

		if ( ECS_Delivery::PICKUP === $delivery['method'] ) {
			echo '<p><strong>' . esc_html__( 'Pickup location', 'employer-credit-shop' ) . ':</strong> ' . esc_html( $delivery['location'] ) . '</p>';
		}
	}

	/* --------------------------------------------------------
	 * Frontend JS/CSS for delivery toggle
	 * ------------------------------------------------------ */

	public function render_delivery_wrapper(): void {
		$options = self::get_checkout_options();
		if ( in_array( 'huis', $options, true ) && in_array( 'locs', $options, true ) ) {
			printf(
				'<div id="ecs-delivery-choice-wrap" data-title="%s" data-subtitle="%s"></div>',
				esc_attr__( 'Delivery method', 'employer-credit-shop' ),
				esc_attr__( "Choose how you'd like your order shipped.", 'employer-credit-shop' )
			);
		}
	}

	public function render_delivery_css(): void {
		if ( ! is_checkout() || is_order_received_page() ) {
			return;
		}

		$options = self::get_checkout_options();
		if ( ! in_array( 'huis', $options, true ) || ! in_array( 'locs', $options, true ) ) {
			return;
		}

		echo '<style>
			#billing_country_field,
			#billing_address_1_field,
			#billing_address_2_field,
			#billing_postcode_field,
			#billing_city_field,
			#billing_phone_field,
			#billing_locs_option_field,
			#billing_locs_option_note_field { display:none; }
		</style>';
	}

	public function render_delivery_js(): void {
		if ( ! is_checkout() || is_order_received_page() ) {
			return;
		}

		$options = self::get_checkout_options();
		if ( ! in_array( 'huis', $options, true ) || ! in_array( 'locs', $options, true ) ) {
			return;
		}

		?>
		<script>
		jQuery(function($){
			function ecsMoveDeliveryFields(){
				var $wrap = $('#ecs-delivery-choice-wrap');
				var $choice = $('#delivery_choice_field');
				if ($choice.length && !$wrap.find('#delivery_choice_field').length) {
					$wrap.append($choice);
				}
				var $loc = $('#billing_locs_option_field, #billing_locs_option_note_field');
				if ($loc.length && !$wrap.find('#billing_locs_option_field').length) {
					$wrap.append($loc);
				}
			}

			function ecsToggleDeliveryFields(){
				var choice = $('#delivery_choice').val();
				var addr = ['#billing_country_field','#billing_address_1_field','#billing_address_2_field','#billing_postcode_field','#billing_city_field','#billing_phone_field'];
				var $loc = $('#billing_locs_option_field, #billing_locs_option_note_field');

				if (choice === 'huis') {
					addr.forEach(function(s){ $(s).show().find('input,select').prop('required', true); });
					$loc.hide().find('select').prop('required', false);
				} else if (choice === 'locs') {
					addr.forEach(function(s){ $(s).hide().find('input,select').prop('required', false); });
					$loc.show().find('select').prop('required', true);
				} else {
					addr.forEach(function(s){ $(s).hide().find('input,select').prop('required', false); });
					$loc.hide().find('select').prop('required', false);
				}
			}

			ecsMoveDeliveryFields();
			ecsToggleDeliveryFields();
			$(document.body).on('change', '#delivery_choice', ecsToggleDeliveryFields);
			$(document.body).on('updated_checkout', function(){ ecsMoveDeliveryFields(); ecsToggleDeliveryFields(); });
		});
		</script>
		<?php
	}
}

new ECS_Checkout_Delivery();
