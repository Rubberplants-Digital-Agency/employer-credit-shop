<?php
/**
 * Minimal stand-ins for the WordPress and WooCommerce pieces the code under
 * test touches, so the tests run with plain `php` and no WordPress install.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'ECS_PLUGIN_DIR', dirname( __DIR__ ) . '/' );

function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_html__( $text, $domain = '' ) { return esc_html( $text ); }
function esc_html_e( $text, $domain = '' ) { echo esc_html( $text ); }
function _n( $single, $plural, $number, $domain = '' ) { return 1 === (int) $number ? $single : $plural; }
function wp_kses_post( $html ) { return (string) $html; }

/**
 * Fake WC_Order. Getters return what WooCommerce returns for a stored order:
 * strings, '' when a field is empty. get_formatted_*_address() joins the
 * filled-in lines with <br/> and is '' only when every field is empty; the
 * shipping one is also '' unless has_shipping_address() (address line 1 or 2
 * filled), as in WC_Order.
 */
class Fake_Order {
	private array $meta;
	private array $billing;
	private array $shipping;

	public function __construct( array $meta = array(), array $billing = array(), array $shipping = array() ) {
		$this->meta     = $meta;
		$this->billing  = $billing;
		$this->shipping = $shipping;
	}

	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }

	private function part( array $address, string $key ): string { return (string) ( $address[ $key ] ?? '' ); }

	private function formatted( array $address ): string {
		if ( ! array_filter( $address ) ) {
			return '';
		}
		$lines = array(
			trim( $this->part( $address, 'first_name' ) . ' ' . $this->part( $address, 'last_name' ) ),
			$this->part( $address, 'address_1' ),
			$this->part( $address, 'address_2' ),
			trim( $this->part( $address, 'postcode' ) . ' ' . $this->part( $address, 'city' ) ),
		);
		return implode( '<br/>', array_filter( $lines ) );
	}

	public function get_formatted_billing_address() { return $this->formatted( $this->billing ); }
	public function get_formatted_shipping_address() { return $this->has_shipping_address() ? $this->formatted( $this->shipping ) : ''; }

	public function has_shipping_address() {
		return '' !== $this->part( $this->shipping, 'address_1' ) || '' !== $this->part( $this->shipping, 'address_2' );
	}

	public function get_address( $type = 'billing' ) {
		$address = 'shipping' === $type ? $this->shipping : $this->billing;
		$fields  = array();
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $key ) {
			$fields[ $key ] = $this->part( $address, $key );
		}
		return $fields;
	}

	public function get_billing_first_name() { return $this->part( $this->billing, 'first_name' ); }
	public function get_billing_last_name() { return $this->part( $this->billing, 'last_name' ); }
	public function get_billing_email() { return $this->part( $this->billing, 'email' ); }
	public function get_order_number() { return '1001'; }
	public function get_date_created() { return null; }
	public function get_items() { return array(); }
}

$GLOBALS['ecs_test_failures'] = 0;
$GLOBALS['ecs_test_count']    = 0;

function check( string $name, bool $passed, string $detail = '' ): void {
	$GLOBALS['ecs_test_count']++;
	if ( $passed ) {
		echo "ok   - $name\n";
		return;
	}
	$GLOBALS['ecs_test_failures']++;
	echo "FAIL - $name\n" . ( $detail ? "       $detail\n" : '' );
}

function finish(): void {
	printf( "\n%d tests, %d failed\n", $GLOBALS['ecs_test_count'], $GLOBALS['ecs_test_failures'] );
	exit( $GLOBALS['ecs_test_failures'] ? 1 : 0 );
}
