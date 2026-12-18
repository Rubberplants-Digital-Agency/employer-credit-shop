<?php
/**
 * Template: Single Shop page.
 *
 * Shows the auth form if not authenticated, or the shop content if authenticated.
 * Can be overridden by placing single-shop.php in the active theme.
 */

defined( 'ABSPATH' ) || exit;

get_header();

$shop_id       = get_the_ID();
$requires_auth = apply_filters( 'ecs_shop_requires_auth', true, $shop_id );

if ( $requires_auth ) :

	include ECS_PLUGIN_DIR . 'templates/auth-form.php';

else :

	$invite        = ECS_Auth::get_current_invite();
	$employer_name = get_field( 'ecs_employer_name', $shop_id ) ?: get_the_title( $shop_id );
	$token_balance = $invite ? (int) $invite->token_balance : 0;
	$description   = get_field( 'ecs_shop_description', $shop_id );
	$logo_id       = get_field( 'ecs_employer_logo', $shop_id );
	$logo_url      = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
	$product_ids   = get_field( 'ecs_shop_products', $shop_id );

	// Cart totals. Only credit the WC cart against THIS shop's balance when
	// the cart is actually pinned to THIS shop — otherwise the shopper is
	// looking at Shop B while their cart is pinned to Shop A, and Shop A's
	// cart can't be spent from Shop B's balance.
	$cart_shop_id      = ECS_Security::pinned_cart_shop();
	$cart_matches_page = $cart_shop_id && $cart_shop_id === (int) $shop_id;
	$cart_total_tokens = ( $cart_matches_page && WC()->cart ) ? Employer_Credit_Shop::cart_tokens() : 0;
	$remaining_tokens  = $token_balance - $cart_total_tokens;
	$spent_pct         = $token_balance > 0 ? min( 100, round( ( $cart_total_tokens / $token_balance ) * 100 ) ) : 0;

	// Collect products, categories, and price range.
	$products    = array();
	$all_cats    = array();     // term_id => WP_Term
	$cat_counts  = array();     // slug    => direct product count
	$min_tokens  = PHP_INT_MAX;
	$max_tokens  = 0;

	if ( ! empty( $product_ids ) ) {
		$products = wc_get_products( array(
			'include' => $product_ids,
			'limit'   => -1,
			'status'  => 'publish',
			'orderby' => 'post__in',
		) );

		foreach ( $products as $product ) {
			$tp = Employer_Credit_Shop::euros_to_tokens( (float) $product->get_price() );
			if ( $tp < $min_tokens ) $min_tokens = $tp;
			if ( $tp > $max_tokens ) $max_tokens = $tp;

			$cats = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'all' ) );
			foreach ( $cats as $cat ) {
				$all_cats[ $cat->term_id ]  = $cat;
				$cat_counts[ $cat->slug ]   = ( $cat_counts[ $cat->slug ] ?? 0 ) + 1;
			}
		}

		// Pull in ancestor terms so the hierarchy is complete even when a parent
		// has no products directly assigned.
		foreach ( $all_cats as $cat ) {
			$pid = (int) $cat->parent;
			while ( $pid && ! isset( $all_cats[ $pid ] ) ) {
				$parent = get_term( $pid, 'product_cat' );
				if ( ! $parent || is_wp_error( $parent ) ) break;
				$all_cats[ $parent->term_id ] = $parent;
				$pid = (int) $parent->parent;
			}
		}
	}

	// Build the parent-id => children map, sorted alphabetically.
	$children_by_parent = array();
	foreach ( $all_cats as $cat ) {
		$children_by_parent[ (int) $cat->parent ][] = $cat;
	}
	foreach ( $children_by_parent as &$siblings ) {
		usort( $siblings, function( $a, $b ) { return strcmp( $a->name, $b->name ); } );
	}
	unset( $siblings );

	// Inclusive count for a branch (direct count + all descendants).
	$count_branch = function ( $term_id ) use ( &$count_branch, $children_by_parent, $all_cats, $cat_counts ) {
		$total = isset( $all_cats[ $term_id ] ) ? (int) ( $cat_counts[ $all_cats[ $term_id ]->slug ] ?? 0 ) : 0;
		if ( ! empty( $children_by_parent[ $term_id ] ) ) {
			foreach ( $children_by_parent[ $term_id ] as $child ) {
				$total += $count_branch( $child->term_id );
			}
		}
		return $total;
	};

	$check_svg = '<svg viewBox="0 0 12 12" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="2 6 5 9 10 3"/></svg>';

	?>

	<?php // ── Sticky Header ── ?>
	<header class="ecs-shop-header">
		<div class="ecs-shop-header__inner">
			<a href="<?php echo esc_url( get_permalink( $shop_id ) ); ?>" class="ecs-shop-header__left">
				<?php if ( $logo_url ) : ?>
					<img src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr( $employer_name ); ?>" class="ecs-shop-header__logo">
				<?php endif; ?>
				<span class="ecs-shop-header__company"><?php echo esc_html( $employer_name ); ?></span>
			</a>
			<div class="ecs-shop-header__actions">
				<?php ECS_Shop_Layout::render_faq_trigger(); ?>
				<div class="ecs-shop-header__balance" id="ecs-header-balance">
					<?php ECS_Shop_Layout::render_balance_icon(); ?>
					<span id="ecs-header-balance-text">
						<?php
						printf(
							/* translators: 1: remaining tokens, 2: total tokens */
							esc_html__( '%1$d / %2$d credits remaining', 'employer-credit-shop' ),
							$remaining_tokens,
							$token_balance
						);
						?>
					</span>
				</div>
			</div>
		</div>
	</header>

	<?php // Cross-shop cart notice — only fires when the shopper's WC cart
	// is pinned to a DIFFERENT shop than this one. ?>
	<div class="ecs-shop-container">
		<?php ECS_Shop_Layout::render_cross_shop_cart_notice( (int) $shop_id ); ?>
	</div>

	<?php // ── Hero row: welcome (2/3) + balance card (1/3) ── ?>
	<div class="ecs-shop-container">
		<div class="ecs-hero-row">
			<div class="ecs-welcome">
				<h1 class="ecs-welcome__title">
					<?php
					printf(
						/* translators: %s: employer name */
						esc_html__( 'Welcome to the %s Shop!', 'employer-credit-shop' ),
						esc_html( $employer_name )
					);
					?>
				</h1>
				<?php if ( $description ) : ?>
					<div class="ecs-welcome__message"><?php echo wp_kses_post( $description ); ?></div>
				<?php else : ?>
					<p class="ecs-welcome__message">
						<?php
						printf(
							/* translators: %d: number of tokens */
							esc_html__( 'You have %d credits to spend on anything you like. Browse the selection below, add items to your cart, and check out when you\'re ready. Happy shopping!', 'employer-credit-shop' ),
							$token_balance
						);
						?>
					</p>
				<?php endif; ?>
			</div>

			<div class="ecs-balance-card">
				<div class="ecs-balance-card__title"><?php esc_html_e( 'Your Credit Balance', 'employer-credit-shop' ); ?></div>
				<div class="ecs-balance-card__progress">
					<div class="ecs-balance-card__progress-fill" id="ecs-progress-fill" style="width: <?php echo esc_attr( $spent_pct ); ?>%;">
						<span id="ecs-progress-text">
							<?php
							printf(
								/* translators: %d: tokens spent */
								esc_html__( '%d spent', 'employer-credit-shop' ),
								$cart_total_tokens
							);
							?>
						</span>
					</div>
				</div>
				<div class="ecs-balance-card__stats">
					<div class="ecs-balance-stat">
						<div class="ecs-balance-stat__value" id="ecs-stat-total"><?php echo esc_html( $token_balance ); ?></div>
						<div class="ecs-balance-stat__label"><?php esc_html_e( 'Total', 'employer-credit-shop' ); ?></div>
					</div>
					<div class="ecs-balance-stat">
						<div class="ecs-balance-stat__value ecs-balance-stat__value--spent" id="ecs-stat-spent"><?php echo esc_html( $cart_total_tokens ); ?></div>
						<div class="ecs-balance-stat__label"><?php esc_html_e( 'In Cart', 'employer-credit-shop' ); ?></div>
					</div>
					<div class="ecs-balance-stat">
						<div class="ecs-balance-stat__value ecs-balance-stat__value--remaining" id="ecs-stat-remaining"><?php echo esc_html( $remaining_tokens ); ?></div>
						<div class="ecs-balance-stat__label"><?php esc_html_e( 'Left', 'employer-credit-shop' ); ?></div>
					</div>
				</div>
			</div>
		</div>
	</div>

	<?php // ── Main Layout ── ?>
	<div class="ecs-shop-container">
		<div class="ecs-shop-layout">

			<?php // ── Sidebar — filters only ── ?>
			<aside class="ecs-shop-sidebar">

				<?php // Filters ?>
				<?php if ( ! empty( $products ) ) : ?>
				<div class="ecs-filters">
					<?php if ( count( $all_cats ) > 0 ) : ?>
					<div class="ecs-filters__section">
						<div class="ecs-filters__title"><?php esc_html_e( 'Categories', 'employer-credit-shop' ); ?></div>
						<ul class="ecs-filters__list">
							<li class="ecs-filters__item ecs-filters__item--active" data-category="all">
								<span class="ecs-filters__item-label">
									<span class="ecs-filters__item-check"><?php echo $check_svg; ?></span>
									<?php esc_html_e( 'All Products', 'employer-credit-shop' ); ?>
								</span>
							</li>
							<?php
							$render_cat_tree = function ( $parent_id ) use ( &$render_cat_tree, $children_by_parent, $count_branch, $check_svg ) {
								if ( empty( $children_by_parent[ $parent_id ] ) ) {
									return;
								}
								foreach ( $children_by_parent[ $parent_id ] as $cat ) :
									$has_children = ! empty( $children_by_parent[ $cat->term_id ] );
									?>
									<li class="ecs-filters__item<?php echo $has_children ? ' ecs-filters__item--has-children' : ''; ?>" data-category="<?php echo esc_attr( $cat->slug ); ?>">
										<span class="ecs-filters__item-label">
											<span class="ecs-filters__item-check"><?php echo $check_svg; ?></span>
											<?php echo esc_html( $cat->name ); ?>
										</span>
										<?php if ( $has_children ) : ?>
											<button type="button" class="ecs-filters__toggle" aria-expanded="false" aria-label="<?php esc_attr_e( 'Toggle subcategories', 'employer-credit-shop' ); ?>">
												<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
											</button>
										<?php endif; ?>
									</li>
									<?php if ( $has_children ) : ?>
										<li class="ecs-filters__sub">
											<ul class="ecs-filters__list ecs-filters__list--sub">
												<?php $render_cat_tree( $cat->term_id ); ?>
											</ul>
										</li>
									<?php endif;
								endforeach;
							};
							$render_cat_tree( 0 );
							?>
						</ul>
					</div>
					<?php endif; ?>

					<?php if ( $min_tokens < $max_tokens ) : ?>
					<div class="ecs-filters__section">
						<div class="ecs-filters__title">
							<?php esc_html_e( 'Max Price', 'employer-credit-shop' ); ?>:
							<span class="ecs-filters__price-display" id="ecs-price-display"><?php echo esc_html( $max_tokens ); ?></span>
							<?php esc_html_e( 'credits', 'employer-credit-shop' ); ?>
						</div>
						<input type="range" class="ecs-price-slider" id="ecs-price-slider"
							min="<?php echo esc_attr( $min_tokens ); ?>"
							max="<?php echo esc_attr( $max_tokens ); ?>"
							value="<?php echo esc_attr( $max_tokens ); ?>"
							step="1">
						<div class="ecs-filters__price-labels">
							<span><?php echo esc_html( $min_tokens ); ?></span>
							<span><?php echo esc_html( $max_tokens ); ?></span>
						</div>
					</div>
					<?php endif; ?>

				</div>
				<?php endif; ?>

			</aside>

			<?php // ── Product Grid ── ?>
			<div class="ecs-products">
				<div class="ecs-products__header">
					<h2 class="ecs-products__title" id="ecs-products-title"><?php esc_html_e( 'All Products', 'employer-credit-shop' ); ?></h2>
					<span class="ecs-products__count" id="ecs-products-count"></span>
					<label class="ecs-products__sort">
						<span class="ecs-products__sort-label"><?php esc_html_e( 'Sort by', 'employer-credit-shop' ); ?></span>
						<select id="ecs-sort" class="ecs-products__sort-select">
							<option value="name_asc"><?php esc_html_e( 'Name: A → Z', 'employer-credit-shop' ); ?></option>
							<option value="name_desc"><?php esc_html_e( 'Name: Z → A', 'employer-credit-shop' ); ?></option>
							<option value="price_asc"><?php esc_html_e( 'Price: low to high', 'employer-credit-shop' ); ?></option>
							<option value="price_desc"><?php esc_html_e( 'Price: high to low', 'employer-credit-shop' ); ?></option>
						</select>
					</label>
				</div>

				<div class="ecs-products__grid" id="ecs-products-grid">
					<?php // Products loaded via AJAX. ?>
				</div>

				<div class="ecs-pagination" id="ecs-pagination"></div>
			</div>

		</div>
	</div>

	<?php

endif;

get_footer();
