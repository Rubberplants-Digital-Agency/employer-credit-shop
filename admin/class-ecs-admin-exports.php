<?php
/**
 * Admin exports — picking slip + per-order slip PDFs.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Admin_Exports {

	public function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'admin_post_ecs_export_picking_slip', array( $this, 'export_picking_slip' ) );
		add_action( 'admin_post_ecs_export_order_slips', array( $this, 'export_order_slips' ) );
		add_action( 'admin_post_ecs_export_order_overview', array( $this, 'export_order_overview' ) );
	}

	/* --------------------------------------------------------
	 * Meta box on the Shop edit screen
	 * ------------------------------------------------------ */

	public function register_meta_box(): void {
		add_meta_box(
			'ecs_shop_exports',
			__( 'Exports', 'employer-credit-shop' ),
			array( $this, 'render_meta_box' ),
			'shop',
			'side',
			'low'
		);
	}

	public function render_meta_box( WP_Post $post ): void {
		$shop_id     = (int) $post->ID;
		$order_count = count( $this->get_orders( $shop_id ) );
		$nonce       = wp_create_nonce( 'ecs_export_' . $shop_id );
		$base        = admin_url( 'admin-post.php' );

		$picking_url = add_query_arg(
			array(
				'action'   => 'ecs_export_picking_slip',
				'shop_id'  => $shop_id,
				'_wpnonce' => $nonce,
			),
			$base
		);
		$orders_url  = add_query_arg(
			array(
				'action'   => 'ecs_export_order_slips',
				'shop_id'  => $shop_id,
				'_wpnonce' => $nonce,
			),
			$base
		);
		$overview_url = add_query_arg(
			array(
				'action'   => 'ecs_export_order_overview',
				'shop_id'  => $shop_id,
				'_wpnonce' => $nonce,
			),
			$base
		);

		$disabled = $order_count < 1;
		?>
		<p>
			<?php
			printf(
				esc_html( _n( '%d paid order', '%d paid orders', $order_count, 'employer-credit-shop' ) ),
				(int) $order_count
			);
			?>
		</p>
		<p>
			<a class="button button-primary<?php echo $disabled ? ' disabled' : ''; ?>"
			   href="<?php echo $disabled ? '#' : esc_url( $picking_url ); ?>"
			   <?php echo $disabled ? 'aria-disabled="true" onclick="return false;"' : ''; ?>>
				<?php esc_html_e( 'Download picking slip (PDF)', 'employer-credit-shop' ); ?>
			</a>
		</p>
		<p>
			<a class="button<?php echo $disabled ? ' disabled' : ''; ?>"
			   href="<?php echo $disabled ? '#' : esc_url( $orders_url ); ?>"
			   <?php echo $disabled ? 'aria-disabled="true" onclick="return false;"' : ''; ?>>
				<?php esc_html_e( 'Download order slips (PDF)', 'employer-credit-shop' ); ?>
			</a>
		</p>
		<p>
			<a class="button<?php echo $disabled ? ' disabled' : ''; ?>"
			   href="<?php echo $disabled ? '#' : esc_url( $overview_url ); ?>"
			   <?php echo $disabled ? 'aria-disabled="true" onclick="return false;"' : ''; ?>>
				<?php esc_html_e( 'Download order overview (PDF)', 'employer-credit-shop' ); ?>
			</a>
		</p>
		<p class="description">
			<?php esc_html_e( 'Includes processing and completed orders for this shop.', 'employer-credit-shop' ); ?>
		</p>
		<?php
	}

	/* --------------------------------------------------------
	 * Data
	 * ------------------------------------------------------ */

	private function get_orders( int $shop_id ): array {
		if ( ! $shop_id || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders( array(
			'limit'      => -1,
			'status'     => array( 'processing', 'completed' ),
			'type'       => 'shop_order',
			'orderby'    => 'date',
			'order'      => 'ASC',
			'meta_query' => array(
				array(
					'key'   => 'ecs_shop_id',
					'value' => $shop_id,
				),
			),
		) );
		return is_array( $orders ) ? $orders : array();
	}

	/* --------------------------------------------------------
	 * Export handlers
	 * ------------------------------------------------------ */

	public function export_picking_slip(): void {
		$shop_id = isset( $_GET['shop_id'] ) ? absint( $_GET['shop_id'] ) : 0;
		$this->authorize( $shop_id );

		$orders    = $this->get_orders( $shop_id );
		$shop_name = $this->shop_name( $shop_id );

		// Charity product IDs configured on this shop — those rows go to a
		// separate "Donations" table so pickers can ignore them, while admin
		// still sees the donation totals.
		$charity_ids = $this->charity_product_ids( $shop_id );

		$rows         = array();
		$charity_rows = array();
		$total_qty    = 0;

		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				$product   = $item->get_product();
				$parent_id = $item->get_product_id();
				// A permanently deleted product leaves items that no longer
				// point to a usable product ID, so grouping by ID would merge
				// different deleted products into one row. Group those by
				// item name instead.
				$pid = $product
					? ( $item->get_variation_id() ?: $parent_id )
					: 'deleted:' . $item->get_name();
				$is_charity = in_array( (int) $parent_id, $charity_ids, true );

				if ( $is_charity ) {
					$bucket =& $charity_rows;
				} else {
					$bucket =& $rows;
				}

				if ( ! isset( $bucket[ $pid ] ) ) {
					$lookup_id      = $product && $product->is_type( 'variation' ) ? $product->get_parent_id() : (int) $pid;
					$has_acf        = $product && function_exists( 'get_field' );
					$bucket[ $pid ] = array(
						'name'            => $item->get_name(),
						'sku'             => $product ? $product->get_sku() : '',
						'supplier'        => $has_acf ? (string) get_field( 'ecs_supplier', $lookup_id ) : '',
						'supplier_number' => $has_acf ? (string) get_field( 'ecs_supplier_number', $lookup_id ) : '',
						'deleted'         => ! $product,
						'qty'             => 0,
					);
				}
				$bucket[ $pid ]['qty'] += (int) $item->get_quantity();
				if ( ! $is_charity ) {
					$total_qty += (int) $item->get_quantity();
				}
				unset( $bucket );
			}
		}
		uasort( $rows, static fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );
		uasort( $charity_rows, static fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );

		$generated_at = wp_date( 'Y-m-d H:i' );
		$order_count  = count( $orders );

		ob_start();
		include ECS_PLUGIN_DIR . 'templates/pdf/pdf-picking-slip.php';
		$html = ob_get_clean();

		$this->stream_pdf(
			$html,
			sprintf( 'picking-slip-%s-%s.pdf', sanitize_title( $shop_name ), wp_date( 'Y-m-d' ) )
		);
	}

	public function export_order_slips(): void {
		$shop_id = isset( $_GET['shop_id'] ) ? absint( $_GET['shop_id'] ) : 0;
		$this->authorize( $shop_id );

		$orders    = $this->get_orders( $shop_id );
		$shop_name = $this->shop_name( $shop_id );

		ob_start();
		include ECS_PLUGIN_DIR . 'templates/pdf/pdf-order-slip.php';
		$html = ob_get_clean();

		$this->stream_pdf(
			$html,
			sprintf( 'order-slips-%s-%s.pdf', sanitize_title( $shop_name ), wp_date( 'Y-m-d' ) )
		);
	}

	public function export_order_overview(): void {
		$shop_id = isset( $_GET['shop_id'] ) ? absint( $_GET['shop_id'] ) : 0;
		$this->authorize( $shop_id );

		$orders      = $this->get_orders( $shop_id );
		$shop_name   = $this->shop_name( $shop_id );
		$charity_ids = $this->charity_product_ids( $shop_id );

		$rows = array();
		foreach ( $orders as $order ) {
			$items = array();
			foreach ( $order->get_items() as $item ) {
				$items[] = array(
					'qty'        => (int) $item->get_quantity(),
					'name'       => $item->get_name(),
					'is_charity' => in_array( (int) $item->get_product_id(), $charity_ids, true ),
				);
			}

			$rows[] = array(
				'customer' => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'items'    => $items,
				'delivery' => ECS_Delivery::for_order( $order ),
			);
		}

		$generated_at = wp_date( 'Y-m-d H:i' );
		$order_count  = count( $orders );

		ob_start();
		include ECS_PLUGIN_DIR . 'templates/pdf/pdf-order-overview.php';
		$html = ob_get_clean();

		$this->stream_pdf(
			$html,
			sprintf( 'order-overview-%s-%s.pdf', sanitize_title( $shop_name ), wp_date( 'Y-m-d' ) )
		);
	}

	/* --------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------ */

	private function authorize( int $shop_id ): void {
		if ( ! $shop_id || 'shop' !== get_post_type( $shop_id ) ) {
			wp_die( esc_html__( 'Invalid shop.', 'employer-credit-shop' ) );
		}
		if ( ! ECS_Capabilities::can_manage_shop( $shop_id ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'employer-credit-shop' ) );
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ecs_export_' . $shop_id ) ) {
			wp_die( esc_html__( 'Invalid request.', 'employer-credit-shop' ) );
		}
		if ( ! class_exists( '\\ECS\\Vendor\\Dompdf\\Dompdf' ) ) {
			wp_die( esc_html__( 'Dompdf is not installed. Run "composer install" in the plugin directory.', 'employer-credit-shop' ) );
		}
	}

	private function shop_name( int $shop_id ): string {
		$name = function_exists( 'get_field' ) ? (string) get_field( 'ecs_employer_name', $shop_id ) : '';
		return $name ?: get_the_title( $shop_id );
	}

	/**
	 * Charity product IDs configured on this shop. Mirrors
	 * ECS_Checkout_Validation::get_charity_product_ids() but takes an
	 * explicit shop_id (the other helper reads it from user meta).
	 */
	private function charity_product_ids( int $shop_id ): array {
		if ( ! $shop_id || ! function_exists( 'get_field' ) ) {
			return array();
		}
		$raw = get_field( 'ecs_charity_product', $shop_id );
		if ( is_array( $raw ) ) {
			return array_values( array_filter( array_map( 'intval', $raw ) ) );
		}
		return $raw ? array( (int) $raw ) : array();
	}

	private function stream_pdf( string $html, string $filename ): void {
		$options = new \ECS\Vendor\Dompdf\Options();
		$options->set( 'isRemoteEnabled', false );
		$options->set( 'defaultFont', 'DejaVu Sans' );

		$dompdf = new \ECS\Vendor\Dompdf\Dompdf( $options );
		$dompdf->loadHtml( $html );
		$dompdf->setPaper( 'A4' );
		$dompdf->render();
		$dompdf->stream( $filename, array( 'Attachment' => true ) );
		exit;
	}
}

new ECS_Admin_Exports();
