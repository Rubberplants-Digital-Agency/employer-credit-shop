<?php
/**
 * Cart drawer shell. Dynamic parts (items, charity, totals) refresh via AJAX.
 */

defined( 'ABSPATH' ) || exit;

$state             = ECS_Cart_Drawer::get_state();
$checkout_disabled = ( 0 !== (int) $state['remaining'] ) || ( 0 === (int) $state['count'] );
?>

<div class="ecs-drawer-overlay" id="ecs-drawer-overlay" aria-hidden="true"></div>

<aside class="ecs-drawer" id="ecs-drawer" role="dialog" aria-hidden="true" aria-label="<?php esc_attr_e( 'Shopping cart', 'employer-credit-shop' ); ?>">

	<div class="ecs-drawer__header">
		<div class="ecs-drawer__header-top">
			<div class="ecs-drawer__title">
				<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>
				<span><?php esc_html_e( 'Your Cart', 'employer-credit-shop' ); ?></span>
				<span class="ecs-drawer__count" id="ecs-drawer-count">
					<?php printf( esc_html( _n( '%d item', '%d items', $state['count'], 'employer-credit-shop' ) ), (int) $state['count'] ); ?>
				</span>
			</div>
			<button type="button" class="ecs-drawer__close" id="ecs-drawer-close" aria-label="<?php esc_attr_e( 'Close cart', 'employer-credit-shop' ); ?>">
				<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
			</button>
		</div>
		<div class="ecs-drawer__balance">
			<div class="ecs-drawer__balance-label"><?php esc_html_e( 'Credit Balance', 'employer-credit-shop' ); ?></div>
			<div class="ecs-drawer__balance-row">
				<div class="ecs-drawer__balance-value">
					<span id="ecs-drawer-remaining"><?php echo esc_html( $state['remaining'] ); ?></span>
					<span class="ecs-drawer__balance-suffix"><?php esc_html_e( 'remaining', 'employer-credit-shop' ); ?></span>
				</div>
				<div class="ecs-drawer__balance-total">
					<?php esc_html_e( 'of', 'employer-credit-shop' ); ?>
					<span id="ecs-drawer-balance"><?php echo esc_html( $state['balance'] ); ?></span>
					<?php esc_html_e( 'total', 'employer-credit-shop' ); ?>
				</div>
			</div>
			<div class="ecs-drawer__balance-bar">
				<div class="ecs-drawer__balance-bar-fill" id="ecs-drawer-bar" style="width: <?php echo esc_attr( $state['remaining_pct'] ); ?>%;"></div>
			</div>
		</div>
	</div>

	<div class="ecs-drawer__body" id="ecs-drawer-body">
		<?php echo $state['body_html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
	</div>

	<div class="ecs-drawer__footer">
		<div class="ecs-drawer__summary">
			<div class="ecs-drawer__summary-row ecs-drawer__summary-row--total">
				<span class="ecs-drawer__summary-label"><?php esc_html_e( 'Total', 'employer-credit-shop' ); ?></span>
				<span class="ecs-drawer__summary-value" id="ecs-drawer-total-value">
					<?php printf( esc_html( _n( '%d credit', '%d credits', $state['cart_tokens'], 'employer-credit-shop' ) ), (int) $state['cart_tokens'] ); ?>
				</span>
			</div>
		</div>
		<a class="ecs-drawer__checkout<?php echo $checkout_disabled ? ' is-disabled' : ''; ?>" id="ecs-drawer-checkout" href="<?php echo esc_url( wc_get_checkout_url() ); ?>" aria-disabled="<?php echo $checkout_disabled ? 'true' : 'false'; ?>">
			<?php esc_html_e( 'Proceed to Checkout', 'employer-credit-shop' ); ?>
			<svg class="ecs-drawer__checkout-arrow" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg>
		</a>
		<button type="button" class="ecs-drawer__continue" id="ecs-drawer-continue">
			<?php esc_html_e( '← Continue shopping', 'employer-credit-shop' ); ?>
		</button>
	</div>

</aside>
