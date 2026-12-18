<?php
/**
 * Security & edge cases — access control, cart isolation, UI hiding.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Security {

	public function __construct() {
		// Replace the public WC shop archive with a friendly "nothing here" page.
		add_filter( 'template_include', array( $this, 'replace_shop_archive_template' ), 99 );

		// Access control redirects.
		add_action( 'template_redirect', array( $this, 'restrict_woocommerce_pages' ), 5 );
		add_action( 'template_redirect', array( $this, 'restrict_other_shops' ), 5 );
		add_action( 'template_redirect', array( $this, 'restrict_foreign_products' ), 5 );
		add_action( 'template_redirect', array( $this, 'block_completed_invite' ), 5 );
		add_action( 'template_redirect', array( $this, 'block_closed_shop' ), 4 );

		// Cart isolation — only assigned shop products.
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart_items' ) );

		// Single-shop cart breadcrumb: pin the cart's bound shop on first
		// add, clear it when the cart empties. Drives ECS_Shop_Context on
		// cart/checkout pages.
		add_action( 'woocommerce_add_to_cart', array( $this, 'maybe_pin_cart_shop' ), 10, 4 );
		add_action( 'woocommerce_cart_emptied', array( __CLASS__, 'release_cart_shop' ) );

		// Prevent second orders.
		add_action( 'woocommerce_checkout_process', array( $this, 'block_completed_checkout' ) );

		// Hide WooCommerce UI for credit shoppers.
		add_filter( 'woocommerce_coupons_enabled', array( $this, 'disable_coupons' ) );

		// Redirect "Continue Shopping" / "Return to shop" to assigned shop.
		add_filter( 'woocommerce_continue_shopping_redirect', array( $this, 'redirect_continue_shopping' ) );
		add_filter( 'woocommerce_return_to_shop_redirect', array( $this, 'redirect_continue_shopping' ) );

		// Back-to-shop link on product pages.
		add_action( 'woocommerce_before_single_product', array( $this, 'render_back_to_shop_link' ) );

		// Token display on product pages for credit shoppers.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_product_page_styles' ) );

		// Session cleanup after order.
		add_action( 'woocommerce_thankyou', array( $this, 'cleanup_after_order' ) );

		// Suppress WooCommerce's default customer order emails for credit-shop
		// orders — ECS_Invite::send_order_confirmation_email() already sends a
		// branded confirmation, so the WC defaults would be a duplicate.
		add_filter( 'woocommerce_email_enabled_customer_processing_order', array( $this, 'suppress_default_order_email' ), 10, 2 );
		add_filter( 'woocommerce_email_enabled_customer_completed_order', array( $this, 'suppress_default_order_email' ), 10, 2 );
		// Cancellations on credit-shop orders only happen via admin Reset —
		// the admin triggered it, so the "Cancelled order" notification is noise.
		add_filter( 'woocommerce_email_enabled_cancelled_order', array( $this, 'suppress_default_order_email' ), 10, 2 );

		// Credit-shop orders are decoupled from payment processing — the
		// shopper's side of the transaction is done at submit, so the order
		// lands in 'completed' directly instead of sitting in 'processing'.
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'force_completed_status' ), 10, 3 );

		// Order confirmation: show credits instead of euros.
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'order_totals_in_credits' ), 10, 3 );
		add_filter( 'woocommerce_order_formatted_line_subtotal', array( $this, 'order_line_subtotal_in_credits' ), 10, 3 );

		// Hide admin bar for credit shoppers.
		add_filter( 'show_admin_bar', array( $this, 'hide_admin_bar' ) );

		// Quantity-based credit price update on product pages.
		add_action( 'wp_footer', array( $this, 'render_qty_price_updater' ) );

		// Admin: shop name on order detail screen.
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'show_shop_in_order_detail' ) );

		// Admin: "Shop" column in orders list (legacy + HPOS).
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_shop_order_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_shop_order_column' ), 10, 2 );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_shop_order_column' ), 20 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_shop_order_column_hpos' ), 10, 2 );
	}

	/* --------------------------------------------------------
	 * Helper
	 * ------------------------------------------------------ */

	private static function is_credit_shopper(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		return ECS_Auth::user_has_any_active_invite();
	}

	/**
	 * URL of the shop the current request belongs to. Falls back to home_url()
	 * when there's no resolvable context (e.g., generic WC pages where the
	 * shopper isn't yet pinned to a shop).
	 */
	private static function get_shop_url(): string {
		$shop_id = ECS_Shop_Context::current();
		return $shop_id ? get_permalink( $shop_id ) : home_url();
	}

	/* --------------------------------------------------------
	 * Public shop archive — render a stub "nothing here" page
	 * ------------------------------------------------------ */

	/**
	 * The public WC shop archive isn't meant for anyone — credit shoppers reach
	 * their curated list through their Shop CPT. Swap the default archive template
	 * for a small "nothing to see here" page with a link back to home.
	 */
	public function replace_shop_archive_template( string $template ): string {
		if ( is_admin() ) {
			return $template;
		}
		if ( ! function_exists( 'is_shop' ) ) {
			return $template;
		}

		$is_public_product_archive = is_shop()
			|| ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() );

		if ( ! $is_public_product_archive ) {
			return $template;
		}
		return ECS_PLUGIN_DIR . 'templates/shop-blocked.php';
	}

	/* --------------------------------------------------------
	 * Access control
	 * ------------------------------------------------------ */

	/**
	 * Block credit shoppers from WooCommerce shop archive, categories, tags.
	 * Allow: product singles, cart (redirects to checkout), checkout, order-received.
	 */
	public function restrict_woocommerce_pages(): void {
		if ( ! self::is_credit_shopper() ) {
			return;
		}

		// Block shop archive.
		if ( is_shop() ) {
			wp_safe_redirect( self::get_shop_url() );
			exit;
		}

		// Block category / tag / taxonomy archives.
		if ( is_product_taxonomy() ) {
			wp_safe_redirect( self::get_shop_url() );
			exit;
		}

		// Block My Account pages.
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			wp_safe_redirect( self::get_shop_url() );
			exit;
		}
	}

	/**
	 * Block credit shoppers from accessing shops they don't have an invite for.
	 *
	 * A user with invites for both Shop A and Shop B can visit either; only
	 * a shop they have NO active or completed invite for redirects them away.
	 * Pre-login visitors (no logged-in WP user) hit the auth-form on the shop
	 * page itself, so no redirect here.
	 */
	public function restrict_other_shops(): void {
		if ( ! is_singular( 'shop' ) || ! is_user_logged_in() ) {
			return;
		}

		// Administrators and shop managers can view any Shop.
		if ( ECS_Capabilities::can_preview_shops() ) {
			return;
		}

		$queried_shop_id = (int) get_queried_object_id();
		if ( ! $queried_shop_id ) {
			return;
		}

		// Mid-handshake on a second employer's invite: a shopper already logged
		// in for Shop A who opens Shop B's invite link has that invite in the
		// session but not yet bound to their user, so the lookup below would
		// bounce them back to Shop A and strand the new invite. Let the auth
		// form finish.
		$pending = ECS_Auth::pending_invite_id();
		if ( $pending ) {
			$pending_invite = ECS_Invite::get_by_id( $pending );
			if ( $pending_invite && (int) $pending_invite->shop_id === $queried_shop_id ) {
				return;
			}
		}

		// If the user has an invite (active or completed) for this shop, let them in.
		if ( ECS_Auth::get_invite_for_shop( $queried_shop_id ) ) {
			return;
		}

		// No invite for this shop: redirect them to one they do have access to.
		$fallback = self::first_active_shop_url();
		if ( $fallback ) {
			wp_safe_redirect( $fallback );
			exit;
		}
	}

	/**
	 * When the cart is pinned to a shop, keep the shopper on THAT shop's
	 * products. A user with a Shop A cart clicking a Shop B product link
	 * would otherwise see Shop A's branding wrapping a Shop B product and
	 * then hit a confusing "items from another shop" notice on add-to-cart.
	 * Redirect them back to the pinned shop's landing page instead.
	 */
	public function restrict_foreign_products(): void {
		if ( ! is_product() || ! is_user_logged_in() ) {
			return;
		}
		if ( ECS_Capabilities::can_preview_shops() ) {
			return;
		}
		$cart_shop = self::pinned_cart_shop();
		if ( ! $cart_shop ) {
			return;
		}
		$product_id = (int) get_queried_object_id();
		if ( ! $product_id ) {
			return;
		}
		if ( in_array( $product_id, self::allowed_product_ids_for_shop( $cart_shop ), true ) ) {
			return;
		}
		$url = get_permalink( $cart_shop );
		if ( $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Permalink of the user's first active shop, or '' if none.
	 */
	private static function first_active_shop_url(): string {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '';
		}
		global $wpdb;
		$shop_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT shop_id FROM %i WHERE user_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1",
			ECS_Invite::table(),
			$user_id
		) );
		return $shop_id ? (string) get_permalink( $shop_id ) : '';
	}

	/**
	 * If invite is completed, show a message instead of the shop.
	 */
	public function block_completed_invite(): void {
		if ( ! is_singular( 'shop' ) || ! self::is_credit_shopper() ) {
			return;
		}

		$invite = ECS_Auth::get_current_invite();
		if ( $invite && 'completed' === $invite->status ) {
			// Let the template handle this via the auth filter — it already returns true
			// for completed invites, which shows the auth form. We add a specific message.
			ECS_Auth::set_auth_error(
				__( 'Your order has already been placed. Thank you for shopping!', 'employer-credit-shop' )
			);
		}
	}

	/**
	 * Block new invite logins when shop is outside its live window.
	 * Active sessions can still complete orders.
	 */
	public function block_closed_shop(): void {
		if ( ! is_singular( 'shop' ) ) {
			return;
		}

		if ( ECS_Shop_Fields::is_live( get_the_ID() ) ) {
			return;
		}

		// If user is already active, let them continue.
		if ( self::is_credit_shopper() ) {
			$invite = ECS_Auth::get_current_invite();
			if ( $invite && 'active' === $invite->status ) {
				return;
			}
		}

		// Block with message.
		ECS_Auth::set_auth_error(
			__( 'This shop is currently closed.', 'employer-credit-shop' )
		);
	}

	/* --------------------------------------------------------
	 * Cart isolation
	 * ------------------------------------------------------ */

	/**
	 * IDs a credit shopper is allowed to put in a specific shop's cart:
	 * that shop's product list + that shop's charity products.
	 */
	private static function allowed_product_ids_for_shop( int $shop_id ): array {
		if ( ! $shop_id ) {
			return array();
		}
		$products = get_field( 'ecs_shop_products', $shop_id );
		$products = is_array( $products ) ? array_map( 'intval', $products ) : array();
		$charity  = ECS_Checkout_Validation::charity_product_ids_for_shop( $shop_id );
		return array_values( array_unique( array_merge( $products, $charity ) ) );
	}

	/**
	 * Decide which shop a new add-to-cart belongs to.
	 *
	 * Order: pinned cart shop → request-context shop → first shop whose
	 * product list contains this product among the user's active invites.
	 * The request context only counts for a shop the user holds an active
	 * invite for: viewing another shop's page must not pick (or pin) it.
	 */
	private static function intended_shop_for_add( int $product_id ): int {
		$ctx    = (int) ECS_Shop_Context::current();
		$invite = $ctx ? ECS_Auth::get_invite_for_shop( $ctx ) : null;
		if ( $invite && 'active' === $invite->status ) {
			return $ctx;
		}

		return self::shop_for_product( $product_id );
	}

	/**
	 * Which of the current user's active-invite shops sells this product?
	 *
	 * A pure membership scan — it does NOT consult ECS_Shop_Context (that
	 * would recurse, since the context resolver calls this on product pages).
	 * Returns the shop id, or 0 when the user holds no active invite whose
	 * product list (shop products + charity) contains the product.
	 *
	 * Results are memoised per request keyed by user+product because neither
	 * the user's invites nor a shop's product list change mid-request, and
	 * this runs on every context resolution (header, drawer, colour vars…).
	 */
	public static function shop_for_product( int $product_id, ?int $user_id = null ): int {
		$user_id = $user_id ?: get_current_user_id();
		if ( ! $user_id || ! $product_id ) {
			return 0;
		}

		static $cache = array();
		$key = $user_id . ':' . $product_id;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		global $wpdb;
		// Most-recently-activated invite first — same ordering convention as
		// ECS_Auth::get_invite_for_shop — so a product that (accidentally)
		// appears in more than one shop's list is deterministically assigned
		// to the newer shop rather than whatever the storage engine returns.
		$shop_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT shop_id FROM %i WHERE user_id = %d AND status = 'active' ORDER BY id DESC",
			ECS_Invite::table(),
			$user_id
		) );

		$resolved = 0;
		foreach ( $shop_ids as $sid ) {
			if ( in_array( (int) $product_id, self::allowed_product_ids_for_shop( (int) $sid ), true ) ) {
				$resolved = (int) $sid;
				break;
			}
		}

		$cache[ $key ] = $resolved;
		return $resolved;
	}

	/**
	 * The shop the current cart is pinned to, read directly from the WC
	 * session breadcrumb (bypasses ECS_Shop_Context::current(), which would
	 * short-circuit to get_queried_object_id() on singular('shop') pages and
	 * return the *page's* shop rather than the *cart's* shop).
	 */
	public static function pinned_cart_shop(): int {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return 0;
		}
		return (int) WC()->session->get( ECS_Shop_Context::CART_SHOP_SESSION_KEY );
	}

	/**
	 * Only allow products from the shop the cart is pinned to (plus its
	 * charity products). Every add is checked, also on an empty cart: there
	 * the shop is the one the add pins (see intended_shop_for_add()), which
	 * may be a pin left over from earlier items or the shop being viewed.
	 */
	public function validate_add_to_cart( bool $passed, int $product_id ): bool {
		if ( ! self::is_credit_shopper() ) {
			return $passed;
		}

		// Cart with items: read the pinned shop from the WC session directly.
		// ECS_Shop_Context::current() would return the queried shop when the
		// shopper is on ANOTHER shop's landing page, letting a mixed cart form.
		$cart_has_items = WC()->cart && ! WC()->cart->is_empty();
		$shop_id        = $cart_has_items ? self::pinned_cart_shop() : self::intended_shop_for_add( $product_id );

		if ( $shop_id && in_array( $product_id, self::allowed_product_ids_for_shop( $shop_id ), true ) ) {
			return $passed;
		}

		wc_add_notice(
			$cart_has_items
				? __( 'You already have items from another shop in your cart. Empty it before adding products from this shop.', 'employer-credit-shop' )
				: __( 'This product is not available in your shop.', 'employer-credit-shop' ),
			'error'
		);
		return false;
	}

	/**
	 * Validate all cart items belong to the cart's bound shop (or its charity products).
	 */
	public function validate_cart_items(): void {
		if ( ! self::is_credit_shopper() ) {
			return;
		}

		// Read the pinned shop directly — see the note on validate_add_to_cart.
		$cart_shop = self::pinned_cart_shop();
		if ( ! $cart_shop ) {
			return;
		}

		$allowed = self::allowed_product_ids_for_shop( $cart_shop );

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( ! in_array( (int) $cart_item['product_id'], $allowed, true ) ) {
				WC()->cart->remove_cart_item( $cart_item_key );
				wc_add_notice(
					__( 'An item was removed from your cart because it is no longer available in your shop.', 'employer-credit-shop' ),
					'notice'
				);
			}
		}
	}

	/**
	 * Pin the cart to a shop when the first item lands. No-op if already pinned.
	 *
	 * Hook signature: woocommerce_add_to_cart ($cart_item_key, $product_id, ...).
	 */
	public function maybe_pin_cart_shop( $cart_item_key, $product_id, $quantity, $variation_id ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		if ( WC()->session->get( ECS_Shop_Context::CART_SHOP_SESSION_KEY ) ) {
			return;
		}
		$shop_id = self::intended_shop_for_add( (int) $product_id );
		if ( $shop_id ) {
			ECS_Shop_Context::set_cart_shop( $shop_id );
		}
	}

	/**
	 * Release the cart's bound shop when the cart empties.
	 */
	public static function release_cart_shop(): void {
		ECS_Shop_Context::clear_cart_shop();
	}

	/* --------------------------------------------------------
	 * Prevent second orders
	 * ------------------------------------------------------ */

	public function block_completed_checkout(): void {
		if ( ! self::is_credit_shopper() ) {
			return;
		}

		$invite = ECS_Auth::get_current_invite();
		if ( $invite && 'completed' === $invite->status ) {
			wc_add_notice(
				__( 'Your order has already been placed. You cannot place another order.', 'employer-credit-shop' ),
				'error'
			);
		}
	}

	/* --------------------------------------------------------
	 * Hide WooCommerce UI
	 * ------------------------------------------------------ */

	/**
	 * Disable coupons for credit shoppers.
	 */
	public function disable_coupons( bool $enabled ): bool {
		if ( self::is_credit_shopper() ) {
			return false;
		}
		return $enabled;
	}

	/**
	 * Redirect "Continue Shopping" / "Return to shop" to assigned shop.
	 */
	public function redirect_continue_shopping( string $url ): string {
		if ( self::is_credit_shopper() ) {
			return self::get_shop_url();
		}
		return $url;
	}

	/**
	 * Hide admin bar for credit shoppers.
	 */
	public function hide_admin_bar( bool $show ): bool {
		if ( is_user_logged_in() && self::is_credit_shopper() ) {
			return false;
		}
		return $show;
	}

	/* --------------------------------------------------------
	 * Back-to-shop link on product pages
	 * ------------------------------------------------------ */

	public function render_back_to_shop_link(): void {
		if ( ! self::is_credit_shopper() ) {
			return;
		}

		$shop_id = ECS_Shop_Context::current();
		if ( ! $shop_id ) {
			return;
		}
		$shop_url  = get_permalink( $shop_id );
		$shop_name = get_field( 'ecs_employer_name', $shop_id ) ?: get_the_title( $shop_id );

		printf(
			'<a href="%s" class="ecs-back-to-shop">&larr; %s</a>',
			esc_url( $shop_url ),
			sprintf(
				/* translators: %s: shop name */
				esc_html__( 'Back to %s Shop', 'employer-credit-shop' ),
				esc_html( $shop_name )
			)
		);
	}

	/**
	 * Enqueue styles on product pages for credit shoppers.
	 */
	public function enqueue_product_page_styles(): void {
		if ( ! is_product() || ! self::is_credit_shopper() ) {
			return;
		}

		wp_enqueue_style(
			'ecs-shop-frontend',
			ECS_PLUGIN_URL . 'assets/css/shop-frontend.css',
			array(),
			ECS_VERSION
		);
	}

	/* --------------------------------------------------------
	 * Session cleanup after order
	 * ------------------------------------------------------ */

	/**
	 * Disable the customer "processing/completed order" emails for ECS orders.
	 * The admin "New Order" email is untouched so the shop admin still gets
	 * a fulfillment notification.
	 */
	public function suppress_default_order_email( bool $enabled, $order ): bool {
		if ( $order instanceof \WC_Order && $order->get_meta( 'ecs_shop_id' ) ) {
			return false;
		}
		return $enabled;
	}

	/**
	 * Land credit-shop orders in 'completed' instead of 'processing'. There's
	 * no payment to clear; the transaction is logistically done at submit.
	 */
	public function force_completed_status( string $status, int $order_id, $order ): string {
		if ( $order instanceof \WC_Order && $order->get_meta( 'ecs_shop_id' ) ) {
			return 'completed';
		}
		return $status;
	}

	public function cleanup_after_order( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$ecs_shop_id = $order->get_meta( 'ecs_shop_id' );
		if ( ! $ecs_shop_id ) {
			return;
		}

		// Clear WooCommerce session and cart.
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		if ( WC()->session ) {
			WC()->session->destroy_session();
		}
		// Belt-and-braces: clear the cart-shop breadcrumb even if the session
		// destroy above didn't take effect for some reason.
		ECS_Shop_Context::clear_cart_shop();
	}

	/* --------------------------------------------------------
	 * Order confirmation: credits instead of euros
	 * ------------------------------------------------------ */

	public function order_totals_in_credits( array $total_rows, \WC_Order $order, string $tax_display ): array {
		$ecs_token_total = $order->get_meta( 'ecs_token_total' );
		if ( ! $ecs_token_total ) {
			return $total_rows;
		}

		$token_total = (int) $ecs_token_total;

		// Replace the order total with credits.
		if ( isset( $total_rows['order_total'] ) ) {
			$total_rows['order_total']['value'] = sprintf(
				_n( '%d credit', '%d credits', $token_total, 'employer-credit-shop' ),
				$token_total
			);
		}

		// Replace subtotal.
		if ( isset( $total_rows['cart_subtotal'] ) ) {
			$total_rows['cart_subtotal']['value'] = sprintf(
				_n( '%d credit', '%d credits', $token_total, 'employer-credit-shop' ),
				$token_total
			);
		}

		// Remove payment method row (not relevant for credit payment).
		unset( $total_rows['payment_method'] );

		return $total_rows;
	}

	/**
	 * Line subtotals in credits, converted per unit like the stamped total.
	 * The wc_price() catch-all can't do this: it only sees the cent-rounded
	 * line total, which turns 5 charity units (€1.67) into 6 credits.
	 */
	public function order_line_subtotal_in_credits( $subtotal, $item, $order ) {
		if ( ! $order instanceof \WC_Order || ! $item instanceof \WC_Order_Item_Product || ! $order->get_meta( 'ecs_token_total' ) ) {
			return $subtotal;
		}

		$tokens = Employer_Credit_Shop::order_item_tokens( $item );

		return '<span class="ecs-token-price">' . esc_html( sprintf(
			_n( '%d credit', '%d credits', $tokens, 'employer-credit-shop' ),
			$tokens
		) ) . '</span>';
	}

	/* --------------------------------------------------------
	 * Admin: shop info on orders
	 * ------------------------------------------------------ */

	public function show_shop_in_order_detail( $order ): void {
		$shop_name = $order->get_meta( 'ecs_shop_name' );
		if ( $shop_name ) {
			echo '<p class="form-field form-field-wide">';
			echo '<label>' . esc_html__( 'Credit Shop:', 'employer-credit-shop' ) . '</label> ';
			echo '<span>' . esc_html( $shop_name ) . '</span>';
			echo '</p>';
		}
	}

	public function add_shop_order_column( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new['ecs_shop_name'] = __( 'Shop', 'employer-credit-shop' );
			}
		}
		if ( ! isset( $new['ecs_shop_name'] ) ) {
			$new['ecs_shop_name'] = __( 'Shop', 'employer-credit-shop' );
		}
		return $new;
	}

	public function render_shop_order_column( string $column, int $post_id ): void {
		if ( 'ecs_shop_name' !== $column ) {
			return;
		}
		$order     = wc_get_order( $post_id );
		$shop_name = $order ? $order->get_meta( 'ecs_shop_name' ) : '';
		echo $shop_name ? esc_html( $shop_name ) : '&ndash;';
	}

	public function render_shop_order_column_hpos( string $column, $order ): void {
		if ( 'ecs_shop_name' !== $column ) {
			return;
		}
		$shop_name = $order instanceof \WC_Order ? $order->get_meta( 'ecs_shop_name' ) : '';
		echo $shop_name ? esc_html( $shop_name ) : '&ndash;';
	}

	/* --------------------------------------------------------
	 * Quantity-based credit price update on product pages
	 * ------------------------------------------------------ */

	public function render_qty_price_updater(): void {
		if ( ! is_product() || ! self::is_credit_shopper() ) {
			return;
		}

		?>
		<script>
		document.addEventListener('DOMContentLoaded', function() {
			var qtyInput       = document.querySelector('form.cart input.qty');
			var plusBtn        = document.querySelector('.ux-quantity__button--plus, .quantity .plus');
			var minusBtn       = document.querySelector('.ux-quantity__button--minus, .quantity .minus');
			var priceContainer = document.querySelector('.price.product-page-price, .summary .price');
			if (!qtyInput || !priceContainer) return;

			var baseText  = priceContainer.textContent.trim();
			var baseMatch = baseText.match(/(\d+)/);
			if (!baseMatch) return;
			var baseCredits = parseInt(baseMatch[1], 10);

			function updatePrice() {
				var qty   = parseInt(qtyInput.value, 10) || 1;
				var total = baseCredits * qty;
				priceContainer.innerHTML = '<span class="ecs-token-price">' + total + ' <?php echo esc_js( _n( 'credit', 'credits', 2, 'employer-credit-shop' ) ); ?></span>';
			}

			qtyInput.addEventListener('input', updatePrice);
			qtyInput.addEventListener('change', updatePrice);

			if (plusBtn) {
				plusBtn.addEventListener('click', function() { setTimeout(updatePrice, 50); });
			}
			if (minusBtn) {
				minusBtn.addEventListener('click', function() { setTimeout(updatePrice, 50); });
			}
		});
		</script>
		<?php
	}
}

new ECS_Security();
