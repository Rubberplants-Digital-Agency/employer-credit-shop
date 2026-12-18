<?php
/**
 * Checkout validation — enforce full balance spend + charity remainder.
 *
 * Employees must spend their ENTIRE token balance. If cart < balance, they must
 * add more products or donate the remainder via the charity product.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Checkout_Validation {

	public function __construct() {
		// Block checkout unless balance is fully allocated.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout' ), 10, 2 );

		// Cart page notices.
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_cart_balance' ) );

		// AJAX: donate remainder to charity.
		add_action( 'wp_ajax_ecs_donate_remainder', array( $this, 'ajax_donate_remainder' ) );
	}

	/* --------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------ */

	/**
	 * Check if the current user is a credit shopper with an active invite.
	 */
	private static function is_credit_shopper(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		return ECS_Auth::user_has_any_active_invite();
	}

	/**
	 * Get the token balance summary for the current cart.
	 *
	 * @return array|null {balance: int, cartTokens: int, remaining: int} or null if not a credit shopper.
	 */
	public static function get_balance_summary(): ?array {
		$invite = ECS_Auth::get_current_invite();
		if ( ! $invite || 'active' !== $invite->status ) {
			return null;
		}

		$balance     = (int) $invite->token_balance;
		$cart_tokens = Employer_Credit_Shop::cart_tokens();
		$remaining   = $balance - $cart_tokens;

		return array(
			'balance'    => $balance,
			'cartTokens' => $cart_tokens,
			'remaining'  => $remaining,
		);
	}

	/**
	 * Get the configured charity product IDs for the current shop context.
	 * Handles legacy single-ID storage and the current multi-select relationship.
	 */
	public static function get_charity_product_ids(): array {
		$shop_id = ECS_Shop_Context::current();
		return $shop_id ? self::charity_product_ids_for_shop( (int) $shop_id ) : array();
	}

	/**
	 * Charity product IDs for an explicit shop. Used by cart-isolation when
	 * resolving a product to a candidate shop before the cart is pinned.
	 */
	public static function charity_product_ids_for_shop( int $shop_id ): array {
		if ( ! $shop_id ) {
			return array();
		}
		$raw = get_field( 'ecs_charity_product', $shop_id );
		if ( is_array( $raw ) ) {
			return array_values( array_filter( array_map( 'intval', $raw ) ) );
		}
		return $raw ? array( (int) $raw ) : array();
	}

	/**
	 * Get all configured charity products for the current shopper's shop.
	 */
	public static function get_charity_products(): array {
		$products = array();
		foreach ( self::get_charity_product_ids() as $id ) {
			$product = wc_get_product( $id );
			if ( $product && $product->exists() ) {
				$products[] = $product;
			}
		}
		return $products;
	}

	/**
	 * First configured charity product (legacy single-charity callers).
	 */
	public static function get_charity_product(): ?\WC_Product {
		$list = self::get_charity_products();
		return $list ? $list[0] : null;
	}

	/* --------------------------------------------------------
	 * Checkout validation
	 * ------------------------------------------------------ */

	/**
	 * Block checkout unless cart tokens === token balance.
	 */
	public function validate_checkout( array $data, \WP_Error $errors ): void {
		if ( ! self::is_credit_shopper() ) {
			return;
		}

		$summary = self::get_balance_summary();
		if ( ! $summary ) {
			return;
		}

		if ( $summary['remaining'] > 0 ) {
			$errors->add( 'ecs_underspend', sprintf(
				/* translators: %d: number of remaining tokens */
				_n(
					'You still have %d credit remaining. Please add more products or donate the remainder to charity.',
					'You still have %d credits remaining. Please add more products or donate the remainder to charity.',
					$summary['remaining'],
					'employer-credit-shop'
				),
				$summary['remaining']
			) );
		} elseif ( $summary['remaining'] < 0 ) {
			$errors->add( 'ecs_overspend', sprintf(
				/* translators: %d: number of tokens over budget */
				_n(
					'Your cart exceeds your credit balance by %d credit. Please remove some items.',
					'Your cart exceeds your credit balance by %d credits. Please remove some items.',
					abs( $summary['remaining'] ),
					'employer-credit-shop'
				),
				abs( $summary['remaining'] )
			) );
		}
	}

	/* --------------------------------------------------------
	 * Cart balance check (notices)
	 * ------------------------------------------------------ */

	public function check_cart_balance(): void {
		if ( ! self::is_credit_shopper() ) {
			return;
		}

		$summary = self::get_balance_summary();
		if ( ! $summary ) {
			return;
		}

		if ( $summary['remaining'] < 0 ) {
			wc_add_notice( sprintf(
				/* translators: %d: number of tokens over budget */
				_n(
					'Your cart exceeds your credit balance by %d credit. Please remove some items.',
					'Your cart exceeds your credit balance by %d credits. Please remove some items.',
					abs( $summary['remaining'] ),
					'employer-credit-shop'
				),
				abs( $summary['remaining'] )
			), 'error' );
		}
	}

	/* --------------------------------------------------------
	 * AJAX: donate remainder to charity
	 * ------------------------------------------------------ */

	public function ajax_donate_remainder(): void {
		check_ajax_referer( 'ecs_frontend', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Not logged in.', 'employer-credit-shop' ) ) );
		}

		$summary = self::get_balance_summary();
		if ( ! $summary || $summary['remaining'] <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'No remainder to donate.', 'employer-credit-shop' ) ) );
		}

		$charity_products = self::get_charity_products();
		if ( empty( $charity_products ) ) {
			wp_send_json_error( array( 'message' => __( 'No charity product is configured for this shop.', 'employer-credit-shop' ) ) );
		}

		$allowed_ids = array();
		foreach ( $charity_products as $cp ) {
			$allowed_ids[] = (int) $cp->get_id();
		}

		// Honor the shopper's selection when valid; otherwise default to the first configured charity.
		$requested = isset( $_POST['charity_id'] ) ? absint( $_POST['charity_id'] ) : 0;
		if ( $requested && in_array( $requested, $allowed_ids, true ) ) {
			$charity_product = wc_get_product( $requested );
		} else {
			$charity_product = $charity_products[0];
		}

		// Calculate how many charity items to add. One unit is always worth
		// ECS_Charity::CREDITS_PER_UNIT credits regardless of the euro price,
		// so any remainder divides exactly and nothing gets stranded.
		$charity_price_tokens = ECS_Charity::CREDITS_PER_UNIT;
		if ( $charity_price_tokens <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Charity product has an invalid price.', 'employer-credit-shop' ) ) );
		}

		$quantity = (int) floor( $summary['remaining'] / $charity_price_tokens );
		if ( $quantity <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Cannot calculate charity quantity.', 'employer-credit-shop' ) ) );
		}

		// Remove any existing charity items from cart — covers switching between configured charities.
		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			if ( in_array( (int) $cart_item['product_id'], $allowed_ids, true ) ) {
				WC()->cart->remove_cart_item( $cart_item_key );
			}
		}

		// Add the selected charity product.
		$added = WC()->cart->add_to_cart( $charity_product->get_id(), $quantity );

		if ( $added ) {
			WC()->cart->calculate_totals();

			wp_send_json_success( array(
				'message' => sprintf(
					/* translators: %d: number of tokens donated */
					__( '%d credits donated to charity.', 'employer-credit-shop' ),
					$quantity * $charity_price_tokens
				),
			) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Could not add charity product to cart.', 'employer-credit-shop' ) ) );
		}
	}
}

new ECS_Checkout_Validation();
