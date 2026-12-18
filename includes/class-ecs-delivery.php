<?php
/**
 * The Delivery method of an order: Home delivery or Pickup.
 *
 * Shops that offer both methods store the employee's choice. Shops that offer
 * only one never showed a choice, so their older orders carry no stored
 * method. This works it out from what the order does carry, so the Order
 * slip, the Order overview, the admin order screen and the thank-you page
 * all agree.
 */

defined( 'ABSPATH' ) || exit;

final class ECS_Delivery {

	const HOME   = 'huis';
	const PICKUP = 'locs';

	/**
	 * An order with a pickup location is a Pickup order, unless the employee
	 * explicitly chose Home delivery. Every other order is Home delivery, to
	 * the shipping address if one was given, otherwise the billing address.
	 *
	 * @param WC_Order $order
	 * @return array{method: string, location: string, address: string, address_line: string}
	 *         address is WooCommerce's formatted (HTML) address with the name;
	 *         address_line is plain text on one line, without the name.
	 */
	public static function for_order( $order ): array {
		$location = (string) $order->get_meta( 'billing_locs_option' );

		if ( '' !== $location && self::HOME !== $order->get_meta( 'delivery_choice' ) ) {
			return array(
				'method'       => self::PICKUP,
				'location'     => $location,
				'address'      => '',
				'address_line' => '',
			);
		}

		$type = $order->has_shipping_address() ? 'shipping' : 'billing';

		return array(
			'method'       => self::HOME,
			'location'     => '',
			'address'      => (string) ( 'shipping' === $type ? $order->get_formatted_shipping_address() : $order->get_formatted_billing_address() ),
			'address_line' => self::address_line( $order->get_address( $type ) ),
		);
	}

	private static function address_line( array $address ): string {
		$parts = array(
			$address['address_1'] ?? '',
			$address['address_2'] ?? '',
			( $address['postcode'] ?? '' ) . ' ' . ( $address['city'] ?? '' ),
		);
		return implode( ', ', array_filter( array_map( 'trim', array_map( 'strval', $parts ) ) ) );
	}
}
