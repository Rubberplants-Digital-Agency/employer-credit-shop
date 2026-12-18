<?php
/**
 * Who may manage Shops, their invites and their credit balance.
 * Run: php tests/test-shop-capabilities.php
 */

require __DIR__ . '/bootstrap.php';

/*
 * Options, hooks, roles, posts and the current user, kept in this file
 * rather than in bootstrap.php so they cannot clash with other test files'
 * stand-ins.
 */
$GLOBALS['ecs_test_options'] = array();
$GLOBALS['ecs_test_hooks']   = array();
$GLOBALS['ecs_test_roles']   = array();

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['ecs_test_options'] ) ? $GLOBALS['ecs_test_options'][ $name ] : $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['ecs_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['ecs_test_hooks'][ $hook ][] = array( $callback, $priority );
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return add_action( $hook, $callback, $priority, $accepted_args );
	}
}

/**
 * Fake WP_Role: add_cap() grants a capability, has_cap() reads it back.
 */
class Fake_Role {
	public string $name;
	public array $capabilities;

	public function __construct( string $name, array $capabilities = array() ) {
		$this->name         = $name;
		$this->capabilities = $capabilities;
	}

	public function add_cap( $cap, $grant = true ) { $this->capabilities[ $cap ] = $grant; }
	public function has_cap( $cap ) { return ! empty( $this->capabilities[ $cap ] ); }
}

if ( ! function_exists( 'get_role' ) ) {
	function get_role( $role ) { return $GLOBALS['ecs_test_roles'][ $role ] ?? null; }
}

$GLOBALS['ecs_test_post_types'] = array();

if ( ! function_exists( 'register_post_type' ) ) {
	function register_post_type( $post_type, $args = array() ) {
		$GLOBALS['ecs_test_post_types'][ $post_type ] = $args;
		return (object) $args;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $transient ) { return false; }
}

/*
 * Posts and the current user. current_user_can() resolves primitive
 * capabilities against the user's role, and maps the 'edit_post' meta
 * capability the way map_meta_cap() does for a post type with map_meta_cap:
 * edit_{type}s on your own post, edit_others_{type}s on someone else's, plus
 * edit_published_{type}s once it is published.
 */
$GLOBALS['ecs_test_posts'] = array();
/**
 * Fake WP_User. As in WordPress, the capabilities are a snapshot of the
 * role's, taken when the user is set up; get_role_caps() takes it again.
 */
class Fake_User {
	public int $ID;
	public array $roles;
	public array $allcaps = array();

	public function __construct( int $id, string $role ) {
		$this->ID    = $id;
		$this->roles = array( $role );
		$this->get_role_caps();
	}

	public function exists() { return $this->ID > 0; }

	public function get_role_caps() {
		$role          = get_role( $this->roles[0] );
		$this->allcaps = $role ? $role->capabilities : array();
		return $this->allcaps;
	}
}

$GLOBALS['ecs_test_user'] = new Fake_User( 0, '' );

/** Add a post: id => post_type, author user id and status. */
function given_post( int $id, string $post_type, int $author, string $status = 'publish' ): void {
	$GLOBALS['ecs_test_posts'][ $id ] = array( 'post_type' => $post_type, 'author' => $author, 'status' => $status );
}

/** Log in as a user with this role; their capabilities are read now. */
function given_current_user( int $id, string $role ): void {
	$GLOBALS['ecs_test_user'] = new Fake_User( $id, $role );
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() { return $GLOBALS['ecs_test_user']; }
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( $post = null ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return $GLOBALS['ecs_test_posts'][ $id ]['post_type'] ?? false;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Primitive capabilities come from the user's snapshot. 'edit_post' is
	 * mapped as map_meta_cap() maps it for a post type with map_meta_cap:
	 * - your own post: edit_published_{type}s once published or scheduled,
	 *   otherwise edit_{type}s;
	 * - someone else's: edit_others_{type}s, plus edit_published_{type}s once
	 *   published or scheduled, or edit_private_{type}s when private.
	 */
	function current_user_can( $capability, ...$args ) {
		$user = wp_get_current_user();
		$has  = static function ( string $cap ) use ( $user ): bool {
			return ! empty( $user->allcaps[ $cap ] );
		};

		if ( 'edit_post' !== $capability ) {
			return $has( $capability );
		}

		$post = $GLOBALS['ecs_test_posts'][ (int) ( $args[0] ?? 0 ) ] ?? null;
		if ( ! $post ) {
			return false;
		}
		$type      = $GLOBALS['ecs_test_post_types'][ $post['post_type'] ]['capability_type'] ?? 'post';
		$plural    = is_array( $type ) ? $type[1] : $type . 's';
		$published = in_array( $post['status'], array( 'publish', 'future' ), true );

		if ( $post['author'] === $user->ID ) {
			$required = array( $published ? "edit_published_$plural" : "edit_$plural" );
		} else {
			$required = array( "edit_others_$plural" );
			if ( $published ) {
				$required[] = "edit_published_$plural";
			} elseif ( 'private' === $post['status'] ) {
				$required[] = "edit_private_$plural";
			}
		}

		foreach ( $required as $cap ) {
			if ( ! $has( $cap ) ) {
				return false;
			}
		}
		return true;
	}
}

/**
 * Start from a fresh site with these roles (name => capabilities): no
 * options, no posts and nobody logged in. Registered post types are kept.
 */
function given_roles( array $roles ): void {
	$GLOBALS['ecs_test_roles']   = array();
	$GLOBALS['ecs_test_options'] = array();
	$GLOBALS['ecs_test_posts']   = array();
	$GLOBALS['ecs_test_user']    = new Fake_User( 0, '' );
	foreach ( $roles as $name => $caps ) {
		$GLOBALS['ecs_test_roles'][ $name ] = new Fake_Role( $name, $caps );
	}
}
require ECS_PLUGIN_DIR . 'includes/class-ecs-capabilities.php';

// The primitive capabilities WordPress derives from
// capability_type array( 'shop', 'shops' ) with map_meta_cap.
$shop_caps = array(
	'edit_shops',
	'edit_others_shops',
	'edit_published_shops',
	'edit_private_shops',
	'publish_shops',
	'read_private_shops',
	'delete_shops',
	'delete_others_shops',
	'delete_published_shops',
	'delete_private_shops',
);

function role_has_all( string $role, array $caps ): bool {
	foreach ( $caps as $cap ) {
		if ( ! get_role( $role )->has_cap( $cap ) ) {
			return false;
		}
	}
	return true;
}

function role_has_any( string $role, array $caps ): bool {
	foreach ( $caps as $cap ) {
		if ( get_role( $role )->has_cap( $cap ) ) {
			return true;
		}
	}
	return false;
}

function a_typical_site(): void {
	given_roles( array(
		'administrator'  => array( 'manage_options' => true, 'edit_others_posts' => true ),
		'shop_manager'   => array( 'manage_woocommerce' => true, 'edit_others_posts' => true ),
		'editor'         => array( 'edit_others_posts' => true ),
		'author'         => array( 'edit_posts' => true, 'edit_published_posts' => true, 'publish_posts' => true ),
		'contributor'    => array( 'edit_posts' => true ),
		'credit_shopper' => array( 'read' => true ),
	) );
}

// Activation: administrators and shop managers can manage Shops; nobody else.
a_typical_site();
ECS_Capabilities::activate();
check( 'administrator gets every Shop capability on activation', role_has_all( 'administrator', $shop_caps ) );
check( 'shop manager gets every Shop capability on activation', role_has_all( 'shop_manager', $shop_caps ) );
foreach ( array( 'editor', 'author', 'contributor', 'credit_shopper' ) as $role ) {
	check( "$role gets no Shop capability", ! role_has_any( $role, $shop_caps ) );
}

// Upgrade: a site that ran an earlier version never saw the activation hook,
// so the check that runs on every request grants the capabilities.
a_typical_site();
ECS_Capabilities::maybe_upgrade();
check( 'upgrade gives administrators every Shop capability', role_has_all( 'administrator', $shop_caps ) );
check( 'upgrade gives shop managers every Shop capability', role_has_all( 'shop_manager', $shop_caps ) );
check( 'upgrade gives authors no Shop capability', ! role_has_any( 'author', $shop_caps ) );

// The upgrade runs once: a capability a site owner later takes away from a
// role (with a role editor, say) stays taken away.
get_role( 'shop_manager' )->add_cap( 'delete_others_shops', false );
ECS_Capabilities::maybe_upgrade();
check( 'upgrade does not run again once done', ! get_role( 'shop_manager' )->has_cap( 'delete_others_shops' ) );

// The upgrade check runs on every request.
$hooked = false;
foreach ( $GLOBALS['ecs_test_hooks']['init'] ?? array() as $hook ) {
	$hooked = $hooked || array( 'ECS_Capabilities', 'maybe_upgrade' ) === $hook[0];
}
check( 'upgrade check is hooked on init', $hooked );

// Without WooCommerce there is no shop manager role yet. Administrators get
// the capabilities now and shop managers once WooCommerce creates the role.
given_roles( array( 'administrator' => array( 'manage_options' => true ) ) );
ECS_Capabilities::maybe_upgrade();
check( 'administrator gets Shop capabilities before WooCommerce exists', role_has_all( 'administrator', $shop_caps ) );
$GLOBALS['ecs_test_roles']['shop_manager'] = new Fake_Role( 'shop_manager', array( 'manage_woocommerce' => true ) );
ECS_Capabilities::maybe_upgrade();
check( 'shop manager gets Shop capabilities once WooCommerce creates the role', role_has_all( 'shop_manager', $shop_caps ) );

// The Shop post type asks for the Shop capabilities, not the post ones.
require ECS_PLUGIN_DIR . 'includes/class-ecs-shop-fields.php';
ECS_Shop_Fields::register_post_type();
$shop_type = $GLOBALS['ecs_test_post_types']['shop'] ?? array();
check( 'Shops have their own capability type', array( 'shop', 'shops' ) === ( $shop_type['capability_type'] ?? null ), var_export( $shop_type['capability_type'] ?? null, true ) );
check( 'Shop capabilities are mapped to meta capabilities', true === ( $shop_type['map_meta_cap'] ?? null ) );

// Managing a Shop: its invites, its credit balance, its exports.
a_typical_site();
ECS_Shop_Fields::register_post_type();
ECS_Capabilities::activate();
given_post( 10, 'shop', 1 );     // Made by the administrator.
given_post( 11, 'shop', 3 );     // Made by the author before this change.
given_post( 12, 'post', 3 );     // The author's own blog post.

given_current_user( 1, 'administrator' );
check( 'administrator can manage a Shop', ECS_Capabilities::can_manage_shop( 10 ) );
check( 'administrator can manage a Shop someone else made', ECS_Capabilities::can_manage_shop( 11 ) );
check( 'a post that is not a Shop is not managed as one', ! ECS_Capabilities::can_manage_shop( 12 ) );
check( 'a Shop that does not exist cannot be managed', ! ECS_Capabilities::can_manage_shop( 99 ) );

given_current_user( 2, 'shop_manager' );
check( 'shop manager can manage a Shop', ECS_Capabilities::can_manage_shop( 10 ) );

given_current_user( 3, 'author' );
check( 'author cannot manage a Shop', ! ECS_Capabilities::can_manage_shop( 10 ) );
check( 'author cannot manage a Shop they made before', ! ECS_Capabilities::can_manage_shop( 11 ) );
check( 'author cannot pass their own post off as a Shop', ! ECS_Capabilities::can_manage_shop( 12 ) );

given_current_user( 4, 'contributor' );
check( 'contributor cannot manage a Shop', ! ECS_Capabilities::can_manage_shop( 10 ) );

// Previewing any Shop on the front end without an invite.
given_current_user( 1, 'administrator' );
check( 'administrator can preview Shops', ECS_Capabilities::can_preview_shops() );
given_current_user( 2, 'shop_manager' );
check( 'shop manager can preview Shops', ECS_Capabilities::can_preview_shops() );
foreach ( array( 'editor', 'author', 'contributor', 'credit_shopper' ) as $role ) {
	given_current_user( 5, $role );
	check( "$role cannot preview Shops", ! ECS_Capabilities::can_preview_shops() );
}

// The first request after an update: WordPress sets up the logged-in user
// before init, so the upgrade must not leave them without the capabilities
// for the rest of that request.
a_typical_site();
given_post( 10, 'shop', 1 );
given_current_user( 2, 'shop_manager' );
ECS_Capabilities::maybe_upgrade();
check( 'shop manager can manage Shops on the request that upgrades', ECS_Capabilities::can_manage_shop( 10 ) );
check( 'shop manager can preview Shops on the request that upgrades', ECS_Capabilities::can_preview_shops() );

finish();
