<?php
/**
 * A credit shopper's cart only takes products from the Shop it is pinned to.
 * Run: php tests/test-cart-isolation.php
 */

require __DIR__ . '/bootstrap.php';

/*
 * Stand-ins kept in this file rather than in bootstrap.php so they cannot
 * clash with other test files' stand-ins.
 */

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return true; }
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return true; }
}

// The logged-in shopper: user 7, with active invites for Shops 100 and 200.
$GLOBALS['ecs_test_user_id']      = 7;
$GLOBALS['ecs_test_active_shops'] = array( 7 => array( 200, 100 ) );

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() { return $GLOBALS['ecs_test_user_id'] > 0; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return $GLOBALS['ecs_test_user_id']; }
}

// The page the request is for: a Shop landing page, or nothing in particular.
$GLOBALS['ecs_test_queried_shop'] = 0;

if ( ! function_exists( 'is_singular' ) ) {
	function is_singular( $post_type = '' ) { return 'shop' === $post_type && $GLOBALS['ecs_test_queried_shop'] > 0; }
}
if ( ! function_exists( 'get_queried_object_id' ) ) {
	function get_queried_object_id() { return $GLOBALS['ecs_test_queried_shop']; }
}

// Each Shop's product list (the ecs_shop_products field) and charity products.
$GLOBALS['ecs_test_shop_products'] = array(
	100 => array( 1, 2 ),
	200 => array( 3 ),
	300 => array( 4 ), // A Shop the shopper has no invite for.
);
$GLOBALS['ecs_test_charity_products'] = array(
	100 => array( 9 ),
);

if ( ! function_exists( 'get_field' ) ) {
	function get_field( $field, $post_id ) {
		return 'ecs_shop_products' === $field ? ( $GLOBALS['ecs_test_shop_products'][ (int) $post_id ] ?? false ) : false;
	}
}

$GLOBALS['ecs_test_notices'] = array();
if ( ! function_exists( 'wc_add_notice' ) ) {
	function wc_add_notice( $message, $type = 'success' ) { $GLOBALS['ecs_test_notices'][] = array( $type, $message ); }
}

/** Fake WC cart: only whether it holds anything matters here. */
class Fake_Cart_Contents {
	public array $items = array();
	public function is_empty() { return ! $this->items; }
	public function get_cart() { return $this->items; }
}

/** Fake WC session: a key/value store. */
class Fake_Session {
	public array $data = array();
	public function get( $key, $default = null ) { return $this->data[ $key ] ?? $default; }
	public function set( $key, $value ) { $this->data[ $key ] = $value; }
	public function __unset( $key ) { unset( $this->data[ $key ] ); }
}

$GLOBALS['ecs_test_wc'] = (object) array( 'cart' => new Fake_Cart_Contents(), 'session' => new Fake_Session() );

if ( ! function_exists( 'WC' ) ) {
	function WC() { return $GLOBALS['ecs_test_wc']; }
}

/**
 * Fake $wpdb answering the one query the cart check makes: the Shops the
 * user holds an active invite for, newest first.
 */
class Fake_Invite_Wpdb {
	public function prepare( $query, ...$args ) { return $args; }
	public function get_col( $prepared ) {
		return $GLOBALS['ecs_test_active_shops'][ (int) $prepared[1] ] ?? array();
	}
}
$GLOBALS['wpdb'] = new Fake_Invite_Wpdb();

if ( ! class_exists( 'ECS_Invite' ) ) {
	class ECS_Invite {
		public static function table(): string { return 'wp_ecs_invites'; }
	}
}
if ( ! class_exists( 'ECS_Auth' ) ) {
	class ECS_Auth {
		public static function user_has_any_active_invite(): bool {
			return ! empty( $GLOBALS['ecs_test_active_shops'][ get_current_user_id() ] );
		}
		public static function get_invite_for_shop( int $shop_id ): ?object {
			$active = in_array( $shop_id, $GLOBALS['ecs_test_active_shops'][ get_current_user_id() ] ?? array(), true );
			return $active ? (object) array( 'shop_id' => $shop_id, 'status' => 'active' ) : null;
		}
	}
}
if ( ! class_exists( 'ECS_Checkout_Validation' ) ) {
	class ECS_Checkout_Validation {
		public static function charity_product_ids_for_shop( int $shop_id ): array {
			return $GLOBALS['ecs_test_charity_products'][ $shop_id ] ?? array();
		}
	}
}

require ECS_PLUGIN_DIR . 'includes/class-ecs-shop-context.php';
require ECS_PLUGIN_DIR . 'includes/class-ecs-security.php';

/**
 * A fresh request: the cart holds $cart_items, the session pins $pinned_shop
 * (0 for none) and the request is for $queried_shop's landing page (0 for
 * none).
 */
function given_cart( array $cart_items, int $pinned_shop = 0, int $queried_shop = 0 ): void {
	$GLOBALS['ecs_test_wc']->cart->items  = $cart_items;
	$GLOBALS['ecs_test_wc']->session->data = $pinned_shop ? array( ECS_Shop_Context::CART_SHOP_SESSION_KEY => $pinned_shop ) : array();
	$GLOBALS['ecs_test_queried_shop']      = $queried_shop;
	$GLOBALS['ecs_test_notices']           = array();
}

function can_add( int $product_id ): bool {
	return ( new ECS_Security() )->validate_add_to_cart( true, $product_id );
}

function error_shown(): bool {
	foreach ( $GLOBALS['ecs_test_notices'] as $notice ) {
		if ( 'error' === $notice[0] ) {
			return true;
		}
	}
	return false;
}

$one_item_cart = array( 'line' => array( 'product_id' => 1 ) );

// A cart with items: only products of the Shop it is pinned to.
given_cart( $one_item_cart, 100 );
check( 'a product of the pinned Shop can be added to a cart with items', can_add( 2 ) );
check( 'a charity product of the pinned Shop can be added to a cart with items', can_add( 9 ) );
given_cart( $one_item_cart, 100 );
check( "another Shop's product cannot be added to a cart with items", ! can_add( 3 ) );
check( "refusing another Shop's product says why", error_shown() );

// An empty cart that is still pinned (its last item was removed): the add
// is checked against the pinned Shop too.
given_cart( array(), 100 );
check( 'a product of the pinned Shop can be added to an empty cart', can_add( 1 ) );
given_cart( array(), 100 );
check( 'a product of no Shop cannot be added to an empty pinned cart', ! can_add( 5 ) );
check( 'refusing a product of no Shop says why', error_shown() );
given_cart( array(), 100 );
check( "another Shop's product cannot be added to an empty cart pinned to this one", ! can_add( 3 ) );

// An empty cart on a Shop's landing page: the add pins that Shop, so the
// product must be one of its products.
given_cart( array(), 0, 100 );
check( "a product of the Shop being viewed can be added to an empty cart", can_add( 2 ) );
given_cart( array(), 0, 100 );
check( "another Shop's product cannot be added from this Shop's page", ! can_add( 3 ) );
given_cart( array(), 0, 100 );
check( 'a product of no Shop cannot be added from a Shop page', ! can_add( 5 ) );

// An empty cart on the page of a Shop the shopper has no invite for: that
// page cannot pick the Shop, so its products stay out.
given_cart( array(), 0, 300 );
check( "a product of a Shop the shopper isn't invited to cannot be added from its page", ! can_add( 4 ) );

// An empty cart with nothing to go on: the product picks the Shop, among
// the shopper's active invites.
given_cart( array() );
check( "a product of one of the shopper's Shops can be added to an empty cart", can_add( 3 ) );
given_cart( array() );
check( "a product of none of the shopper's Shops cannot be added", ! can_add( 5 ) );

// People without an active invite shop the ordinary WooCommerce way.
$GLOBALS['ecs_test_user_id'] = 8;
given_cart( array(), 100 );
check( 'the check leaves people without an invite alone', can_add( 5 ) );

finish();
