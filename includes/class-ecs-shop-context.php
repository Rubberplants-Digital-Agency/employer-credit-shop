<?php
/**
 * Resolves the "current shop" from request context.
 *
 * Replaces the legacy user-meta singleton (ecs_shop_id / ecs_invite_id) so a
 * shopper invited to multiple shops sees the right shop on every page —
 * driven by what they are actually looking at, not by a cached pointer.
 *
 * Resolution order:
 *   1. Singular shop CPT page  → queried object ID.
 *   2. Order-received / view-order → $order->get_meta( 'ecs_shop_id' ).
 *   3. Cart / checkout / product page during an active session → WC session
 *      breadcrumb ('ecs_cart_shop_id') set on the first add-to-cart.
 *   4. Product page before anything is added to the cart → the shop among
 *      the user's active invites whose product list contains this product.
 *      Without this, a shopper who clicks a product straight off the shop
 *      landing (empty cart, no breadcrumb yet) would have no shop context,
 *      hiding the branded header + cart drawer and breaking add-to-cart UX.
 *   5. Otherwise null (request has no shop context).
 */

defined( 'ABSPATH' ) || exit;

class ECS_Shop_Context {

	/** WC session key holding the cart's bound shop. */
	const CART_SHOP_SESSION_KEY = 'ecs_cart_shop_id';

	/**
	 * Best-effort current-shop resolution. Returns shop post ID or null.
	 */
	public static function current(): ?int {
		// 1. Singular shop CPT — the page itself is the shop.
		if ( is_singular( 'shop' ) ) {
			$id = (int) get_queried_object_id();
			return $id ?: null;
		}

		// 2. Order pages — derive from the order's stamped meta (set at checkout).
		if ( function_exists( 'is_order_received_page' ) || function_exists( 'is_view_order_page' ) ) {
			$order = self::resolve_order();
			if ( $order ) {
				$id = (int) $order->get_meta( 'ecs_shop_id' );
				if ( $id ) {
					return $id;
				}
			}
		}

		// 3. WC session breadcrumb — set when the first item lands in the cart.
		//    A pinned cart wins over the product-membership guess below, so a
		//    shopper with a Shop A cart browsing a Shop A product keeps Shop A.
		if ( function_exists( 'WC' ) && WC()->session ) {
			$id = (int) WC()->session->get( self::CART_SHOP_SESSION_KEY );
			if ( $id ) {
				return $id;
			}
		}

		// 4. Product page, empty cart — resolve via the product's shop
		//    membership among the user's active invites.
		if ( function_exists( 'is_product' ) && is_product() && is_user_logged_in() ) {
			$id = ECS_Security::shop_for_product( (int) get_queried_object_id() );
			if ( $id ) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * Pin the cart to a specific shop. Called on the first add-to-cart, or
	 * after a cart-clear so the next add bootstraps the session again.
	 */
	public static function set_cart_shop( int $shop_id ): void {
		if ( $shop_id > 0 && function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::CART_SHOP_SESSION_KEY, $shop_id );
		}
	}

	/**
	 * Clear the cart's bound shop. Called when the cart empties or after order
	 * completion so the next shopping flow starts from a clean state.
	 */
	public static function clear_cart_shop(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->__unset( self::CART_SHOP_SESSION_KEY );
		}
	}

	/**
	 * Resolve the WC_Order for the current order-received / view-order page.
	 */
	private static function resolve_order(): ?\WC_Order {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		$is_received = function_exists( 'is_order_received_page' ) && is_order_received_page();
		$is_view     = function_exists( 'is_view_order_page' ) && is_view_order_page();
		if ( ! $is_received && ! $is_view ) {
			return null;
		}

		$order_id = (int) get_query_var( 'order-received' );
		if ( ! $order_id ) {
			$order_id = (int) get_query_var( 'view-order' );
		}
		if ( ! $order_id ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}
}
