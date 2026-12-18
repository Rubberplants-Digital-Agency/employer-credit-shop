<?php
/**
 * Amounts in WooCommerce's order emails follow the Order being emailed:
 * credits for a credit Order, euros for an ordinary order, whatever the
 * shopper's invite state is when the email is sent.
 * Run: php tests/test-order-email-credits.php
 */

require __DIR__ . '/bootstrap.php';

/*
 * Hooks, request state, WooCommerce price formatting and the plugin classes
 * ECS_Token_Display leans on, kept in this file rather than in bootstrap.php
 * so they cannot clash with other test files' stand-ins.
 */
$GLOBALS['ecs_test_hooks']     = array();
$GLOBALS['ecs_test_logged_in'] = true;

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['ecs_test_hooks'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return add_action( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		$callbacks = $GLOBALS['ecs_test_hooks'][ $hook ] ?? array();
		ksort( $callbacks );
		foreach ( $callbacks as $at_priority ) {
			foreach ( $at_priority as list( $callback, $accepted_args ) ) {
				$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$callbacks = $GLOBALS['ecs_test_hooks'][ $hook ] ?? array();
		ksort( $callbacks );
		foreach ( $callbacks as $at_priority ) {
			foreach ( $at_priority as list( $callback, $accepted_args ) ) {
				$callback( ...array_slice( $args, 0, $accepted_args ) );
			}
		}
	}
}

// The checkout request: a front-end wc-ajax=checkout call, not an admin page.
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() { return $GLOBALS['ecs_test_logged_in']; }
}
if ( ! function_exists( 'is_singular' ) ) {
	function is_singular( $post_types = '' ) { return false; }
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() { return false; }
}
if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax() { return false; }
}
if ( ! function_exists( 'is_order_received_page' ) ) {
	function is_order_received_page() { return false; }
}
if ( ! function_exists( 'is_view_order_page' ) ) {
	function is_view_order_page() { return false; }
}

// wc_price() as WooCommerce builds it: currency symbol, amount, then the filter.
if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
	function get_woocommerce_currency_symbol( $currency = '' ) {
		return apply_filters( 'woocommerce_currency_symbol', '&euro;', 'EUR' );
	}
}
if ( ! function_exists( 'wc_price' ) ) {
	function wc_price( $price, $args = array() ) {
		$return = '<span class="woocommerce-Price-amount amount">' . get_woocommerce_currency_symbol()
			. number_format( (float) $price, 2, ',', '.' ) . '</span>';
		return apply_filters( 'wc_price', $return, $price, $args, (float) $price, $price );
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order extends Fake_Order {}
}

if ( ! class_exists( 'Employer_Credit_Shop' ) ) {
	class Employer_Credit_Shop {
		public static function euros_to_tokens( float $euros ): int { return (int) ceil( $euros * 3 ); }
	}
}

if ( ! class_exists( 'ECS_Auth' ) ) {
	/** Whether the logged-in shopper still holds an active invite anywhere. */
	class ECS_Auth {
		public static bool $has_active_invite = false;
		public static function user_has_any_active_invite(): bool { return self::$has_active_invite; }
	}
}

if ( ! class_exists( 'ECS_Capabilities' ) ) {
	class ECS_Capabilities {
		public static function can_preview_shops(): bool { return false; }
	}
}

if ( ! class_exists( 'ECS_Shop_Layout' ) ) {
	class ECS_Shop_Layout {
		public static function is_shop_session(): bool { return false; }
	}
}

require ECS_PLUGIN_DIR . 'includes/class-ecs-token-display.php';

/**
 * The amounts WooCommerce's email-order-details.php formats with wc_price()
 * between its before- and after-order-table hooks, and which the plugin's
 * order totals and line subtotal filters do not rewrite: shipping, a fee and
 * a discount row.
 */
function render_email_amounts( WC_Order $order ): array {
	do_action( 'woocommerce_email_before_order_table', $order, true, false, null );
	$amounts = array(
		'shipping' => wc_price( 4.95 ),
		'fee'      => wc_price( 2.00 ),
		'discount' => '-' . wc_price( 5.00 ),
	);
	do_action( 'woocommerce_email_after_order_table', $order, true, false, null );
	return $amounts;
}

function in_credits( array $amounts ): bool {
	return false !== strpos( $amounts['shipping'], '15 credits' )
		&& false !== strpos( $amounts['fee'], '6 credits' )
		&& false !== strpos( $amounts['discount'], '15 credits' )
		&& false === strpos( implode( '', $amounts ), '&euro;' );
}

function in_euros( array $amounts ): bool {
	return false !== strpos( $amounts['shipping'], '&euro;4,95' )
		&& false !== strpos( $amounts['fee'], '&euro;2,00' )
		&& false !== strpos( $amounts['discount'], '&euro;5,00' )
		&& false === strpos( implode( '', $amounts ), 'credit' );
}

$credit_order   = new WC_Order( array( 'ecs_shop_id' => 42, 'ecs_token_total' => 30 ) );
$ordinary_order = new WC_Order();

/* -- The shopper's only invite was claimed for this Order ------------------ */

ECS_Auth::$has_active_invite = false;
$amounts = render_email_amounts( $credit_order );
check(
	'credit Order email shows credits after the shopper\'s only invite was claimed',
	in_credits( $amounts ),
	var_export( $amounts, true )
);

ECS_Auth::$has_active_invite = false;
$GLOBALS['ecs_test_logged_in'] = false;
$amounts = render_email_amounts( $credit_order );
check(
	'credit Order email shows credits when sent with nobody logged in',
	in_credits( $amounts ),
	var_export( $amounts, true )
);
$GLOBALS['ecs_test_logged_in'] = true;

/* -- The shopper still holds another active invite ------------------------- */

ECS_Auth::$has_active_invite = true;
$amounts = render_email_amounts( $credit_order );
check(
	'credit Order email shows credits while the shopper has another active invite',
	in_credits( $amounts ),
	var_export( $amounts, true )
);

/* -- Ordinary WooCommerce orders stay in euros ----------------------------- */

ECS_Auth::$has_active_invite = false;
$amounts = render_email_amounts( $ordinary_order );
check( 'ordinary order email shows euros', in_euros( $amounts ), var_export( $amounts, true ) );

ECS_Auth::$has_active_invite = true;
$amounts = render_email_amounts( $ordinary_order );
check(
	'ordinary order email shows euros even while a credit shopper is logged in',
	in_euros( $amounts ),
	var_export( $amounts, true )
);

/* -- Nothing leaks past the email being rendered --------------------------- */

ECS_Auth::$has_active_invite = false;
render_email_amounts( $credit_order );
$amounts = render_email_amounts( $ordinary_order );
check(
	'ordinary order email sent after a credit Order email in the same request shows euros',
	in_euros( $amounts ),
	var_export( $amounts, true )
);

ECS_Auth::$has_active_invite = false;
render_email_amounts( $credit_order );
$after = wc_price( 4.95 );
check(
	'after a credit Order email, prices outside emails follow the invite again (none: euros)',
	false !== strpos( $after, '&euro;4,95' ),
	$after
);

ECS_Auth::$has_active_invite = true;
render_email_amounts( $ordinary_order );
$after = wc_price( 4.95 );
check(
	'after an ordinary order email, prices outside emails follow the invite again (active: credits)',
	false !== strpos( $after, '15 credits' ),
	$after
);

finish();
