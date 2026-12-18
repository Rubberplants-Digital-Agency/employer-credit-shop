<?php
/**
 * PDF template: per-shop order overview — one row per order showing
 * the customer name and what they ordered.
 *
 * Expected locals: $shop_name, $rows, $order_count, $generated_at.
 *
 * $rows[]: array{
 *     customer: string,
 *     items: array<int, array{qty: int, name: string, is_charity: bool}>,
 *     delivery: array, as returned by ECS_Delivery::for_order(),
 * }
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
	@page { margin: 18mm 14mm; }
	body { font-family: DejaVu Sans, sans-serif; font-size: 10pt; color: #333; }
	h1 { font-size: 20pt; margin: 0 0 4px; color: #b87700; }
	h2 { font-size: 12pt; margin: 0 0 20px; font-weight: 500; color: #666; }
	.meta { font-size: 9pt; color: #888; margin-bottom: 20px; }
	.meta span { margin-right: 16px; }
	table { width: 100%; border-collapse: collapse; }
	th, td { padding: 10px 12px; border-bottom: 1px solid #e2e2e2; text-align: left; vertical-align: top; }
	th { background: #fdf0d5; color: #5e3c00; font-weight: 700; font-size: 9.5pt; text-transform: uppercase; letter-spacing: 0.5px; }
	td.customer, th.customer { width: 25%; font-weight: 600; }
	td.items, th.items { width: 45%; }
	td.delivery, th.delivery { width: 30%; font-size: 9pt; color: #555; }
	td.items ul { margin: 0; padding: 0; list-style: none; }
	td.items li { padding: 2px 0; }
	td.items .qty { display: inline-block; min-width: 28px; color: #b87700; font-weight: 700; }
	td.items .charity { color: #76267b; font-style: italic; }
	td.items .charity .qty { color: #76267b; }
	.empty { padding: 40px; text-align: center; color: #888; font-style: italic; }
</style>
</head>
<body>

<h1><?php echo esc_html( $shop_name ); ?></h1>
<h2><?php esc_html_e( 'Order overview', 'employer-credit-shop' ); ?></h2>

<div class="meta">
	<span><?php echo esc_html( $generated_at ); ?></span>
	<span><?php printf( esc_html( _n( '%d order', '%d orders', $order_count, 'employer-credit-shop' ) ), (int) $order_count ); ?></span>
</div>

<?php if ( empty( $rows ) ) : ?>
	<div class="empty"><?php esc_html_e( 'No orders yet.', 'employer-credit-shop' ); ?></div>
<?php else : ?>
	<table>
		<thead>
			<tr>
				<th class="customer"><?php esc_html_e( 'Customer', 'employer-credit-shop' ); ?></th>
				<th class="items"><?php esc_html_e( 'Items', 'employer-credit-shop' ); ?></th>
				<th class="delivery"><?php esc_html_e( 'Delivery', 'employer-credit-shop' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td class="customer"><?php echo esc_html( $row['customer'] ); ?></td>
					<td class="items">
						<ul>
							<?php foreach ( $row['items'] as $item ) : ?>
								<li<?php echo $item['is_charity'] ? ' class="charity"' : ''; ?>>
									<span class="qty"><?php echo (int) $item['qty']; ?> &times;</span>
									<?php echo esc_html( $item['name'] ); ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</td>
					<td class="delivery">
						<?php
						$delivery = $row['delivery'];
						if ( ECS_Delivery::PICKUP === $delivery['method'] ) {
							/* translators: %s: pickup location */
							echo esc_html( sprintf( __( 'Pickup: %s', 'employer-credit-shop' ), $delivery['location'] ) );
						} elseif ( '' !== $delivery['address_line'] ) {
							/* translators: %s: delivery address on one line */
							echo esc_html( sprintf( __( 'Home delivery: %s', 'employer-credit-shop' ), $delivery['address_line'] ) );
						} else {
							esc_html_e( 'Home delivery', 'employer-credit-shop' );
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>

</body>
</html>
