<?php
/**
 * Custom WooCommerce payment gateway — pay with token balance.
 *
 * No actual payment processing — deducts from the employee's token balance
 * and marks the invite as completed.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Payment_Gateway extends WC_Payment_Gateway {

	public function __construct() {
		$this->id                 = 'ecs_token_balance';
		$this->method_title       = __( 'Credit Balance', 'employer-credit-shop' );
		$this->method_description = __( 'Pay using employer-provided credit balance.', 'employer-credit-shop' );
		$this->has_fields         = false;
		$this->enabled            = 'yes';

		$this->title       = __( 'Credit Balance', 'employer-credit-shop' );
		$this->description = __( 'Your order will be paid with your available credit balance.', 'employer-credit-shop' );
	}

	/* --------------------------------------------------------
	 * Availability
	 * ------------------------------------------------------ */

	/**
	 * Only available for credit shoppers with an active invite
	 * whose cart total does not exceed their balance.
	 */
	public function is_available(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// Resolve the invite via the cart's bound shop (set on first
		// add-to-cart). On checkout the cart is pinned, so this returns
		// the invite for the shop being checked out — never a different
		// shop the user might also have an invite for.
		$invite = ECS_Auth::get_current_invite();
		if ( ! $invite || 'active' !== $invite->status ) {
			return false;
		}

		// Check cart total does not exceed balance.
		if ( WC()->cart ) {
			$cart_total_tokens = Employer_Credit_Shop::cart_tokens();
			if ( $cart_total_tokens > (int) $invite->token_balance ) {
				return false;
			}
		}

		return true;
	}

	/* --------------------------------------------------------
	 * Process payment
	 * ------------------------------------------------------ */

	public function process_payment( $order_id ): array {
		$order  = wc_get_order( $order_id );
		$invite = ECS_Auth::get_current_invite();

		if ( ! $invite || 'active' !== $invite->status ) {
			wc_add_notice( __( 'Your invite is no longer active.', 'employer-credit-shop' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order_total_tokens = Employer_Credit_Shop::order_tokens( $order );
		$balance            = (int) $invite->token_balance;

		if ( $order_total_tokens > $balance ) {
			wc_add_notice( __( 'Your order exceeds your credit balance.', 'employer-credit-shop' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Claim the invite before paying. Two checkouts submitted together
		// both pass the status check above, but only one claim succeeds.
		if ( ! ECS_Invite::claim( (int) $invite->id ) ) {
			wc_add_notice( __( 'Your invite is no longer active.', 'employer-credit-shop' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// If paying the Order fails, release the claim so the invite is
		// active again — unless the Order was saved as paid before the
		// failure (a payment hook can still fail after that).
		try {
			// Store token/shop data on the order.
			$employer_name = get_field( 'ecs_employer_name', (int) $invite->shop_id ) ?: get_the_title( (int) $invite->shop_id );
			$order->update_meta_data( 'ecs_shop_id', (int) $invite->shop_id );
			$order->update_meta_data( 'ecs_shop_name', $employer_name );
			$order->update_meta_data( 'ecs_invite_id', (int) $invite->id );
			$order->update_meta_data( 'ecs_token_total', $order_total_tokens );
			$order->update_meta_data( 'ecs_token_balance', $balance );

			// Mark order as completed.
			$paid = $order->payment_complete();
		} catch ( \Throwable $e ) {
			$this->release_claim_unless_paid( (int) $invite->id, (int) $order_id );
			throw $e;
		}

		if ( ! $paid ) {
			$this->release_claim_unless_paid( (int) $invite->id, (int) $order_id );
			return array( 'result' => 'failure' );
		}

		$employer_name = get_field( 'ecs_employer_name', (int) $invite->shop_id ) ?: get_the_title( (int) $invite->shop_id );
		$order->add_order_note( sprintf(
			/* translators: 1: number of credits, 2: employer name */
			__( 'Paid with %1$d credits from %2$s shop.', 'employer-credit-shop' ),
			$order_total_tokens,
			$employer_name
		) );

		$order->save();

		// Send the order confirmation email to the shopper.
		ECS_Invite::send_order_confirmation_email( $order );

		// Clear cart.
		WC()->cart->empty_cart();

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Release the invite claim after a failed payment, but only while the
	 * stored Order is unpaid: once an Order is paid, its invite stays used.
	 */
	private function release_claim_unless_paid( int $invite_id, int $order_id ): void {
		$stored_order = wc_get_order( $order_id );
		if ( $stored_order && $stored_order->is_paid() ) {
			return;
		}
		ECS_Invite::release_claim( $invite_id );
	}
}

/* --------------------------------------------------------
 * Register the gateway + hide other gateways for credit shoppers
 * ------------------------------------------------------ */

add_filter( 'woocommerce_payment_gateways', function ( array $gateways ): array {
	$gateways[] = 'ECS_Payment_Gateway';
	return $gateways;
} );

add_filter( 'woocommerce_available_payment_gateways', function ( array $gateways ): array {
	if ( ! is_user_logged_in() ) {
		return $gateways;
	}

	// Strip other gateways only when this cart is bound to a shop the user
	// has an active invite for. Multi-shop users checking out Shop B's cart
	// hit Shop B's invite — never Shop A's.
	$invite = ECS_Auth::get_current_invite();
	if ( ! $invite || 'active' !== $invite->status ) {
		return $gateways;
	}

	return isset( $gateways['ecs_token_balance'] )
		? array( 'ecs_token_balance' => $gateways['ecs_token_balance'] )
		: array();
} );
