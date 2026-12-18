<?php
/**
 * Invite links only log people into shopper accounts.
 * Run: php tests/test-invite-login.php
 */

require __DIR__ . '/bootstrap.php';

/**
 * Roles as WordPress and WooCommerce register them on a fresh install, plus
 * the plugin's own credit_shopper role (see ECS_Install::create_roles()).
 * The staff roles are trimmed to a few telling capabilities.
 */
$GLOBALS['ecs_test_roles'] = array(
	'administrator'  => array( 'manage_options' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'delete_users' => true, 'read' => true, 'level_10' => true ),
	'editor'         => array( 'edit_posts' => true, 'edit_others_posts' => true, 'read' => true, 'level_7' => true ),
	'author'         => array( 'edit_posts' => true, 'upload_files' => true, 'read' => true, 'level_2' => true ),
	'shop_manager'   => array( 'manage_woocommerce' => true, 'edit_posts' => true, 'edit_others_posts' => true, 'read' => true, 'level_9' => true ),
	'subscriber'     => array( 'read' => true, 'level_0' => true ),
	'customer'       => array( 'read' => true ),
	'credit_shopper' => array( 'read' => true ),
);

function get_role( $role ) {
	$caps = $GLOBALS['ecs_test_roles'][ $role ] ?? null;
	return null === $caps ? null : (object) array( 'name' => $role, 'capabilities' => $caps );
}

/**
 * Fake WP_User. $caps is the per-user array WordPress keeps in user meta:
 * role names plus any capability granted to (or taken from) this user alone.
 * roles and allcaps are derived from it as WP_User::get_role_caps() does:
 * role capabilities first, per-user entries on top.
 */
class WP_User {
	public $ID;
	public $user_login;
	public $user_email;
	public $caps;
	public $roles   = array();
	public $allcaps = array();

	public function __construct( int $id, string $email, array $caps ) {
		$this->ID         = $id;
		$this->user_email = $email;
		$this->user_login = strstr( $email, '@', true );
		$this->caps       = $caps;
		$this->refresh();
	}

	private function refresh(): void {
		$this->roles   = array_values( array_filter( array_keys( $this->caps ), function ( $key ) {
			return isset( $GLOBALS['ecs_test_roles'][ $key ] );
		} ) );
		$this->allcaps = array();
		foreach ( $this->roles as $role ) {
			$this->allcaps = array_merge( $this->allcaps, $GLOBALS['ecs_test_roles'][ $role ] );
		}
		$this->allcaps = array_merge( $this->allcaps, $this->caps );
	}

	public function add_role( $role ) {
		$this->caps[ $role ] = true;
		$this->refresh();
	}

	public function exists() { return $this->ID > 0; }

	/**
	 * Like WP_User::has_cap() for a primitive capability: allcaps, after the
	 * user_has_cap filter, which tests feed through ecs_test_runtime_caps.
	 */
	public function has_cap( $cap ) {
		$caps = array_merge( $this->allcaps, $GLOBALS['ecs_test_runtime_caps'][ $this->ID ] ?? array() );
		return ! empty( $caps[ $cap ] );
	}
}

// Capabilities a user_has_cap filter grants at run time, by user id.
$GLOBALS['ecs_test_runtime_caps'] = array();

class WP_Error {
	private $code;
	private $message;
	private $data;

	public function __construct( $code = '', $message = '', $data = '' ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

// Single site unless a test switches multisite on. Super admins by user id;
// only the multisite answer is modelled (on a single site WordPress answers
// from the delete_users capability, and the plugin only asks on multisite).
$GLOBALS['ecs_test_multisite']    = false;
$GLOBALS['ecs_test_super_admins'] = array();

function is_multisite() { return $GLOBALS['ecs_test_multisite']; }

function is_super_admin( $user_id = false ) {
	return is_multisite() && in_array( (int) $user_id, $GLOBALS['ecs_test_super_admins'], true );
}

// The current site is site 1. Network sites each account belongs to, by
// user id; an account not listed belongs to this site only.
$GLOBALS['ecs_test_user_sites'] = array();

function get_current_blog_id() { return 1; }

/** Like core: sites the user belongs to, keyed by site id. */
function get_blogs_of_user( $user_id ) {
	$sites = array();
	foreach ( $GLOBALS['ecs_test_user_sites'][ (int) $user_id ] ?? array( 1 ) as $site_id ) {
		$sites[ $site_id ] = (object) array( 'userblog_id' => $site_id );
	}
	return $sites;
}

// ECS_Auth keeps the invite being verified in the PHP session; start it
// before any output.
session_start();

function add_action() {}
function add_filter() {}
function do_action() {}
function check_ajax_referer() { return 1; }
function sanitize_email( $email ) { return trim( (string) $email ); }
function sanitize_user( $name ) { return preg_replace( '/[^a-z0-9_.@-]/i', '', (string) $name ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_generate_password() { return 'generated'; }

// Transients: the failed-attempt counter.
$GLOBALS['ecs_test_transients'] = array();
function get_transient( $key ) { return $GLOBALS['ecs_test_transients'][ $key ] ?? false; }
function set_transient( $key, $value ) { $GLOBALS['ecs_test_transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['ecs_test_transients'][ $key ] ); return true; }

// The page being viewed: Shop 42 unless a test says otherwise.
$GLOBALS['ecs_test_current_post'] = 42;
function is_singular( $post_type = '' ) { return 'shop' === $post_type; }
function get_the_ID() { return $GLOBALS['ecs_test_current_post']; }

// URLs, shaped as WordPress builds them.
function get_permalink( $post_id ) { return 42 === (int) $post_id ? 'https://example.test/shop/staff-gifts/' : false; }
function wp_login_url( $redirect = '' ) {
	return 'https://example.test/wp-login.php' . ( $redirect ? '?redirect_to=' . urlencode( $redirect ) : '' );
}

// Users: $GLOBALS['ecs_test_users'] holds the accounts on the site.
function get_user_by( $field, $value ) {
	foreach ( $GLOBALS['ecs_test_users'] as $user ) {
		if ( 'email' === $field && strtolower( $user->user_email ) === strtolower( $value ) ) {
			return $user;
		}
	}
	return false;
}
function get_userdata( $user_id ) {
	foreach ( $GLOBALS['ecs_test_users'] as $user ) {
		if ( (int) $user_id === $user->ID ) {
			return $user;
		}
	}
	return false;
}
function username_exists( $login ) {
	foreach ( $GLOBALS['ecs_test_users'] as $user ) {
		if ( $user->user_login === $login ) {
			return $user->ID;
		}
	}
	return false;
}
function wp_insert_user( $data ) {
	$user = new WP_User( 100 + count( $GLOBALS['ecs_test_users'] ), $data['user_email'], array( $data['role'] => true ) );
	$GLOBALS['ecs_test_users'][] = $user;
	return $user->ID;
}

// Who is logged in, and which accounts were handed a login cookie.
function get_current_user_id() { return $GLOBALS['ecs_test_current_user']; }
function is_user_logged_in() { return 0 !== $GLOBALS['ecs_test_current_user']; }
function wp_set_current_user( $user_id ) { $GLOBALS['ecs_test_current_user'] = (int) $user_id; }
function wp_set_auth_cookie( $user_id ) { $GLOBALS['ecs_test_auth_cookies'][] = (int) $user_id; }
function wp_get_current_user() { return get_userdata( $GLOBALS['ecs_test_current_user'] ) ?: new WP_User( 0, '', array() ); }

// wp_send_json_*() print the reply and end the request.
class Json_Reply extends Exception {
	public $body;
	public function __construct( array $body ) {
		parent::__construct( 'json reply' );
		$this->body = $body;
	}
}
function wp_send_json_success( $data = null ) { throw new Json_Reply( array( 'success' => true, 'data' => $data ) ); }
function wp_send_json_error( $data = null ) { throw new Json_Reply( array( 'success' => false, 'data' => $data ) ); }

// The invite store and the Shop schedule, reduced to what the email check uses.
class ECS_Invite {
	public static function get_by_id( int $id ) { return $GLOBALS['ecs_test_invites'][ $id ] ?? null; }
	public static function update_status( int $id, string $status, array $extra = array() ): bool {
		$GLOBALS['ecs_test_invites'][ $id ]->status = $status;
		foreach ( $extra as $key => $value ) {
			$GLOBALS['ecs_test_invites'][ $id ]->$key = $value;
		}
		return true;
	}
}
class ECS_Shop_Fields {
	public static function is_live( int $shop_id ): bool { return true; }
}

require ECS_PLUGIN_DIR . 'includes/class-ecs-auth.php';

function account_with( array $caps ): WP_User {
	return new WP_User( 7, 'anna@example.com', $caps );
}

/* --------------------------------------------------------
 * Which accounts an invite may log in
 * ------------------------------------------------------ */

check( 'credit shopper may be logged in by invite', ECS_Auth::may_log_in_via_invite( account_with( array( 'credit_shopper' => true ) ) ) );
check( 'administrator may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array( 'administrator' => true ) ) ) );
check( 'customer and subscriber with credit shopper may be logged in by invite', ECS_Auth::may_log_in_via_invite( account_with( array( 'customer' => true, 'subscriber' => true, 'credit_shopper' => true ) ) ) );
check( 'credit shopper who is also an author may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array( 'credit_shopper' => true, 'author' => true ) ) ) );
check( 'shop manager may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array( 'shop_manager' => true ) ) ) );

// A capability granted to the account itself, outside its roles, counts too.
check( 'subscriber granted edit_posts directly may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array( 'subscriber' => true, 'edit_posts' => true ) ) ) );
check( 'customer with a capability taken away may be logged in by invite', ECS_Auth::may_log_in_via_invite( account_with( array( 'customer' => true, 'read' => false ) ) ) );

// No role here can mean a role on another site of the network.
check( 'account without a role may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array() ) ) );

// A network admin is a super admin through a network setting, not a role.
$GLOBALS['ecs_test_multisite']    = true;
$GLOBALS['ecs_test_super_admins'] = array( 7 );
check( 'network admin who is a subscriber here may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array( 'subscriber' => true ) ) ) );
$GLOBALS['ecs_test_super_admins'] = array();
check( 'subscriber of this site only, on a multisite, may be logged in by invite', ECS_Auth::may_log_in_via_invite( account_with( array( 'subscriber' => true ) ) ) );

// Roles and capabilities only describe this site; the login cookie can
// reach the account's other sites on the network.
$GLOBALS['ecs_test_user_sites'][7] = array( 1, 2 );
check( 'subscriber here who also belongs to another site may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array( 'subscriber' => true ) ) ) );
$GLOBALS['ecs_test_user_sites'] = array();
$GLOBALS['ecs_test_multisite']  = false;

// Some plugins grant capabilities while the request runs (the user_has_cap
// filter) instead of storing them on the role or the account.
$GLOBALS['ecs_test_runtime_caps'][7] = array( 'edit_posts' => true );
check( 'customer granted edit_posts at run time may not be logged in by invite', ! ECS_Auth::may_log_in_via_invite( account_with( array( 'customer' => true ) ) ) );
$GLOBALS['ecs_test_runtime_caps'] = array();

/* --------------------------------------------------------
 * Confirming the email address on the auth form
 * ------------------------------------------------------ */

/**
 * Run the email check the auth form posts to and return its JSON reply.
 * wp_send_json_*() end the request in WordPress; here they throw it back.
 */
function verify_email( string $email ): array {
	$_POST = array( 'email' => $email, 'nonce' => 'n' );
	try {
		( new ECS_Auth() )->ajax_verify_email();
	} catch ( Json_Reply $reply ) {
		return $reply->body;
	}
	return array( 'success' => null );
}

/** Fresh site with one Shop, one invite for $email in the session, and $users. */
function invite_for( string $email, array $users, int $logged_in_as = 0 ): void {
	$GLOBALS['ecs_test_users']        = $users;
	$GLOBALS['ecs_test_current_user'] = $logged_in_as;
	$GLOBALS['ecs_test_auth_cookies'] = array();
	$GLOBALS['ecs_test_invites']      = array( 3 => (object) array( 'id' => 3, 'shop_id' => 42, 'email' => $email, 'status' => 'invited', 'user_id' => 0 ) );
	ECS_Auth::set_session( 'pending_invite_id', 3 );
}

$shop_url = 'https://example.test/shop/staff-gifts/';

// A shopper account is logged in, as before.
invite_for( 'anna@example.com', array( new WP_User( 7, 'anna@example.com', array( 'customer' => true ) ) ) );
$reply = verify_email( 'Anna@example.com' );
check( 'shopper: reply sends the visitor to the Shop', true === $reply['success'] && $shop_url === ( $reply['data']['redirect'] ?? '' ), json_encode( $reply ) );
check( 'shopper: login cookie is set for the account', array( 7 ) === $GLOBALS['ecs_test_auth_cookies'], json_encode( $GLOBALS['ecs_test_auth_cookies'] ) );
check( 'shopper: invite is active for the account', 'active' === $GLOBALS['ecs_test_invites'][3]->status && 7 === $GLOBALS['ecs_test_invites'][3]->user_id );
check( 'shopper: account gets the credit shopper role', in_array( 'credit_shopper', $GLOBALS['ecs_test_users'][0]->roles, true ) );

// An address with no account gets a new credit shopper account, as before.
invite_for( 'bram@example.com', array() );
$reply = verify_email( 'bram@example.com' );
check( 'new address: reply sends the visitor to the Shop', true === $reply['success'] && $shop_url === ( $reply['data']['redirect'] ?? '' ), json_encode( $reply ) );
check( 'new address: login cookie is set for the new account', 1 === count( $GLOBALS['ecs_test_auth_cookies'] ) );

// A staff account is not logged in: the visitor is pointed to the normal
// login, which brings them back to the Shop.
$editor = new WP_User( 9, 'chris@example.com', array( 'editor' => true ) );
invite_for( 'chris@example.com', array( $editor ) );
$reply = verify_email( 'chris@example.com' );
check( 'staff: no login cookie is set', array() === $GLOBALS['ecs_test_auth_cookies'], json_encode( $GLOBALS['ecs_test_auth_cookies'] ) );
check( 'staff: reply is not a success', false === $reply['success'], json_encode( $reply ) );
check( 'staff: reply points to the normal login, returning to the Shop', 'https://example.test/wp-login.php?redirect_to=' . urlencode( $shop_url ) === ( $reply['data']['login_url'] ?? '' ), json_encode( $reply ) );
check( 'staff: reply asks the visitor to log in', '' !== ( $reply['data']['message'] ?? '' ) );
check( 'staff: invite is not activated', 'invited' === $GLOBALS['ecs_test_invites'][3]->status );
check( 'staff: invite stays in the session for after login', 3 === ECS_Auth::pending_invite_id() );
check( 'staff: account roles are left alone', array( 'editor' ) === $editor->roles, json_encode( $editor->roles ) );

// Back from the normal login, signed in as that account: the invite is
// joined to it without touching the login cookie.
invite_for( 'chris@example.com', array( $editor ), 9 );
$reply = verify_email( 'chris@example.com' );
check( 'staff signed in: reply sends the visitor to the Shop', true === $reply['success'] && $shop_url === ( $reply['data']['redirect'] ?? '' ), json_encode( $reply ) );
check( 'staff signed in: no new login cookie is set', array() === $GLOBALS['ecs_test_auth_cookies'] );
check( 'staff signed in: invite is active for the account', 'active' === $GLOBALS['ecs_test_invites'][3]->status && 9 === $GLOBALS['ecs_test_invites'][3]->user_id );

// Signed in as somebody else does not count.
invite_for( 'chris@example.com', array( $editor, new WP_User( 7, 'anna@example.com', array( 'customer' => true ) ) ), 7 );
$reply = verify_email( 'chris@example.com' );
check( 'staff address while signed in as another account: not activated', false === $reply['success'] && 'invited' === $GLOBALS['ecs_test_invites'][3]->status, json_encode( $reply ) );
check( 'staff address while signed in as another account: no login cookie', array() === $GLOBALS['ecs_test_auth_cookies'] );

/* --------------------------------------------------------
 * Back on the Shop after the normal login
 * ------------------------------------------------------ */

// Administrators, editors and shop managers see the Shop without the auth
// form, so the invite has to be joined when the Shop page loads.
$admin = new WP_User( 11, 'dana@example.com', array( 'administrator' => true ) );
invite_for( 'dana@example.com', array( $admin ), 11 );
( new ECS_Auth() )->join_pending_invite();
check( 'back from login: invite is active for the account', 'active' === $GLOBALS['ecs_test_invites'][3]->status && 11 === $GLOBALS['ecs_test_invites'][3]->user_id );
check( 'back from login: no new login cookie is set', array() === $GLOBALS['ecs_test_auth_cookies'] );
check( 'back from login: invite leaves the session', 0 === ECS_Auth::pending_invite_id() );

// Logged in as another account: the invite waits for its own address.
invite_for( 'dana@example.com', array( $admin, new WP_User( 7, 'anna@example.com', array( 'customer' => true ) ) ), 7 );
( new ECS_Auth() )->join_pending_invite();
check( 'another account: invite is not joined', 'invited' === $GLOBALS['ecs_test_invites'][3]->status );
check( 'another account: invite stays in the session', 3 === ECS_Auth::pending_invite_id() );

// Only on the Shop the invite is for.
invite_for( 'dana@example.com', array( $admin ), 11 );
$GLOBALS['ecs_test_current_post'] = 43;
( new ECS_Auth() )->join_pending_invite();
check( 'other Shop: invite is not joined', 'invited' === $GLOBALS['ecs_test_invites'][3]->status );
$GLOBALS['ecs_test_current_post'] = 42;

// A used invite is not joined again.
invite_for( 'dana@example.com', array( $admin ), 11 );
$GLOBALS['ecs_test_invites'][3]->status = 'completed';
( new ECS_Auth() )->join_pending_invite();
check( 'completed invite: left as it is', 'completed' === $GLOBALS['ecs_test_invites'][3]->status && 0 === $GLOBALS['ecs_test_invites'][3]->user_id );

finish();
