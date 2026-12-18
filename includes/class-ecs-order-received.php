<?php
/**
 * Order-received (thank-you) page styling & custom blocks.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Order_Received {

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ), 20 );
		add_action( 'woocommerce_before_thankyou', array( $this, 'render_hero' ) );
		add_action( 'woocommerce_order_details_after_customer_details', array( $this, 'render_pickup_location' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'render_close_message' ), 99 );
	}

	/* --------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------ */

	public function enqueue_styles(): void {
		if ( ! is_order_received_page() ) {
			return;
		}
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}
		wp_enqueue_style(
			'ecs-order-received',
			ECS_PLUGIN_URL . 'assets/css/order-received.css',
			array(),
			ECS_VERSION
		);
	}

	/* --------------------------------------------------------
	 * Hero: icon + title + subtitle + meta pill
	 * ------------------------------------------------------ */

	public function render_hero( $order_id ): void {
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$first_name   = $order->get_billing_first_name();
		$email        = $order->get_billing_email();
		$total_tokens = (int) $order->get_meta( 'ecs_token_total' );
		if ( ! $total_tokens ) {
			$total_tokens = Employer_Credit_Shop::order_tokens( $order );
		}
		$date = $order->get_date_created() ? wp_date( 'j M Y', $order->get_date_created()->getTimestamp() ) : '';
		?>
		<section class="ecs-success">

			<div class="ecs-success__icon-wrap">
				<div class="ecs-success__icon-ring"></div>
				<div class="ecs-success__icon">
					<svg width="54" height="54" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
				</div>
				<span class="ecs-success__sparkle" style="top:-12px;left:-28px;color:var(--ecs-amber);animation-delay:.5s;">
					<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2L14 10L22 12L14 14L12 22L10 14L2 12L10 10Z"/></svg>
				</span>
				<span class="ecs-success__sparkle" style="top:8px;right:-32px;color:#76267b;animation-delay:.8s;">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2L14 10L22 12L14 14L12 22L10 14L2 12L10 10Z"/></svg>
				</span>
				<span class="ecs-success__sparkle" style="bottom:-8px;left:-4px;color:var(--ecs-amber-light);animation-delay:1.1s;">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2L14 10L22 12L14 14L12 22L10 14L2 12L10 10Z"/></svg>
				</span>
				<span class="ecs-success__sparkle" style="bottom:10px;right:-18px;color:var(--ecs-amber-dark);animation-delay:1.3s;">
					<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2L14 10L22 12L14 14L12 22L10 14L2 12L10 10Z"/></svg>
				</span>
			</div>

			<h1 class="ecs-success__title">
				<?php
				if ( $first_name ) {
					printf(
						/* translators: %s: first name */
						esc_html__( 'Thank you, %s —', 'employer-credit-shop' ),
						esc_html( $first_name )
					);
				} else {
					esc_html_e( 'Thank you!', 'employer-credit-shop' );
				}
				?>
				<br>
				<span><?php esc_html_e( 'your gifts will come your way as soon as possible!', 'employer-credit-shop' ); ?></span>
			</h1>

			<?php if ( $email ) : ?>
				<p class="ecs-success__message">
					<?php
					echo esc_html__( "We've sent a confirmation to ", 'employer-credit-shop' );
					echo '<strong>' . esc_html( $email ) . '</strong>.';
					?>
				</p>
			<?php endif; ?>

			<div class="ecs-success__meta">
				<div class="ecs-success__meta-item">
					<span class="ecs-success__meta-label"><?php esc_html_e( 'Order', 'employer-credit-shop' ); ?></span>
					<span class="ecs-success__meta-value">#<?php echo esc_html( $order->get_order_number() ); ?></span>
				</div>
				<div class="ecs-success__meta-item">
					<span class="ecs-success__meta-label"><?php esc_html_e( 'Date', 'employer-credit-shop' ); ?></span>
					<span class="ecs-success__meta-value"><?php echo esc_html( $date ); ?></span>
				</div>
				<div class="ecs-success__meta-item">
					<span class="ecs-success__meta-label"><?php esc_html_e( 'Total', 'employer-credit-shop' ); ?></span>
					<span class="ecs-success__meta-value ecs-success__meta-value--amber">
						<?php printf( esc_html( _n( '%d credit', '%d credits', $total_tokens, 'employer-credit-shop' ) ), (int) $total_tokens ); ?>
					</span>
				</div>
			</div>

		</section>
		<?php
	}

	/* --------------------------------------------------------
	 * Pickup location (only for pickup orders)
	 * ------------------------------------------------------ */

	public function render_pickup_location( $order ): void {
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$delivery = ECS_Delivery::for_order( $order );
		if ( ECS_Delivery::PICKUP !== $delivery['method'] ) {
			return;
		}
		?>
		<div class="ecs-pickup-info">
			<strong><?php esc_html_e( 'Pickup location:', 'employer-credit-shop' ); ?></strong>
			<?php echo esc_html( $delivery['location'] ); ?>
		</div>
		<?php
	}

	/* --------------------------------------------------------
	 * Close-page note
	 * ------------------------------------------------------ */

	public function render_close_message( $order_id ): void {
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}
		?>
		<div class="ecs-close-message">
			<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
			<?php esc_html_e( 'You can now close this page.', 'employer-credit-shop' ); ?>
		</div>
		<?php
	}
}

new ECS_Order_Received();
