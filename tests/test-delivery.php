<?php
/**
 * Run: php tests/test-delivery.php
 */

require __DIR__ . '/bootstrap.php';
require ECS_PLUGIN_DIR . 'includes/class-ecs-delivery.php';

$address = array(
	'first_name' => 'Anna',
	'last_name'  => 'de Vries',
	'address_1'  => 'Kerkstraat 1',
	'postcode'   => '4811 AB',
	'city'       => 'Breda',
);

// An order with a pickup location is a Pickup order at that location.
$delivery = ECS_Delivery::for_order( new Fake_Order( array( 'delivery_choice' => 'locs', 'billing_locs_option' => 'Head office' ) ) );
check( 'pickup order is Pickup', ECS_Delivery::PICKUP === $delivery['method'] );
check( 'pickup order carries its location', 'Head office' === $delivery['location'] );

// A home-delivery-only shop never stores a choice: the order is Home delivery
// to the billing address.
$delivery = ECS_Delivery::for_order( new Fake_Order( array(), $address ) );
check( 'order without choice or location is Home delivery', ECS_Delivery::HOME === $delivery['method'] );
check( 'home delivery uses the billing address', 'Anna de Vries<br/>Kerkstraat 1<br/>4811 AB Breda' === $delivery['address'], $delivery['address'] ?? '(none)' );

// A separate shipping address wins over the billing address.
$shipping = array( 'first_name' => 'Anna', 'last_name' => 'de Vries', 'address_1' => 'Dorpsweg 9', 'postcode' => '5000 CD', 'city' => 'Tilburg' );
$delivery = ECS_Delivery::for_order( new Fake_Order( array( 'delivery_choice' => 'huis' ), $address, $shipping ) );
check( 'home delivery prefers the shipping address', 'Anna de Vries<br/>Dorpsweg 9<br/>5000 CD Tilburg' === $delivery['address'], $delivery['address'] );

// The employee's own stored choice of Home delivery wins over a stray location.
$delivery = ECS_Delivery::for_order( new Fake_Order( array( 'delivery_choice' => 'huis', 'billing_locs_option' => 'Head office' ), $address ) );
check( 'stored Home delivery choice wins over a location', ECS_Delivery::HOME === $delivery['method'] );

// The one-line address leaves out the name and joins the parts with commas.
$delivery = ECS_Delivery::for_order( new Fake_Order( array(), $address + array( 'address_2' => '2nd floor' ) ) );
check( 'one-line address from billing', 'Kerkstraat 1, 2nd floor, 4811 AB Breda' === $delivery['address_line'], $delivery['address_line'] ?? '(none)' );

$delivery = ECS_Delivery::for_order( new Fake_Order( array(), $address, $shipping ) );
check( 'one-line address prefers shipping', 'Dorpsweg 9, 5000 CD Tilburg' === $delivery['address_line'], $delivery['address_line'] ?? '(none)' );

$delivery = ECS_Delivery::for_order( new Fake_Order( array( 'billing_locs_option' => 'Head office' ), $address ) );
check( 'pickup order has no one-line address', '' === $delivery['address_line'], $delivery['address_line'] ?? '(none)' );

// WooCommerce counts a shipping address as entered when either address line
// is filled; the slip and the one-line address must agree on which is used.
$shipping_line_2 = array( 'address_2' => 'Postbus 12', 'postcode' => '5000 CD', 'city' => 'Tilburg' );
$delivery = ECS_Delivery::for_order( new Fake_Order( array(), $address, $shipping_line_2 ) );
check( 'shipping with only line 2 is used for the one-line address', 'Postbus 12, 5000 CD Tilburg' === $delivery['address_line'], $delivery['address_line'] );
check( 'shipping with only line 2 is used for the slip address', 'Postbus 12<br/>5000 CD Tilburg' === $delivery['address'], $delivery['address'] );

finish();
