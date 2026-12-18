<?php
/**
 * Invite authentication — invite landing, email verification, WP user create/login.
 *
 * The invite link in the employer's mail is the credential. Landing on it with
 * a valid token puts the invite in the session and strips the token from the
 * URL; typing the address the invite was sent to then creates (or finds) the
 * passwordless WP user and logs the shopper straight in. Only shopper
 * accounts, though: an address that belongs to staff is sent to the normal
 * login instead (see may_log_in_via_invite()).
 *
 * There is deliberately no second "magic link" mail. Both mails went to the
 * same inbox, so the second one only defended the narrow case of an invite URL
 * escaping a mailbox that itself stayed secure — while costing a round-trip
 * that mail clients routinely broke: Gmail on Android pre-rendering the link,
 * Outlook detonating it for Safe Links, and in-app WebViews setting the auth
 * cookie in a cookie jar the shopper's real browser never sees.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Auth {

	/**
	 * Query arg appended when an invite link is exchanged for a session.
	 *
	 * The token is stripped from the URL on landing: it is now the only step
	 * before login, so it must not survive in browser history, a bookmark, a
	 * copy-pasted "shop link", or a Referer header to a third-party asset.
	 * This marker rides along in its place purely so the auth form can tell
	 * two very different failures apart — a visitor who never had an invite,
	 * and one whose invite was fine but whose browser dropped the session
	 * cookie.
	 */
	const QUERY_ARG_INVITE = 'ecs_inv';

	/**
	 * Failed email attempts allowed per invite before a cooldown kicks in.
	 *
	 * With no mail round-trip left, the typed address is the last barrier for
	 * someone holding the link but not the mailbox — and work addresses follow
	 * guessable patterns (firstname.lastname@employer.nl). The counter lives
	 * in a transient keyed on the invite, not the session, so clearing cookies
	 * doesn't reset it.
	 */
	const MAX_EMAIL_ATTEMPTS = 8;

	/** How long the cooldown lasts once MAX_EMAIL_ATTEMPTS is reached. */
	const ATTEMPT_LOCKOUT_SECONDS = 900;

	/** Roles an invite may log into. See may_log_in_via_invite(). */
	const SHOPPER_ROLES = array( 'customer', 'subscriber', 'credit_shopper' );

	/** Capabilities no account opened by an invite may have, however granted. */
	const STAFF_CAPABILITIES = array( 'edit_posts', 'manage_options', 'manage_woocommerce', 'list_users' );

	public function __construct() {
		// Start session early (frontend only).
		add_action( 'init', array( $this, 'start_session' ), 1 );

		// Process invite tokens before the template loads. Priority 4 puts this
		// ahead of ECS_Security's restrictions at 5, so a shopper arriving on a
		// second employer's invite is handed the auth form instead of being
		// bounced to the shop they already hold an invite for.
		add_action( 'template_redirect', array( $this, 'handle_invite_token' ), 4 );

		// Same priority, for the same reason: a staff member back from the
		// normal login has their invite joined before ECS_Security looks.
		add_action( 'template_redirect', array( $this, 'join_pending_invite' ), 4 );

		// AJAX email verification.
		add_action( 'wp_ajax_nopriv_ecs_verify_email', array( $this, 'ajax_verify_email' ) );
		add_action( 'wp_ajax_ecs_verify_email', array( $this, 'ajax_verify_email' ) );

		// Enqueue auth assets on shop pages.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Auth status filter.
		add_filter( 'ecs_shop_requires_auth', array( $this, 'check_auth_status' ), 10, 2 );
	}

	/* --------------------------------------------------------
	 * Session management
	 * ------------------------------------------------------ */

	public function start_session(): void {
		if ( is_admin() || wp_doing_cron() || wp_doing_ajax() ) {
			return;
		}

		if ( session_status() === PHP_SESSION_NONE ) {
			session_start();
		}
	}

	private static function ensure_session(): void {
		if ( session_status() === PHP_SESSION_NONE ) {
			session_start();
		}
	}

	public static function set_session( string $key, $value ): void {
		self::ensure_session();
		$_SESSION[ 'ecs_' . $key ] = $value;
	}

	public static function get_session( string $key ) {
		self::ensure_session();
		return $_SESSION[ 'ecs_' . $key ] ?? null;
	}

	public static function clear_session( string $key ): void {
		self::ensure_session();
		unset( $_SESSION[ 'ecs_' . $key ] );
	}

	public static function set_auth_error( string $message ): void {
		self::set_session( 'auth_error', $message );
	}

	public static function get_auth_error(): ?string {
		$msg = self::get_session( 'auth_error' );
		if ( $msg ) {
			self::clear_session( 'auth_error' );
		}
		return $msg;
	}

	/**
	 * Invite id currently mid-verification, or 0.
	 *
	 * The single source of truth for "which invite is this visitor holding" —
	 * read by the auth form to decide what to render, by ECS_Security to let
	 * the handshake finish, and by the AJAX handler to decide what it is
	 * allowed to activate.
	 */
	public static function pending_invite_id(): int {
		return absint( self::get_session( 'pending_invite_id' ) );
	}

	/* --------------------------------------------------------
	 * Step 1: Handle invite token
	 * ------------------------------------------------------ */

	public function handle_invite_token(): void {
		if ( ! is_singular( 'shop' ) || empty( $_GET['invite_token'] ) ) {
			return;
		}

		$token   = sanitize_text_field( $_GET['invite_token'] );
		$shop_id = get_the_ID();
		$invite  = ECS_Invite::get_by_token( $token );

		// Validate token.
		if ( ! $invite ) {
			self::set_auth_error( __( 'This invite link is not valid.', 'employer-credit-shop' ) );
			wp_safe_redirect( get_permalink( $shop_id ) );
			exit;
		}

		// Check token belongs to this shop.
		if ( (int) $invite->shop_id !== $shop_id ) {
			self::set_auth_error( __( 'This invite link is not valid for this shop.', 'employer-credit-shop' ) );
			wp_safe_redirect( get_permalink( $shop_id ) );
			exit;
		}

		// Check not already completed.
		if ( 'completed' === $invite->status ) {
			self::set_auth_error( __( 'This invite has already been used and the order is completed.', 'employer-credit-shop' ) );
			wp_safe_redirect( get_permalink( $shop_id ) );
			exit;
		}

		// Check shop is live per its go-live / go-offline schedule.
		if ( ! ECS_Shop_Fields::is_live( $shop_id ) ) {
			self::set_auth_error( __( 'This shop is currently not available.', 'employer-credit-shop' ) );
			wp_safe_redirect( get_permalink( $shop_id ) );
			exit;
		}

		// If already active and logged in, redirect to clean URL.
		if ( 'active' === $invite->status && is_user_logged_in() ) {
			$current_user_id = get_current_user_id();
			if ( (int) $invite->user_id === $current_user_id ) {
				wp_safe_redirect( get_permalink( $shop_id ) );
				exit;
			}
		}

		// Hand the invite to the session, then bounce to a URL with no token in
		// it. See QUERY_ARG_INVITE for why the marker is left behind.
		self::set_session( 'pending_invite_id', $invite->id );

		wp_safe_redirect( add_query_arg( self::QUERY_ARG_INVITE, 1, get_permalink( $shop_id ) ) );
		exit;
	}

	/* --------------------------------------------------------
	 * Step 2: AJAX email verification — matches, then logs in
	 * ------------------------------------------------------ */

	public function ajax_verify_email(): void {
		check_ajax_referer( 'ecs_auth_nonce', 'nonce' );

		// The invite comes from the session, never the request. The form is
		// only rendered once handle_invite_token() has validated a token and
		// put the invite there, so a caller cannot nominate an arbitrary
		// invite id and probe it (ids are sequential, and this endpoint is
		// reachable logged-out).
		$invite_id = self::pending_invite_id();
		$email     = sanitize_email( $_POST['email'] ?? '' );

		if ( ! $invite_id ) {
			wp_send_json_error( array(
				'message' => __( 'Your session has expired. Please open the link in your invite email again.', 'employer-credit-shop' ),
			) );
		}

		if ( ! $email ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'employer-credit-shop' ) ) );
		}

		$invite = ECS_Invite::get_by_id( $invite_id );

		if ( ! $invite ) {
			wp_send_json_error( array( 'message' => __( 'Invite not found.', 'employer-credit-shop' ) ) );
		}

		$attempts_key = 'ecs_email_attempts_' . $invite_id;
		$attempts     = (int) get_transient( $attempts_key );

		if ( $attempts >= self::MAX_EMAIL_ATTEMPTS ) {
			wp_send_json_error( array(
				'message' => __( 'Too many attempts. Please try again later.', 'employer-credit-shop' ),
			) );
		}

		// Case-insensitive email match.
		if ( strtolower( $email ) !== strtolower( $invite->email ) ) {
			set_transient( $attempts_key, $attempts + 1, self::ATTEMPT_LOCKOUT_SECONDS );
			wp_send_json_error( array( 'message' => __( 'This email address does not match the invitation.', 'employer-credit-shop' ) ) );
		}

		// Re-check the gates handle_invite_token() applied on landing. An
		// invite can sit on an open tab past the employer's closing date, or
		// be completed in another tab, between the two requests.
		if ( 'completed' === $invite->status ) {
			wp_send_json_error( array(
				'message' => __( 'This invite has already been used and the order is completed.', 'employer-credit-shop' ),
			) );
		}

		if ( ! ECS_Shop_Fields::is_live( (int) $invite->shop_id ) ) {
			wp_send_json_error( array( 'message' => __( 'This shop is currently not available.', 'employer-credit-shop' ) ) );
		}

		$user_id = $this->login_shopper( $invite );

		if ( is_wp_error( $user_id ) ) {
			$data = $user_id->get_error_data();
			wp_send_json_error( array(
				'message'   => $user_id->get_error_message(),
				'login_url' => is_array( $data ) ? ( $data['login_url'] ?? '' ) : '',
			) );
		}

		delete_transient( $attempts_key );

		wp_send_json_success( array(
			'redirect' => get_permalink( (int) $invite->shop_id ),
		) );
	}

	/* --------------------------------------------------------
	 * Login
	 * ------------------------------------------------------ */

	/**
	 * Bind the invite to a WP user, log them in, and clear stale shop state.
	 *
	 * Only shopper accounts are logged in (see may_log_in_via_invite()). Any
	 * other account gets a WP_Error carrying the normal login URL, which
	 * returns the visitor to the Shop. The invite stays in the session, and
	 * join_pending_invite() joins it to the account once they are back.
	 *
	 * @return int|WP_Error User ID on success, WP_Error on failure.
	 */
	private function login_shopper( object $invite ) {
		$existing = get_user_by( 'email', $invite->email );

		if ( $existing && ! self::may_log_in_via_invite( $existing ) ) {
			if ( get_current_user_id() === (int) $existing->ID ) {
				$this->join_invite( $invite, (int) $existing->ID );
				return (int) $existing->ID;
			}

			return new WP_Error(
				'ecs_password_login_required',
				__( 'This email address belongs to an account that cannot be opened with an invite link. Please log in; you will then return to the shop.', 'employer-credit-shop' ),
				array( 'login_url' => wp_login_url( get_permalink( (int) $invite->shop_id ) ) )
			);
		}

		$user_id = $this->get_or_create_user( $invite, $existing ?: null );

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$this->join_invite( $invite, $user_id );

		// Log user in. Safe despite running inside an AJAX request: nothing has
		// been echoed yet, so the auth cookie still makes it into the response
		// headers.
		$user = get_userdata( $user_id );

		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true );
		do_action( 'wp_login', $user->user_login, $user );

		return $user_id;
	}

	/**
	 * Join the pending invite to the account the visitor is logged in as.
	 *
	 * The way back for accounts an invite does not log in: they log in with
	 * their password and return to the Shop, where the invite still waits in
	 * the session. Administrators, editors and shop managers never see the
	 * auth form there, so this runs on loading the Shop, not on the form.
	 * Holding the invite and being logged in as its address is the same proof
	 * the auth form asks for.
	 */
	public function join_pending_invite(): void {
		$invite_id = self::pending_invite_id();

		if ( ! $invite_id || ! is_singular( 'shop' ) || ! is_user_logged_in() ) {
			return;
		}

		$invite = ECS_Invite::get_by_id( $invite_id );
		$user   = wp_get_current_user();

		if (
			! $invite
			|| (int) $invite->shop_id !== (int) get_the_ID()
			|| 'completed' === $invite->status
			|| strtolower( $user->user_email ) !== strtolower( $invite->email )
			|| ! ECS_Shop_Fields::is_live( (int) $invite->shop_id )
		) {
			return;
		}

		$this->join_invite( $invite, (int) $user->ID );
	}

	/**
	 * Make the invite active for this account and clear stale shop state.
	 */
	private function join_invite( object $invite, int $user_id ): void {
		// Update invite: set user_id, status → active. The invite row is now
		// the only "current shop" state — no user_meta singleton, so a shopper
		// with invites for multiple shops can hold an active session for each
		// one independently.
		ECS_Invite::update_status( (int) $invite->id, 'active', array( 'user_id' => $user_id ) );

		// Clear session data.
		self::clear_session( 'pending_invite_id' );

		// Drop shop-scoped values from WC's customer session so a previous
		// shop's pickup location or delivery choice can't bleed into this
		// shop's checkout (general billing/address fields stay — those are
		// person-scoped and pre-fill is desirable). Also clear any cart-shop
		// breadcrumb: switching shops mid-flow resets the cart's bound shop.
		if ( function_exists( 'WC' ) && WC()->session ) {
			$customer = WC()->session->get( 'customer', array() );
			if ( is_array( $customer ) ) {
				unset( $customer['billing_locs_option'], $customer['delivery_choice'] );
				WC()->session->set( 'customer', $customer );
			}
			ECS_Shop_Context::clear_cart_shop();
		}
	}

	/**
	 * May an invite log this account in?
	 *
	 * Only shopper accounts: every role is a shopper role and every capability
	 * comes from those roles. An invite list is employer data, so an address on
	 * it can belong to a staff member; logging that account in would hand its
	 * session to anyone holding the link. Those accounts log in with their
	 * password instead (see login_shopper()).
	 *
	 * Roles and capabilities only describe this site, so on a network the
	 * account must belong to this site alone and not be a super admin: the
	 * login cookie can reach the network's other sites. An account with no
	 * role here is refused for the same reason.
	 */
	public static function may_log_in_via_invite( WP_User $user ): bool {
		$roles   = (array) $user->roles;
		$granted = array();

		if ( ! $roles ) {
			return false;
		}

		if ( is_multisite() ) {
			$other_sites = array_diff( array_keys( get_blogs_of_user( $user->ID ) ), array( get_current_blog_id() ) );
			if ( $other_sites || is_super_admin( $user->ID ) ) {
				return false;
			}
		}

		// Capabilities granted while the request runs (the user_has_cap
		// filter) never show in the stored roles checked below.
		foreach ( self::STAFF_CAPABILITIES as $cap ) {
			if ( $user->has_cap( $cap ) ) {
				return false;
			}
		}

		foreach ( $roles as $role ) {
			if ( ! in_array( $role, self::SHOPPER_ROLES, true ) ) {
				return false;
			}
			$role_object = get_role( $role );
			if ( $role_object ) {
				$granted = array_merge( $granted, array_filter( $role_object->capabilities ) );
			}
		}

		// allcaps also lists the account's own role names; anything else it
		// holds must come from those roles, not from a grant to this user.
		foreach ( (array) $user->allcaps as $cap => $has ) {
			if ( $has && ! isset( $granted[ $cap ] ) && ! in_array( $cap, $roles, true ) ) {
				return false;
			}
		}

		return true;
	}

	/* --------------------------------------------------------
	 * User creation
	 * ------------------------------------------------------ */

	/**
	 * Use the existing WP user with the invite's email, or create a new one.
	 *
	 * @param WP_User|null $user Account already found for the invite's email.
	 * @return int|WP_Error User ID on success, WP_Error on failure.
	 */
	private function get_or_create_user( object $invite, ?WP_User $user ) {
		$email = $invite->email;

		if ( $user ) {
			// Existing user: add the credit_shopper role.
			$user->add_role( 'credit_shopper' );
			return $user->ID;
		}

		// Create new user.
		$local_part = strstr( $email, '@', true );
		$username   = sanitize_user( $local_part, true );

		// Ensure username is unique.
		if ( username_exists( $username ) ) {
			$suffix = 2;
			while ( username_exists( $username . $suffix ) ) {
				$suffix++;
			}
			$username .= $suffix;
		}

		$user_id = wp_insert_user( array(
			'user_login'   => $username,
			'user_email'   => $email,
			'user_pass'    => wp_generate_password( 24, true, true ),
			'display_name' => $local_part,
			'role'         => 'credit_shopper',
		) );

		return $user_id;
	}

	/* --------------------------------------------------------
	 * Auth status check
	 * ------------------------------------------------------ */

	/**
	 * Filter callback for 'ecs_shop_requires_auth'.
	 * Returns false (no auth needed) when the user has an active invite for
	 * THIS shop. Other shops the user holds invites for don't grant access.
	 */
	public function check_auth_status( bool $requires_auth, int $shop_id ): bool {
		if ( ! is_user_logged_in() ) {
			return true;
		}

		// Administrators and shop managers can always preview Shops.
		if ( ECS_Capabilities::can_preview_shops() ) {
			return false;
		}

		$invite = self::get_invite_for_shop( $shop_id );
		if ( ! $invite || 'completed' === $invite->status ) {
			return true;
		}

		return false;
	}

	/**
	 * Look up the user's active/completed invite for a specific shop.
	 * Active is preferred over completed; ties broken by most recent id.
	 */
	public static function get_invite_for_shop( int $shop_id, ?int $user_id = null ): ?object {
		$user_id = $user_id ?: get_current_user_id();
		if ( ! $user_id || ! $shop_id ) {
			return null;
		}

		global $wpdb;
		$invite = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE user_id = %d AND shop_id = %d AND status IN ('active','completed') ORDER BY FIELD(status,'active','completed'), id DESC LIMIT 1",
			ECS_Invite::table(),
			$user_id,
			$shop_id
		) );

		return $invite ?: null;
	}

	/**
	 * Get the invite for the shop the current request is about.
	 * Returns null on pages with no resolvable shop context.
	 */
	public static function get_current_invite(): ?object {
		$shop_id = ECS_Shop_Context::current();
		return $shop_id ? self::get_invite_for_shop( $shop_id ) : null;
	}

	/**
	 * True if the user holds at least one active invite anywhere. Used for
	 * site-wide gates (admin-bar hide, euro→credit swap) that don't care
	 * which shop the user is in.
	 */
	public static function user_has_any_active_invite( ?int $user_id = null ): bool {
		$user_id = $user_id ?: get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}

		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM %i WHERE user_id = %d AND status = 'active' LIMIT 1",
			ECS_Invite::table(),
			$user_id
		) );
	}

	/* --------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------ */

	public function enqueue_assets(): void {
		if ( ! is_singular( 'shop' ) ) {
			return;
		}

		wp_enqueue_style(
			'ecs-auth',
			ECS_PLUGIN_URL . 'assets/css/auth.css',
			array(),
			ECS_VERSION
		);

		wp_enqueue_script(
			'ecs-auth',
			ECS_PLUGIN_URL . 'assets/js/auth.js',
			array( 'jquery' ),
			ECS_VERSION,
			true
		);

		wp_localize_script( 'ecs-auth', 'ecsAuth', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'ecs_auth_nonce' ),
			'i18n'    => array(
				'sending'      => __( 'One moment…', 'employer-credit-shop' ),
				'verify'       => __( 'Enter shop', 'employer-credit-shop' ),
				'invalidEmail' => __( 'Please enter a valid email address.', 'employer-credit-shop' ),
				'error'        => __( 'Something went wrong. Please try again.', 'employer-credit-shop' ),
				'logIn'        => __( 'Log in', 'employer-credit-shop' ),
			),
		) );
	}
}

new ECS_Auth();
