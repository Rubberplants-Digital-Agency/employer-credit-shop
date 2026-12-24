<?php
/**
 * PDF template: one packing slip per order, page-break between orders.
 *
 * Expected locals: $shop_name, $orders (WC_Order[]).
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
	body { font-family: DejaVu Sans, sans-serif; font-size: 10.5pt; color: #333; }
	.order { page-break-after: always; }
	.order:last-child { page-break-after: auto; }
	h1 { font-size: 18pt; margin: 0 0 2px; color: #b87700; }
	h2 { font-size: 11pt; margin: 0 0 20px; font-weight: 500; color: #666; }
	.grid { width: 100%; margin-bottom: 22px; }
	.grid td { width: 50%; vertical-align: top; padding: 0 16px 0 0; border: none; }
	.grid h3 { font-size: 8.5pt; text-transform: uppercase; letter-spacing: 1px; color: #999; margin: 0 0 6px; font-weight: 700; }
	.grid p { margin: 0; line-height: 1.5; font-size: 10pt; }
	table.items { width: 100%; border-collapse: collapse; }
	table.items th, table.items td { padding: 8px 10px; border-bottom: 1px solid #e2e2e2; text-align: left; vertical-align: top; }
	table.items th { background: #fdf0d5; color: #5e3c00; font-weight: 700; font-size: 10pt; text-transform: uppercase; letter-spacing: 0.5px; }
	table.items td.qty, table.items th.qty { text-align: center; width: 60px; font-weight: 700; }
	table.items td.sku, table.items th.sku { color: #555; font-size: 9pt; width: 100px; }
	table.items td.supplier, table.items th.supplier { color: #555; font-size: 9pt; }
	table.items td.supplier-number, table.items th.supplier-number { color: #555; font-size: 9pt; width: 100px; }
	.empty { padding: 40px; text-align: center; color: #888; font-style: italic; }
</style>
</head>
<body>

<?php if ( empty( $orders ) ) : ?>
	<div class="empty"><?php esc_html_e( 'No orders to print.', 'employer-credit-shop' ); ?></div>
<?php else : ?>
	<?php foreach ( $orders as $order ) :
		$delivery  = ECS_Delivery::for_order( $order );
		$date      = $order->get_date_created() ? $order->get_date_created()->date( 'Y-m-d' ) : '';
		$full_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		?>
		<div class="order">

			<h1><?php printf( esc_html__( 'Order #%s', 'employer-credit-shop' ), esc_html( $order->get_order_number() ) ); ?></h1>
			<h2><?php echo esc_html( $shop_name ); ?> &middot; <?php echo esc_html( $date ); ?></h2>

			<table class="grid">
				<tr>
					<td>
						<h3><?php esc_html_e( 'Recipient', 'employer-credit-shop' ); ?></h3>
						<p>
							<?php echo esc_html( $full_name ); ?><br>
							<?php echo esc_html( $order->get_billing_email() ); ?>
						</p>
					</td>
					<td>
						<h3><?php esc_html_e( 'Delivery', 'employer-credit-shop' ); ?></h3>
						<p>
							<?php if ( ECS_Delivery::PICKUP === $delivery['method'] ) : ?>
								<?php esc_html_e( 'Pickup at', 'employer-credit-shop' ); ?>
								<strong><?php echo esc_html( $delivery['location'] ); ?></strong>
							<?php else : ?>
								<?php esc_html_e( 'Home delivery', 'employer-credit-shop' ); ?><br>
								<?php echo $delivery['address'] ? wp_kses_post( $delivery['address'] ) : '&mdash;'; ?>
							<?php endif; ?>
						</p>
					</td>
				</tr>
			</table>

			<table class="items">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Product', 'employer-credit-shop' ); ?></th>
						<th class="qty"><?php esc_html_e( 'Qty', 'employer-credit-shop' ); ?></th>
						<th class="sku"><?php esc_html_e( 'SKU', 'employer-credit-shop' ); ?></th>
						<th class="supplier"><?php esc_html_e( 'Supplier', 'employer-credit-shop' ); ?></th>
						<th class="supplier-number"><?php esc_html_e( 'Supplier #', 'employer-credit-shop' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $order->get_items() as $item ) :
						$product   = $item->get_product();
						$parent_id = $product && $product->is_type( 'variation' ) ? $product->get_parent_id() : ( $product ? $product->get_id() : 0 );
						$sku       = $product ? $product->get_sku() : '';
						$supplier  = $parent_id && function_exists( 'get_field' ) ? (string) get_field( 'ecs_supplier', $parent_id ) : '';
						$supp_num  = $parent_id && function_exists( 'get_field' ) ? (string) get_field( 'ecs_supplier_number', $parent_id ) : '';
						?>
						<tr>
							<td><?php echo esc_html( $item->get_name() ); ?></td>
							<td class="qty"><?php echo (int) $item->get_quantity(); ?></td>
							<td class="sku"><?php echo esc_html( $sku ); ?></td>
							<td class="supplier"><?php echo esc_html( $supplier ); ?></td>
							<td class="supplier-number"><?php echo esc_html( $supp_num ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

		</div>
	<?php endforeach; ?>
<?php endif; ?>

</body>
</html>
