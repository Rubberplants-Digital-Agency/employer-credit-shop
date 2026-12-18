<?php
/**
 * The invite admin actions (revoke, reset, delete) only act on, and only
 * return the invite counts of, a Shop the user may manage.
 * Run: php tests/test-invite-admin-actions.php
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
if ( ! function_exists( 'check_ajax_referer' ) ) {
	function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) { return 1; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) { return abs( (int) $value ); }
}

// wp_send_json_*() print the reply and end the request.
class Admin_Json_Reply extends Exception {
	public array $body;
	public function __construct( array $body ) {
		parent::__construct( 'json reply' );
		$this->body = $body;
	}
}
if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null ) { throw new Admin_Json_Reply( array( 'success' => true, 'data' => $data ) ); }
}
if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( $data = null ) { throw new Admin_Json_Reply( array( 'success' => false, 'data' => $data ) ); }
}

/*
 * Posts and the current user. The user may edit the Shops listed in
 * ecs_test_editable, which is what current_user_can( 'edit_post', $id )
 * answers for a Shop once map_meta_cap has mapped it to the Shop
 * capabilities (see tests/test-shop-capabilities.php for that mapping).
 */
$GLOBALS['ecs_test_post_types'] = array( 10 => 'shop', 20 => 'shop' );
$GLOBALS['ecs_test_editable']   = array( 10 );

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post = null ) { return $GLOBALS['ecs_test_post_types'][ (int) $post ] ?? false; }
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability, ...$args ) {
		return 'edit_post' === $capability && in_array( (int) ( $args[0] ?? 0 ), $GLOBALS['ecs_test_editable'], true );
	}
}

/**
 * The invite store, in memory. Invite 1 belongs to Shop 10, which the user
 * may manage; invite 2 to Shop 20, which they may not. get_counts() records
 * which Shops' counts were read.
 *
 * Deliberately not behind a class_exists() guard: this is a spy the test reads
 * back, so silently falling back to the real class would hide failures.
 */
class ECS_Invite {
	public static array $invites     = array();
	public static array $counts_read = array();
	public static array $changed     = array();

	public static function reset_store(): void {
		self::$invites     = array(
			1 => (object) array( 'id' => 1, 'shop_id' => 10, 'status' => 'active' ),
			2 => (object) array( 'id' => 2, 'shop_id' => 20, 'status' => 'active' ),
		);
		self::$counts_read = array();
		self::$changed     = array();
	}

	public static function get_by_id( int $id ) { return self::$invites[ $id ] ?? null; }

	public static function revoke_invite( int $id ): bool { self::$changed[] = "revoke $id"; return true; }

	public static function reset_invite( int $id, bool $resend_email = false ): bool { self::$changed[] = "reset $id"; return true; }

	public static function delete_invite( int $id ): bool { self::$changed[] = "delete $id"; return true; }

	public static function get_counts( int $shop_id ): array {
		self::$counts_read[] = $shop_id;
		return array( 'shop' => $shop_id, 'total' => 1 );
	}
}

require ECS_PLUGIN_DIR . 'includes/class-ecs-capabilities.php';
require ECS_PLUGIN_DIR . 'admin/class-ecs-admin-invite.php';

/** Post $post to the admin action $method and return the JSON reply. */
function post_action( string $method, array $post ): array {
	ECS_Invite::reset_store();
	$_POST = array_merge( array( 'nonce' => 'nonce' ), $post );
	try {
		( new ECS_Admin_Invite() )->$method();
	} catch ( Admin_Json_Reply $reply ) {
		return $reply->body;
	}
	return array( 'success' => null, 'data' => 'no reply' );
}

$actions = array(
	'revoke' => 'ajax_revoke_invite',
	'reset'  => 'ajax_reset_invite',
	'delete' => 'ajax_delete_invite',
);

foreach ( $actions as $name => $method ) {
	// The user's own Shop's invite: done, with that Shop's counts.
	$reply = post_action( $method, array( 'invite_id' => 1, 'shop_id' => 10 ) );
	check( "$name succeeds for an invite of a Shop the user manages", true === $reply['success'] );
	check( "$name returns the counts of the invite's Shop", 10 === ( $reply['data']['counts']['shop'] ?? null ) );

	// The request names a Shop the user may not manage: its counts are not
	// read, let alone returned.
	$reply = post_action( $method, array( 'invite_id' => 1, 'shop_id' => 20 ) );
	check( "$name does not return the counts of a Shop the user may not manage", 20 !== ( $reply['data']['counts']['shop'] ?? null ) );
	check( "$name does not read the counts of a Shop the user may not manage", ! in_array( 20, ECS_Invite::$counts_read, true ), 'read: ' . implode( ', ', ECS_Invite::$counts_read ) );

	// An invite of a Shop the user may not manage: refused, untouched, no counts.
	$reply = post_action( $method, array( 'invite_id' => 2, 'shop_id' => 20 ) );
	check( "$name is refused for an invite of a Shop the user may not manage", false === $reply['success'] );
	check( "$name leaves that invite alone", ! ECS_Invite::$changed, implode( ', ', ECS_Invite::$changed ) );
	check( "$name returns no counts when refused", ! isset( $reply['data']['counts'] ) && ! ECS_Invite::$counts_read );

	// The request names the user's own Shop for someone else's invite.
	$reply = post_action( $method, array( 'invite_id' => 2, 'shop_id' => 10 ) );
	check( "$name is refused when only the Shop named in the request is the user's", false === $reply['success'] && ! ECS_Invite::$changed );
}

finish();
