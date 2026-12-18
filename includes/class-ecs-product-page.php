<?php
/**
 * Single-product page styling + content pruning for credit shoppers.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Product_Page {

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ), 20 );
		add_action( 'wp', array( $this, 'setup_product_page' ) );

		add_filter( 'woocommerce_product_tabs', array( $this, 'remove_tabs' ) );
		add_filter( 'woocommerce_related_products', array( $this, 'filter_related_to_shop' ), 10, 3 );
	}

	/* --------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------ */

	public function enqueue_styles(): void {
		if ( ! is_product() || ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}
		wp_enqueue_style(
			'ecs-product',
			ECS_PLUGIN_URL . 'assets/css/product.css',
			array(),
			ECS_VERSION
		);
	}

	/* --------------------------------------------------------
	 * Conditional hook setup (runs once per product page request)
	 * ------------------------------------------------------ */

	public function setup_product_page(): void {
		if ( ! is_product() || ! ECS_Shop_Layout::is_shop_session() ) {
			return;
		}

		// Upsells — remove entirely.
		remove_action( 'woocommerce_after_single_product_summary', 'woocommerce_upsell_display', 15 );

		// Summary inserts.
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_stock_indicator' ), 4 );
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_back_link' ), 35 );
	}

	/* --------------------------------------------------------
	 * Filters
	 * ------------------------------------------------------ */

	public function remove_tabs( array $tabs ): array {
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return $tabs;
		}
		return array();
	}

	/**
	 * Intersect WC's same-category related products with the shop's allowed list
	 * so shoppers only see items they can actually add.
	 */
	public function filter_related_to_shop( array $related, $product_id, $args ): array {
		if ( ! ECS_Shop_Layout::is_shop_session() ) {
			return $related;
		}

		$shop_id = (int) ECS_Shop_Context::current();
		if ( ! $shop_id ) {
			return $related;
		}

		$shop_products = function_exists( 'get_field' ) ? get_field( 'ecs_shop_products', $shop_id ) : array();
		$shop_products = is_array( $shop_products ) ? array_map( 'intval', $shop_products ) : array();
		if ( ! $shop_products ) {
			return array();
		}

		// Exclude the current product and anything outside the shop list.
		$filtered = array_values( array_intersect( array_map( 'intval', $related ), $shop_products ) );
		$filtered = array_values( array_diff( $filtered, array( (int) $product_id ) ) );

		return $filtered;
	}

	/* --------------------------------------------------------
	 * Render helpers
	 * ------------------------------------------------------ */

	public function render_stock_indicator(): void {
		global $product;
		if ( ! $product || ! $product->is_in_stock() ) {
			return;
		}
		?>
		<div class="ecs-product__stock">
			<span class="ecs-product__stock-dot"></span>
			<?php esc_html_e( 'In stock', 'employer-credit-shop' ); ?>
		</div>
		<?php
	}

	public function render_back_link(): void {
		$shop_id = (int) ECS_Shop_Context::current();
		if ( ! $shop_id ) {
			return;
		}
		$url = get_permalink( $shop_id );
		if ( ! $url ) {
			return;
		}
		?>
		<a href="<?php echo esc_url( $url ); ?>" class="ecs-product__back-link">
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
			<?php esc_html_e( 'Back to shop', 'employer-credit-shop' ); ?>
		</a>
		<?php
	}
}

new ECS_Product_Page();
