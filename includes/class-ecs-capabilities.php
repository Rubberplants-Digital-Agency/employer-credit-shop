<?php
/**
 * Shop permissions.
 *
 * Shops have their own capability type ('shop' / 'shops'), so ordinary post
 * permissions no longer reach them. Only administrators and shop managers hold
 * the Shop capabilities, and every Shop, invite and credit-balance action
 * checks them.
 *
 * The grant has its own version option rather than riding on ECS_Install's
 * db_version: it must run on init and retry until WooCommerce has created
 * the shop_manager role, which a schema migration does not.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Capabilities {

	/** Roles that manage Shops, their invites and their credit balance. */
	const ROLES = array( 'administrator', 'shop_manager' );

	/**
	 * Primitive capabilities WordPress derives from capability_type
	 * array( 'shop', 'shops' ). 'create_posts' maps to edit_shops.
	 */
	const SHOP_CAPS = array(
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

	/** Bump when ROLES or SHOP_CAPS change, so existing sites grant again. */
	const VERSION = 1;

	/** Option key holding the capabilities version this site has granted. */
	const VERSION_OPTION = 'ecs_capabilities_version';

	/**
	 * Whether the current user may manage this Shop: edit it, set its credit
	 * balance, manage its invites and download its exports.
	 *
	 * The post type is checked first. 'edit_post' on any other post maps to
	 * that post type's own capabilities, so an Author could otherwise pass
	 * their own blog post off as a Shop.
	 */
	public static function can_manage_shop( int $shop_id ): bool {
		return $shop_id > 0
			&& 'shop' === get_post_type( $shop_id )
			&& current_user_can( 'edit_post', $shop_id );
	}

	/**
	 * Whether the current user may view any Shop on the front end without an
	 * invite for it.
	 */
	public static function can_preview_shops(): bool {
		return current_user_can( 'edit_others_shops' );
	}

	/**
	 * Run on plugin activation.
	 */
	public static function activate(): void {
		self::grant();
	}

	/**
	 * Grant the Shop capabilities on sites that have not had this version yet.
	 *
	 * Hooked on init, because a plugin update does not run the activation hook
	 * and network activation only runs it for the main site.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		self::grant();
	}

	/**
	 * Give every Shop capability to the roles that manage Shops.
	 *
	 * The version is only recorded once every role existed. Without
	 * WooCommerce there is no shop_manager role yet, so the grant runs again
	 * on later requests until WooCommerce has created it.
	 */
	private static function grant(): void {
		$complete = true;

		foreach ( self::ROLES as $role_name ) {
			$role = get_role( $role_name );
			if ( ! $role ) {
				$complete = false;
				continue;
			}
			foreach ( self::SHOP_CAPS as $cap ) {
				$role->add_cap( $cap );
			}
		}

		if ( $complete ) {
			update_option( self::VERSION_OPTION, self::VERSION );
		}

		// WordPress reads the logged-in user's capabilities before init, so
		// read them again; otherwise the administrator or shop manager whose
		// request ran the upgrade would get one page without Shops.
		$user = wp_get_current_user();
		if ( $user->exists() ) {
			$user->get_role_caps();
		}
	}
}

add_action( 'init', array( 'ECS_Capabilities', 'maybe_upgrade' ) );
