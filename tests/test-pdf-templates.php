<?php
/**
 * Renders the order slip and order overview PDF templates as HTML and checks
 * the Delivery method shows. Run: php tests/test-pdf-templates.php
 */

require __DIR__ . '/bootstrap.php';
require ECS_PLUGIN_DIR . 'includes/class-ecs-delivery.php';

// str_contains() needs PHP 8; the plugin supports PHP 7.4.
function contains( string $haystack, string $needle ): bool {
	return false !== strpos( $haystack, $needle );
}

function render_template( string $template, array $locals ): string {
	extract( $locals );
	ob_start();
	include ECS_PLUGIN_DIR . 'templates/pdf/' . $template;
	return ob_get_clean();
}

$billing = array(
	'first_name' => 'Anna',
	'last_name'  => 'de Vries',
	'email'      => 'anna@example.com',
	'address_1'  => 'Kerkstraat 1',
	'postcode'   => '4811 AB',
	'city'       => 'Breda',
);

$home_only_order = new Fake_Order( array(), $billing );
$pickup_order    = new Fake_Order( array( 'delivery_choice' => 'locs', 'billing_locs_option' => 'Head office' ), $billing );

// Order slip ------------------------------------------------------------

$html = render_template( 'pdf-order-slip.php', array( 'shop_name' => 'Acme', 'orders' => array( $home_only_order ) ) );
check( 'order slip: home-only shop order shows Home delivery', contains( $html, 'Home delivery' ) );
check( 'order slip: home-only shop order shows the address', contains( $html, 'Kerkstraat 1<br/>4811 AB Breda' ) );

$html = render_template( 'pdf-order-slip.php', array( 'shop_name' => 'Acme', 'orders' => array( $pickup_order ) ) );
check( 'order slip: pickup order shows its location', contains( $html, 'Pickup at' ) && contains( $html, 'Head office' ) );
check( 'order slip: pickup order shows no address', ! contains( $html, 'Kerkstraat 1' ) );

// Order overview --------------------------------------------------------

$overview_row = static fn( $order ) => array(
	'customer' => 'Anna de Vries',
	'items'    => array( array( 'qty' => 1, 'name' => 'Gift box', 'is_charity' => false ) ),
	'delivery' => ECS_Delivery::for_order( $order ),
);
$html = render_template( 'pdf-order-overview.php', array(
	'shop_name'    => 'Acme',
	'rows'         => array( $overview_row( $home_only_order ), $overview_row( $pickup_order ) ),
	'order_count'  => 2,
	'generated_at' => '2026-12-18 10:00',
) );
check( 'overview: has a Delivery column', contains( $html, '>Delivery</th>' ) );
check( 'overview: home delivery row shows the address on one line', contains( $html, 'Home delivery: Kerkstraat 1, 4811 AB Breda' ) );
check( 'overview: pickup row shows the location', contains( $html, 'Pickup: Head office' ) );

finish();
