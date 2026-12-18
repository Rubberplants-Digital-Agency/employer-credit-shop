<?php
/**
 * Custom cart drawer — replaces Flatsome mini-cart for credit shoppers.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Cart_Drawer {

	public function __construct() {
		add_action( 'wp_footer', array( $this, 'render' ), 20 );

		add_action( 'wp_ajax_ecs_get_drawer_state', array( $this, 'ajax_get_state' ) );
		add_action( 'wp_ajax_ecs_update_cart_qty', array( $this, 'ajax_update_qty' ) );
		add_action( 'wp_ajax_ecs_remove_cart_item', array( $this, 'ajax_remove_item' ) );
		add_action( 'wp_ajax_ecs_empty_cart', array( $this, 'ajax_empty_cart' ) );
	}

	/* --------------------------------------------------------
	 * Context
	 * ------------------------------------------------------ */

	public static function needs_drawer(): bool {
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return false;
		}
		if ( is_checkout() || is_order_received_page() ) {
			return false;
		}
		return is_singular( 'shop' ) || is_product();
	}

	/* --------------------------------------------------------
	 * Server-side render (wp_footer)
	 * ------------------------------------------------------ */

	public function render(): void {
		if ( ! self::needs_drawer() ) {
			return;
		}
		include ECS_PLUGIN_DIR . 'templates/cart-drawer.php';
	}

	/* --------------------------------------------------------
	 * State payload — used by the initial render and by AJAX refresh.
	 * ------------------------------------------------------ */

	/**
	 * Build the drawer state payload.
	 *
	 * When called from AJAX the page context is admin-ajax.php, so
	 * `ECS_Shop_Context::current()` can only resolve via the cart-shop
	 * breadcrumb (which is empty until the first item lands). To keep the
	 * balance correct on the shop landing page before anything is added,
	 * callers can pass the shop_id explicitly — see `ajax_get_state()`,
	 * which validates the incoming shop_id against the user's active invites.
	 */
	public static function get_state( ?int $shop_id = null ): array {
		if ( null === $shop_id ) {
			$shop_id = ECS_Shop_Context::current();
		}
		$shop_id = (int) $shop_id;
		$invite  = $shop_id ? ECS_Auth::get_invite_for_shop( $shop_id ) : null;
		$balance = $invite ? (int) $invite->token_balance : 0;
		$cart    = WC()->cart ?? null;
		$items   = $cart ? $cart->get_cart() : array();

		$cart_tokens = $cart ? Employer_Credit_Shop::cart_tokens( $cart ) : 0;
		$remaining   = $balance - $cart_tokens;

		$count = 0;
		foreach ( $items as $it ) {
			$count += (int) $it['quantity'];
		}

		// Resolve charity products for the SAME shop the balance was computed
		// for — using ECS_Checkout_Validation::get_charity_products() here
		// would go through the context resolver, which on an AJAX request may
		// return a different shop from the one this payload is describing.
		$charity_ids      = $shop_id ? ECS_Checkout_Validation::charity_product_ids_for_shop( $shop_id ) : array();
		$charity_products = array();
		foreach ( $charity_ids as $cid ) {
			$product = wc_get_product( $cid );
			if ( $product && $product->exists() ) {
				$charity_products[] = $product;
			}
		}

		$has_charity = false;
		if ( $charity_ids ) {
			foreach ( $items as $it ) {
				if ( in_array( (int) $it['product_id'], $charity_ids, true ) ) {
					$has_charity = true;
					break;
				}
			}
		}

		// Deliberately not gated on cart count: a shopper who wants to give the
		// whole allowance away should not have to add a product first just to
		// make the donate button appear. ajax_donate_remainder() already works
		// from an empty cart — remaining is then simply the full balance.
		$show_charity = ! empty( $charity_products ) && $remaining > 0 && ! $has_charity;

		ob_start();
		self::render_body( $items, $remaining, $show_charity, $charity_products );
		$body_html = ob_get_clean();

		// Bar represents remaining (matches the "N remaining" label next to it).
		$remaining_pct = $balance > 0 ? max( 0, min( 100, round( ( max( 0, $remaining ) / $balance ) * 100 ) ) ) : 0;

		return array(
			'count'         => $count,
			'balance'       => $balance,
			'cart_tokens'   => $cart_tokens,
			'remaining'     => $remaining,
			'remaining_pct' => $remaining_pct,
			'body_html'     => $body_html,
		);
	}

	/* --------------------------------------------------------
	 * Body render (items + optional charity banner)
	 * ------------------------------------------------------ */

	private static function render_body( array $items, int $remaining, bool $show_charity, array $charity_products = array() ): void {
		// Falls through rather than returning on an empty cart: the charity
		// block below is offered in that state too, so donating the whole
		// allowance doesn't require adding a product first.
		if ( empty( $items ) ) :
			?>
			<div class="ecs-drawer__empty">
				<?php esc_html_e( 'Your cart is empty. Add products from the shop.', 'employer-credit-shop' ); ?>
			</div>
			<?php
		else :
		?>
		<div class="ecs-drawer__section-label"><?php esc_html_e( 'In your cart', 'employer-credit-shop' ); ?></div>
		<ul class="ecs-drawer__items">
			<?php foreach ( $items as $key => $item ) :
				$product = $item['data'];
				if ( ! $product ) {
					continue;
				}
				$qty         = (int) $item['quantity'];
				$img_id      = $product->get_image_id();
				$img_url     = $img_id ? wp_get_attachment_image_url( $img_id, 'thumbnail' ) : wc_placeholder_img_src( 'thumbnail' );
				$line_tokens = Employer_Credit_Shop::line_tokens( $product, $qty );
				?>
				<li class="ecs-drawer__item" data-key="<?php echo esc_attr( $key ); ?>">
					<div class="ecs-drawer__item-img" style="background-image: url('<?php echo esc_url( $img_url ); ?>');"></div>
					<div class="ecs-drawer__item-info">
						<div class="ecs-drawer__item-top">
							<div class="ecs-drawer__item-name"><?php echo esc_html( $product->get_name() ); ?></div>
							<button class="ecs-drawer__item-remove" data-key="<?php echo esc_attr( $key ); ?>" title="<?php esc_attr_e( 'Remove', 'employer-credit-shop' ); ?>">
								<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
							</button>
						</div>
						<div class="ecs-drawer__item-bottom">
							<div class="ecs-drawer__qty">
								<button class="ecs-drawer__qty-btn" data-key="<?php echo esc_attr( $key ); ?>" data-delta="-1">&minus;</button>
								<div class="ecs-drawer__qty-value"><?php echo esc_html( $qty ); ?></div>
								<button class="ecs-drawer__qty-btn" data-key="<?php echo esc_attr( $key ); ?>" data-delta="1">+</button>
							</div>
							<div class="ecs-drawer__item-price">
								<?php printf( esc_html( _n( '%d credit', '%d credits', $line_tokens, 'employer-credit-shop' ) ), (int) $line_tokens ); ?>
							</div>
						</div>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php endif; ?>

		<?php if ( $show_charity ) : ?>
			<div class="ecs-drawer__charity">
				<div class="ecs-drawer__charity-header">
					<div class="ecs-drawer__charity-icon">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/></svg>
					</div>
					<div>
						<div class="ecs-drawer__charity-title"><?php esc_html_e( 'Donate your remainder', 'employer-credit-shop' ); ?></div>
						<div class="ecs-drawer__charity-subtitle"><?php esc_html_e( 'Every credit gets used', 'employer-credit-shop' ); ?></div>
					</div>
				</div>
				<p class="ecs-drawer__charity-text">
					<?php
					$amount = '<strong>' . esc_html( sprintf(
						/* translators: %d: number of credits */
						_n( '%d credit', '%d credits', $remaining, 'employer-credit-shop' ),
						$remaining
					) ) . '</strong>';

					// Two whole sentences rather than one with a swapped
					// clause: "left after this cart" is simply untrue when
					// there is no cart for it to be left over from.
					$text = empty( $items )
						/* translators: %s: credit amount, already emphasised */
						? __( 'You have %s to spend. Donate it to charity — nothing goes to waste.', 'employer-credit-shop' )
						/* translators: %s: credit amount, already emphasised */
						: __( 'You have %s left after this cart. Donate it to charity — nothing goes to waste.', 'employer-credit-shop' );

					printf(
						wp_kses( $text, array( 'strong' => array() ) ),
						$amount // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
					);
					?>
				</p>
				<?php if ( count( $charity_products ) > 1 ) : ?>
					<fieldset class="ecs-drawer__charity-list">
						<legend class="screen-reader-text"><?php esc_html_e( 'Choose a charity', 'employer-credit-shop' ); ?></legend>
						<?php foreach ( $charity_products as $i => $cp ) : ?>
							<label class="ecs-drawer__charity-option">
								<input type="radio" name="ecs-charity-choice" value="<?php echo esc_attr( $cp->get_id() ); ?>"<?php checked( 0, $i ); ?>>
								<span><?php echo esc_html( $cp->get_name() ); ?></span>
							</label>
						<?php endforeach; ?>
					</fieldset>
				<?php endif; ?>
				<button type="button" class="ecs-drawer__charity-btn" id="ecs-drawer-donate">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/></svg>
					<?php
					printf(
						esc_html(
							_n(
								'Donate %d credit to charity',
								'Donate %d credits to charity',
								$remaining,
								'employer-credit-shop'
							)
						),
						$remaining
					);
					?>
				</button>
			</div>
		<?php endif;
	}

	/* --------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------ */

	public function ajax_get_state(): void {
		check_ajax_referer( 'ecs_frontend', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error();
		}

		wp_send_json_success( self::get_state( self::resolve_response_shop_id() ) );
	}

	public function ajax_update_qty(): void {
		check_ajax_referer( 'ecs_frontend', 'nonce' );
		if ( ! is_user_logged_in() || ! WC()->cart ) {
			wp_send_json_error();
		}

		$key = isset( $_POST['cart_item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_item_key'] ) ) : '';
		$qty = isset( $_POST['quantity'] ) ? max( 0, absint( $_POST['quantity'] ) ) : 0;

		if ( '' === $key ) {
			wp_send_json_error();
		}

		// Snapshot the pinned shop BEFORE any mutation. If this qty change
		// empties the cart, woocommerce_cart_emptied clears the breadcrumb
		// and get_state() would otherwise fall through to a null context and
		// return balance = 0.
		$shop_id = self::resolve_response_shop_id();

		if ( 0 === $qty ) {
			WC()->cart->remove_cart_item( $key );
		} else {
			WC()->cart->set_quantity( $key, $qty, true );
		}

		wp_send_json_success( self::get_state( $shop_id ) );
	}

	public function ajax_remove_item(): void {
		check_ajax_referer( 'ecs_frontend', 'nonce' );
		if ( ! is_user_logged_in() || ! WC()->cart ) {
			wp_send_json_error();
		}

		$key = isset( $_POST['cart_item_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_item_key'] ) ) : '';
		if ( '' === $key ) {
			wp_send_json_error();
		}

		// Snapshot before mutation — same reason as ajax_update_qty.
		$shop_id = self::resolve_response_shop_id();

		WC()->cart->remove_cart_item( $key );
		wp_send_json_success( self::get_state( $shop_id ) );
	}

	/**
	 * Empty the cart and release the pinned-shop breadcrumb. Called from the
	 * cross-shop notice on a shop landing page when the shopper wants to
	 * switch shops without navigating to /cart/ manually.
	 */
	public function ajax_empty_cart(): void {
		check_ajax_referer( 'ecs_frontend', 'nonce' );
		if ( ! is_user_logged_in() || ! WC()->cart ) {
			wp_send_json_error();
		}

		WC()->cart->empty_cart();
		ECS_Shop_Context::clear_cart_shop();

		wp_send_json_success( self::get_state( self::resolve_response_shop_id() ) );
	}

	/**
	 * Which shop should the AJAX response describe? Priority:
	 *   1. The shop_id posted by the JS (from the page the drawer lives on),
	 *      validated against this user's active/completed invites so a rogue
	 *      POST can't request a foreign balance.
	 *   2. The currently pinned cart shop — snapshot BEFORE any mutation so
	 *      remove-last-item / empty-cart events don't wipe the answer.
	 *   3. null — get_state() will then produce a zero payload, which is
	 *      only reached when the user really has no shop context anywhere.
	 */
	private static function resolve_response_shop_id(): ?int {
		$posted = absint( $_POST['shop_id'] ?? 0 );
		if ( $posted && ECS_Auth::get_invite_for_shop( $posted ) ) {
			return $posted;
		}
		$pinned = ECS_Security::pinned_cart_shop();
		return $pinned ?: null;
	}
}

new ECS_Cart_Drawer();
