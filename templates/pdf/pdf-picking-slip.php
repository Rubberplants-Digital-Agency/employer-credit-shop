<?php
/**
 * PDF template: aggregated picking slip (product × total qty across all orders).
 *
 * Expected locals: $shop_name, $rows, $charity_rows, $total_qty, $order_count,
 *                  $generated_at.
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
	body { font-family: DejaVu Sans, sans-serif; font-size: 10.5pt; color: #333; }
	h1 { font-size: 20pt; margin: 0 0 4px; color: #b87700; }
	h2 { font-size: 12pt; margin: 0 0 20px; font-weight: 500; color: #666; }
	.meta { font-size: 9pt; color: #888; margin-bottom: 24px; }
	.meta span { margin-right: 16px; }
	table { width: 100%; border-collapse: collapse; }
	th, td { padding: 8px 10px; border-bottom: 1px solid #e2e2e2; text-align: left; vertical-align: top; }
	th { background: #fdf0d5; color: #5e3c00; font-weight: 700; font-size: 10pt; text-transform: uppercase; letter-spacing: 0.5px; }
	td.qty, th.qty { text-align: center; width: 70px; }
	td.qty { font-weight: 700; font-size: 12pt; color: #b87700; }
	td.sku, th.sku { color: #555; font-size: 9pt; width: 110px; }
	td.supplier, th.supplier { color: #555; font-size: 9pt; }
	td.supplier-number, th.supplier-number { color: #555; font-size: 9pt; width: 110px; }
	.summary { margin-top: 20px; padding: 12px 16px; background: #fdf0d5; border-radius: 4px; font-weight: 700; }
	.empty { padding: 40px; text-align: center; color: #888; font-style: italic; }
	h3 { font-size: 11pt; margin: 28px 0 8px; color: #76267b; text-transform: uppercase; letter-spacing: 0.5px; }
	.donations th { background: #f3e5f4; color: #76267b; }
	.donations td.qty { color: #76267b; }
	.deleted { color: #999; font-size: 9pt; font-style: italic; }
</style>
</head>
<body>

<h1><?php echo esc_html( $shop_name ); ?></h1>
<h2><?php esc_html_e( 'Picking slip', 'employer-credit-shop' ); ?></h2>

<div class="meta">
	<span><?php echo esc_html( $generated_at ); ?></span>
	<span><?php printf( esc_html( _n( '%d order', '%d orders', $order_count, 'employer-credit-shop' ) ), (int) $order_count ); ?></span>
	<span><?php printf( esc_html( _n( '%d unit', '%d units', $total_qty, 'employer-credit-shop' ) ), (int) $total_qty ); ?></span>
</div>

<?php if ( empty( $rows ) && empty( $charity_rows ) ) : ?>
	<div class="empty"><?php esc_html_e( 'No items to pick yet.', 'employer-credit-shop' ); ?></div>
<?php else : ?>

	<?php if ( ! empty( $rows ) ) : ?>
		<table>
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
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td>
							<?php echo esc_html( $row['name'] ); ?>
							<?php if ( ! empty( $row['deleted'] ) ) : ?>
								<span class="deleted"><?php esc_html_e( '(deleted)', 'employer-credit-shop' ); ?></span>
							<?php endif; ?>
						</td>
						<td class="qty"><?php echo (int) $row['qty']; ?></td>
						<td class="sku"><?php echo esc_html( $row['sku'] ); ?></td>
						<td class="supplier"><?php echo esc_html( $row['supplier'] ); ?></td>
						<td class="supplier-number"><?php echo esc_html( $row['supplier_number'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

	<?php if ( ! empty( $charity_rows ) ) : ?>
		<h3><?php esc_html_e( 'Donations', 'employer-credit-shop' ); ?></h3>
		<table class="donations">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Product', 'employer-credit-shop' ); ?></th>
					<th class="qty"><?php esc_html_e( 'Credits', 'employer-credit-shop' ); ?></th>
					<th class="sku"><?php esc_html_e( 'SKU', 'employer-credit-shop' ); ?></th>
					<th class="supplier"><?php esc_html_e( 'Supplier', 'employer-credit-shop' ); ?></th>
					<th class="supplier-number"><?php esc_html_e( 'Supplier #', 'employer-credit-shop' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $charity_rows as $row ) : ?>
					<tr>
						<td>
							<?php echo esc_html( $row['name'] ); ?>
							<?php if ( ! empty( $row['deleted'] ) ) : ?>
								<span class="deleted"><?php esc_html_e( '(deleted)', 'employer-credit-shop' ); ?></span>
							<?php endif; ?>
						</td>
						<td class="qty"><?php echo (int) $row['qty']; ?></td>
						<td class="sku"><?php echo esc_html( $row['sku'] ); ?></td>
						<td class="supplier"><?php echo esc_html( $row['supplier'] ); ?></td>
						<td class="supplier-number"><?php echo esc_html( $row['supplier_number'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>

<?php endif; ?>

</body>
</html>
