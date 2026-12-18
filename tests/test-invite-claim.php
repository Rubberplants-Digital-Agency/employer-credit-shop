<?php
/**
 * Paying with credits claims the invite, so one invite pays for exactly one
 * Order. Run: php tests/test-invite-claim.php
 */

require __DIR__ . '/bootstrap.php';

/* --------------------------------------------------------
 * Stand-ins for the gateway's WordPress/WooCommerce collaborators
 * ------------------------------------------------------ */

/**
 * Fake $wpdb holding the invites table in memory. update() behaves like
 * wpdb::update() on MySQL: one UPDATE ... SET data WHERE every where-column
 * matches, returning the number of rows it changed (MySQL counts a row only
 * when a value actually changes).
 */
class Fake_Wpdb {
	public $prefix = 'wp_';
	public array $invites = array();

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		if ( 'wp_ecs_invites' !== $table ) {
			return false;
		}
		$changed = 0;
		foreach ( $this->invites as $id => $row ) {
			foreach ( $where as $column => $value ) {
				if ( (string) $row[ $column ] !== (string) $value ) {
					continue 2;
				}
			}
			$updated = array_merge( $row, $data );
			if ( $updated !== $row ) {
				$this->invites[ $id ] = $updated;
				$changed++;
			}
		}
		return $changed;
	}
}

$GLOBALS['wpdb'] = new Fake_Wpdb();

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { return true; }
function is_user_logged_in() { return true; }
function current_time( $type ) { return '2026-12-18 10:00:00'; }
function get_field( $field, $post_id ) { return 'Acme'; }
function get_the_title( $post_id ) { return 'Acme'; }

$GLOBALS['ecs_test_notices'] = array();
function wc_add_notice( $message, $type = 'success' ) { $GLOBALS['ecs_test_notices'][] = array( $type, $message ); }

$GLOBALS['ecs_test_orders'] = array();
function wc_get_order( $order_id ) { return $GLOBALS['ecs_test_orders'][ $order_id ] ?? false; }

class Fake_Cart {
	public function empty_cart() {}
}
function WC() {
	static $wc;
	if ( ! $wc ) {
		$wc       = new stdClass();
		$wc->cart = new Fake_Cart();
	}
	return $wc;
}

class WC_Payment_Gateway {
	public function get_return_url( $order = null ) { return 'https://example.com/order-received/'; }
}

/**
 * Fake WC_Order. WC_Order::payment_complete() runs hooks before it saves the
 * Order as paid (woocommerce_pre_payment_complete) and after
 * (woocommerce_payment_complete). It catches an Exception from a hook and
 * returns false, but lets an Error through. $payment picks what happens:
 * 'pays', or 'fails' / 'throws' before the save, or 'fails after paid' /
 * 'throws after paid' once the Order is saved as paid.
 */
class WC_Order {
	public int $tokens;
	public bool $paid = false;
	public string $payment;

	public function __construct( int $tokens, string $payment = 'pays' ) {
		$this->tokens  = $tokens;
		$this->payment = $payment;
	}

	public function update_meta_data( $key, $value ) {}
	public function add_order_note( $note ) {}
	public function save() {}
	public function get_billing_email() { return ''; }
	public function is_paid() { return $this->paid; }

	public function payment_complete( $transaction_id = '' ) {
		if ( 'fails' === $this->payment ) {
			return false;
		}
		if ( 'throws' === $this->payment ) {
			throw new Error( 'A payment hook broke.' );
		}
		$this->paid = true;
		if ( 'fails after paid' === $this->payment ) {
			return false;
		}
		if ( 'throws after paid' === $this->payment ) {
			throw new Error( 'A payment hook broke.' );
		}
		return true;
	}
}

class Employer_Credit_Shop {
	public static function order_tokens( WC_Order $order ): int { return $order->tokens; }
}

/**
 * The invite the checkout request read for the shopper. Each request reads it
 * once at the start, so two requests submitted together both see it active.
 */
class ECS_Auth {
	public static ?object $current_invite = null;
	public static function get_current_invite(): ?object { return self::$current_invite; }
}

require ECS_PLUGIN_DIR . 'includes/class-ecs-invite.php';
require ECS_PLUGIN_DIR . 'includes/class-ecs-payment-gateway.php';

/* --------------------------------------------------------
 * Helpers
 * ------------------------------------------------------ */

function give_active_invite( int $id, int $balance ): void {
	$GLOBALS['wpdb']->invites[ $id ] = array(
		'id'            => $id,
		'shop_id'       => 7,
		'status'        => 'active',
		'token_balance' => $balance,
		'completed_at'  => null,
	);
}

/** What a checkout request sees when it looks up the shopper's invite. */
function read_invite( int $id ): object {
	return (object) $GLOBALS['wpdb']->invites[ $id ];
}

function invite_status( int $id ): string {
	return $GLOBALS['wpdb']->invites[ $id ]['status'];
}

function checkout( int $order_id, WC_Order $order, object $invite_seen ): array {
	$GLOBALS['ecs_test_orders'][ $order_id ] = $order;
	$GLOBALS['ecs_test_notices']             = array();
	ECS_Auth::$current_invite                = $invite_seen;
	return ( new ECS_Payment_Gateway() )->process_payment( $order_id );
}

function notice_shown( string $message ): bool {
	return in_array( array( 'error', $message ), $GLOBALS['ecs_test_notices'], true );
}

/* --------------------------------------------------------
 * Two checkouts submitted at the same moment
 * ------------------------------------------------------ */

give_active_invite( 1, 100 );
$first_request_sees  = read_invite( 1 );
$second_request_sees = read_invite( 1 );

$first_order  = new WC_Order( 60 );
$second_order = new WC_Order( 60 );

$first  = checkout( 101, $first_order, $first_request_sees );
$second = checkout( 102, $second_order, $second_request_sees );

check( 'first checkout pays its Order', 'success' === $first['result'] && $first_order->paid );
check( 'invite is completed after the first Order', 'completed' === invite_status( 1 ), invite_status( 1 ) );
check( 'second concurrent checkout fails', 'failure' === $second['result'], $second['result'] );
check( 'second concurrent checkout does not pay its Order', ! $second_order->paid );
check( 'second concurrent checkout says the invite is no longer active', notice_shown( 'Your invite is no longer active.' ), print_r( $GLOBALS['ecs_test_notices'], true ) );

/* --------------------------------------------------------
 * Payment fails after the invite was claimed
 * ------------------------------------------------------ */

give_active_invite( 2, 100 );
$failing_order = new WC_Order( 60, 'fails' );

$failed = checkout( 201, $failing_order, read_invite( 2 ) );

check( 'checkout whose payment fails reports failure', 'failure' === $failed['result'], $failed['result'] );
check( 'invite is active again after the payment failed', 'active' === invite_status( 2 ), invite_status( 2 ) );

$retry_order = new WC_Order( 60 );
$retry       = checkout( 202, $retry_order, read_invite( 2 ) );

check( 'shopper can check out again after a failed payment', 'success' === $retry['result'] && $retry_order->paid );

/* --------------------------------------------------------
 * Paying the Order throws after the invite was claimed
 * ------------------------------------------------------ */

give_active_invite( 3, 100 );
$thrown = null;
try {
	checkout( 301, new WC_Order( 60, 'throws' ), read_invite( 3 ) );
} catch ( Error $e ) {
	$thrown = $e;
}

check( 'error while paying still reaches WooCommerce', null !== $thrown );
check( 'invite is active again after an error while paying', 'active' === invite_status( 3 ), invite_status( 3 ) );

/* --------------------------------------------------------
 * A payment hook fails after the Order was saved as paid
 * ------------------------------------------------------ */

foreach ( array( 'fails after paid', 'throws after paid' ) as $i => $payment ) {
	$invite_id = 4 + $i;
	give_active_invite( $invite_id, 100 );
	try {
		checkout( 400 + 10 * $i, new WC_Order( 60, $payment ), read_invite( $invite_id ) );
	} catch ( Error $e ) {
		// The Error reaches WooCommerce; checked above.
	}

	check( "invite stays completed when a hook $payment", 'completed' === invite_status( $invite_id ), invite_status( $invite_id ) );

	$another_order = new WC_Order( 60 );
	$another       = checkout( 401 + 10 * $i, $another_order, read_invite( $invite_id ) );
	check( "no second Order is paid when a hook $payment", 'failure' === $another['result'] && ! $another_order->paid );
}

finish();
