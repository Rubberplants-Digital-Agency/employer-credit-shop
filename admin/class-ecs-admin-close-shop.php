<?php
/**
 * "Close shop" admin metabox — terminal cleanup of a finished shop.
 *
 * Closing a shop:
 *   - Sets the `ecs_closed_at` meta on the shop post; ECS_Shop_Fields::is_live()
 *     treats this as terminally offline, overriding any go-live/go-offline dates.
 *   - For each linked WP user: if the user holds only the credit_shopper role
 *     AND has no invites in any OTHER still-open shop, wp_delete_user()
 *     removes them. A leftover link to a previously-closed shop does not
 *     count as an active connection (see should_delete_user).
 *   - After the deletion pass, the invite table's user_id column is nulled
 *     for every invite belonging to this shop. That severs the "connection
 *     to the closed shop" so when the shopper's OTHER shop is closed later
 *     the count-of-other-invites query sees clean state and the user is
 *     deleted then instead of clinging to a defunct link.
 *   - Invite rows themselves are kept (historical record) — the email,
 *     token, timestamps, and status remain even after user_id is nulled.
 *   - WooCommerce orders are untouched.
 *
 * Irreversible by design — no "reopen" flow.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Admin_Close_Shop {

	public function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_ecs_close_shop', array( $this, 'ajax_close_shop' ) );
		add_action( 'admin_notices', array( $this, 'render_close_notice' ) );
	}

	/* --------------------------------------------------------
	 * Metabox
	 * ------------------------------------------------------ */

	public function register_meta_box(): void {
		add_meta_box(
			'ecs_shop_close',
			__( 'Close shop', 'employer-credit-shop' ),
			array( $this, 'render_meta_box' ),
			'shop',
			'side',
			'low'
		);
	}

	public function render_meta_box( \WP_Post $post ): void {
		$shop_id   = (int) $post->ID;
		$closed_at = (string) get_post_meta( $shop_id, 'ecs_closed_at', true );
		?>
		<div id="ecs-close-shop-box" data-shop-id="<?php echo esc_attr( $shop_id ); ?>"
		     data-shop-name="<?php echo esc_attr( get_the_title( $post ) ); ?>">

			<?php if ( $closed_at ) :
				$label_date = wp_date( get_option( 'date_format' ), strtotime( $closed_at ) );
				?>
				<p class="ecs-close-shop__closed" style="margin:0 0 6px;font-weight:600;color:#a00;">
					<?php
					/* translators: %s: date the shop was closed */
					printf( esc_html__( 'This shop was closed on %s.', 'employer-credit-shop' ), esc_html( $label_date ) );
					?>
				</p>
				<p class="description" style="margin:0;">
					<?php esc_html_e( 'No new shoppers can enter. Existing orders are preserved.', 'employer-credit-shop' ); ?>
				</p>
			<?php else : ?>
				<p style="margin:0 0 10px;color:#646970;">
					<?php esc_html_e( 'Closing deletes credit-shopper accounts linked to this shop. Orders are kept for administrative purposes. This cannot be undone.', 'employer-credit-shop' ); ?>
				</p>
				<button type="button" class="button button-large" id="ecs-close-shop-btn"
				        style="width:100%;background:#b32d2e;border-color:#a02628;color:#fff;text-shadow:none;box-shadow:none;font-weight:600;">
					<?php esc_html_e( 'Close shop', 'employer-credit-shop' ); ?>
				</button>
				<p id="ecs-close-shop-status" style="display:none;margin:8px 0 0;font-size:13px;"></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/* --------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------ */

	public function enqueue_assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'shop' !== $screen->post_type ) {
			return;
		}

		wp_enqueue_style(
			'ecs-admin-modal',
			ECS_PLUGIN_URL . 'assets/css/admin-modal.css',
			array(),
			ECS_VERSION
		);
		wp_enqueue_script(
			'ecs-admin-modal',
			ECS_PLUGIN_URL . 'assets/js/admin-modal.js',
			array( 'jquery' ),
			ECS_VERSION,
			true
		);

		wp_enqueue_script(
			'ecs-admin-close-shop',
			ECS_PLUGIN_URL . 'assets/js/admin-close-shop.js',
			array( 'jquery', 'ecs-admin-modal' ),
			ECS_VERSION,
			true
		);
		wp_localize_script( 'ecs-admin-close-shop', 'ecsCloseShop', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'ecs_close_shop' ),
			'listUrl' => admin_url( 'edit.php?post_type=shop' ),
			'i18n'    => array(
				'title'        => __( 'Close shop', 'employer-credit-shop' ),
				'body'         => __( 'Closing this shop will <strong>permanently delete all credit-shopper accounts</strong> linked to it and move the shop to trash. Orders are kept for administrative purposes. <strong>This cannot be undone.</strong>', 'employer-credit-shop' ),
				/* translators: %s: shop name the admin must type to confirm */
				'typeLabel'    => __( 'To confirm, type the shop name exactly: %s', 'employer-credit-shop' ),
				'confirmLabel' => __( 'Close shop', 'employer-credit-shop' ),
				'cancelLabel'  => __( 'Cancel', 'employer-credit-shop' ),
				'error'        => __( 'Could not close shop.', 'employer-credit-shop' ),
			),
		) );
	}

	/* --------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------ */

	public function ajax_close_shop(): void {
		check_ajax_referer( 'ecs_close_shop', 'nonce' );

		$shop_id = absint( $_POST['shop_id'] ?? 0 );
		if ( ! $shop_id || 'shop' !== get_post_type( $shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid shop.', 'employer-credit-shop' ) ) );
		}

		if ( ! current_user_can( 'delete_post', $shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'employer-credit-shop' ) ) );
		}

		if ( get_post_meta( $shop_id, 'ecs_closed_at', true ) ) {
			wp_send_json_error( array( 'message' => __( 'This shop is already closed.', 'employer-credit-shop' ) ) );
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';

		$invites   = ECS_Invite::get_by_shop( $shop_id );
		$deleted   = 0;
		$unlinked  = 0;
		$shop_name = get_the_title( $shop_id );

		// Track uniquely per user_id so a user with multiple invite rows for
		// this same shop only counts once toward the deleted/unlinked totals.
		$seen_users = array();
		foreach ( $invites as $invite ) {
			if ( empty( $invite->user_id ) ) {
				continue;
			}
			$user_id = (int) $invite->user_id;
			if ( isset( $seen_users[ $user_id ] ) ) {
				continue;
			}
			$seen_users[ $user_id ] = true;

			if ( self::should_delete_user( $user_id, $shop_id ) ) {
				if ( wp_delete_user( $user_id ) ) {
					$deleted++;
				}
			} else {
				// Multi-shop user: their WP account survives. The invite's
				// user_id column will be nulled below, so their "connection
				// to this shop" is severed regardless.
				$unlinked++;
			}
		}

		// Sever every invite for this shop from its linked WP user. Includes
		// invites whose user was just deleted (defensive — the row would
		// then point at a defunct user id) AND invites whose user we kept
		// (so their next shop closure won't see this defunct connection).
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"UPDATE %i SET user_id = NULL WHERE shop_id = %d AND user_id IS NOT NULL",
			ECS_Invite::table(),
			$shop_id
		) );

		update_post_meta( $shop_id, 'ecs_closed_at', current_time( 'mysql' ) );

		// Trash the post — slug gets suffixed with `__trashed`, freeing the
		// original slug for reuse next year. Then remove `_wp_trash_meta_time`
		// so WP's default 30-day auto-empty cron won't permanently delete the
		// shop and break historical PDF re-exports.
		wp_trash_post( $shop_id );
		delete_post_meta( $shop_id, '_wp_trash_meta_time' );

		// Stash a one-shot notice for the Shops list redirect target.
		set_transient(
			'ecs_close_notice_' . get_current_user_id(),
			array(
				'shop_name' => $shop_name,
				'deleted'   => $deleted,
				'unlinked'  => $unlinked,
			),
			60
		);

		wp_send_json_success( array(
			'deleted'  => $deleted,
			'unlinked' => $unlinked,
		) );
	}

	/* --------------------------------------------------------
	 * Admin notice on the Shops list after a close
	 * ------------------------------------------------------ */

	public function render_close_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'edit-shop' !== $screen->id ) {
			return;
		}

		$key    = 'ecs_close_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! $notice ) {
			return;
		}
		delete_transient( $key );

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html( sprintf(
				/* translators: 1: shop name, 2: number of WP users deleted, 3: number of WP users unlinked */
				__( 'Shop "%1$s" closed and moved to trash. %2$d account(s) deleted, %3$d unlinked.', 'employer-credit-shop' ),
				$notice['shop_name'],
				(int) $notice['deleted'],
				(int) $notice['unlinked']
			) )
		);
	}

	/* --------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------ */

	/**
	 * Safe to hard-delete this WP user during shop closure?
	 *
	 * Only when:
	 *   - the user holds exactly the credit_shopper role (nothing else); AND
	 *   - they have no invites linked to any other STILL-OPEN ECS shop.
	 *
	 * A leftover invite pointing at a shop that was closed previously does
	 * not count — those shops are terminal and their invite rows are only
	 * kept as a historical record. Ignoring them here is what lets a user
	 * with a Shop A (closed last month) + Shop B (closing now) history get
	 * cleanly deleted when Shop B closes instead of clinging to the defunct
	 * Shop A link.
	 */
	private static function should_delete_user( int $user_id, int $closing_shop_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		$roles = (array) $user->roles;
		if ( count( $roles ) !== 1 || ! in_array( 'credit_shopper', $roles, true ) ) {
			return false;
		}

		global $wpdb;
		$other = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*)
			   FROM {$wpdb->prefix}ecs_invites i
			  WHERE i.user_id = %d
			    AND i.shop_id != %d
			    AND NOT EXISTS (
			        SELECT 1 FROM {$wpdb->postmeta} pm
			         WHERE pm.post_id = i.shop_id
			           AND pm.meta_key = 'ecs_closed_at'
			           AND pm.meta_value <> ''
			    )",
			$user_id,
			$closing_shop_id
		) );

		return 0 === $other;
	}
}

new ECS_Admin_Close_Shop();
