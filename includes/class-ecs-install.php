<?php
/**
 * Plugin activation + upgrade routine — database schema and role bootstrap.
 *
 * The db_version option drives idempotent migrations. Activation calls
 * maybe_upgrade() directly; subsequent plugin updates run via the
 * plugins_loaded hook so we don't require the user to deactivate/reactivate.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Install {

	/** Current schema version. Bump when changing the table or migrating data. */
	const DB_VERSION = 3;

	/** Option key holding the installed schema version. */
	const DB_VERSION_OPTION = 'ecs_db_version';

	/**
	 * Run on plugin activation.
	 */
	public static function activate(): void {
		self::maybe_upgrade();
		self::create_roles();
		set_transient( 'ecs_flush_rewrite_rules', 'yes', 60 );
	}

	/**
	 * Idempotent upgrade. Compares stored db_version to constant, runs each
	 * step exactly once across plugin lifetime, persists the new version.
	 *
	 * Hooked into plugins_loaded by the boot file so existing installs upgrade
	 * without a deactivate/reactivate cycle.
	 */
	public static function maybe_upgrade(): void {
		$installed = (int) get_option( self::DB_VERSION_OPTION, 0 );

		if ( $installed >= self::DB_VERSION ) {
			return;
		}

		// Step 1: create or update the invites table (schema unchanged on
		// re-runs thanks to dbDelta — safe to call every upgrade).
		//
		// v3 is a pure column add (magic_link_used_at); dbDelta ALTERs it in
		// with no data step. Existing rows get NULL, which reads as "this magic
		// link has never been redeemed" — the correct default.
		self::create_table();

		// Step 2: legacy cleanup — drop the user_meta singleton keys
		// (ecs_shop_id, ecs_invite_id, ecs_token_balance). Earlier versions
		// of the plugin treated these as "the user's one shop", which broke
		// for users invited to more than one shop. They are no longer read
		// anywhere; deleting them is purely hygiene so future maintainers
		// don't trust stale data.
		if ( $installed < 2 ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM {$wpdb->usermeta} WHERE meta_key IN (%s, %s, %s)",
				'ecs_shop_id',
				'ecs_invite_id',
				'ecs_token_balance'
			) );
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Return the invites table name.
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'ecs_invites';
	}

	/* --------------------------------------------------------
	 * Database
	 * ------------------------------------------------------ */

	private static function create_table(): void {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		// The user_shop_status composite index drives the per-shop invite
		// lookup ECS_Auth::get_invite_for_shop() runs on every shop-context
		// page. Without it, killing the user-meta singleton would force a
		// scan of all of a user's invites on every request.
		//
		// The magic_link_* columns are vestigial since 1.19.0, when the second
		// verification mail was dropped and the invite link became the only
		// credential. They stay in the schema so dbDelta has nothing to drop on
		// existing installs — nothing reads them any more. Note that dbDelta
		// parses this statement line by line, so it must carry no SQL comments.
		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			shop_id bigint(20) unsigned NOT NULL,
			email varchar(255) NOT NULL,
			token varchar(64) NOT NULL,
			token_balance int unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'invited',
			user_id bigint(20) unsigned DEFAULT NULL,
			magic_link_token varchar(64) DEFAULT NULL,
			magic_link_expires datetime DEFAULT NULL,
			magic_link_used_at datetime DEFAULT NULL,
			invited_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			activated_at datetime DEFAULT NULL,
			completed_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			UNIQUE KEY shop_email (shop_id, email),
			KEY shop_id (shop_id),
			KEY email (email),
			KEY status (status),
			KEY magic_link_token (magic_link_token),
			KEY user_shop_status (user_id, shop_id, status)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/* --------------------------------------------------------
	 * Roles
	 * ------------------------------------------------------ */

	private static function create_roles(): void {
		if ( ! get_role( 'credit_shopper' ) ) {
			add_role(
				'credit_shopper',
				__( 'Credit Shopper', 'employer-credit-shop' ),
				array( 'read' => true )
			);
		}
	}
}

// Run migrations once per pageload on existing installs (no-op when already
// up to date). Activation handler also calls maybe_upgrade() directly so
// fresh installs land at the current schema without waiting for a request.
add_action( 'plugins_loaded', array( 'ECS_Install', 'maybe_upgrade' ), 1 );
