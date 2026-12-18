<?php
/**
 * Token display — replace WooCommerce euro prices with token amounts.
 *
 * Only active on shop CPT pages, cart, and checkout for authenticated credit shoppers.
 * In WooCommerce's order emails the Order decides instead: credits for a credit
 * Order, euros for any other order.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Token_Display {

	/**
	 * While WooCommerce renders an email's order table: whether that Order is
	 * a credit Order. Null outside an email's order table.
	 */
	private static ?bool $email_order_is_credit = null;

	public function __construct() {
		// Product prices.
		add_filter( 'woocommerce_get_price_html', array( $this, 'token_price_html' ), 10, 2 );
		add_filter( 'woocommerce_variable_price_html', array( $this, 'token_variable_price_html' ), 10, 2 );

		// Cart prices.
		add_filter( 'woocommerce_cart_item_price', array( $this, 'token_cart_item_price' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'token_cart_item_subtotal' ), 10, 3 );
		add_filter( 'woocommerce_cart_subtotal', array( $this, 'token_cart_subtotal' ), 10, 3 );
		add_filter( 'woocommerce_cart_total', array( $this, 'token_cart_total' ) );

		// Mini cart widget prices.
		add_filter( 'woocommerce_widget_cart_item_quantity', array( $this, 'token_mini_cart_item' ), 10, 3 );

		// Replace formatted price with credits everywhere (covers mini cart totals, order totals, etc).
		add_filter( 'wc_price', array( $this, 'replace_formatted_price' ), 10, 5 );

		// Currency symbol fallback.
		add_filter( 'woocommerce_currency_symbol', array( $this, 'replace_currency_symbol' ), 10, 2 );

		// Order emails: credits or euros follow the Order being emailed.
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'begin_email_order_table' ), PHP_INT_MIN );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'end_email_order_table' ), PHP_INT_MAX );

		// Redirect cart page to checkout for credit shoppers.
		add_action( 'template_redirect', array( $this, 'redirect_cart_to_checkout' ) );

		// AJAX endpoints.
		add_action( 'wp_ajax_ecs_load_products', array( $this, 'ajax_load_products' ) );

		// Frontend assets on shop pages.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/* --------------------------------------------------------
	 * Context check
	 * ------------------------------------------------------ */

	/**
	 * Should we display credits instead of euros?
	 * Covers all frontend contexts: pages, WC AJAX, and theme AJAX.
	 */
	public static function should_show_tokens(): bool {
		// In an order email, the Order decides — not whoever is logged in.
		if ( null !== self::$email_order_is_credit ) {
			return self::$email_order_is_credit;
		}

		if ( ! is_user_logged_in() ) {
			return false;
		}

		// Administrators and shop managers previewing a Shop see credits too.
		if ( is_singular( 'shop' ) && ECS_Capabilities::can_preview_shops() ) {
			return true;
		}

		// Any active credit_shopper invite anywhere is enough to swap euros for
		// credits site-wide. Per-page shop disambiguation happens at the level
		// of headers, balance widgets, and add-to-cart validation.
		if ( ! ECS_Auth::user_has_any_active_invite() ) {
			// Except on the shopper's own order: process_payment() flips the
			// invite to 'completed' before redirecting to the thank-you page,
			// so the test above fails right there. is_shop_session() already
			// accepts the completed invite behind this order — defer to it.
			$is_order_page = ( function_exists( 'is_order_received_page' ) && is_order_received_page() )
				|| ( function_exists( 'is_view_order_page' ) && is_view_order_page() );
			return $is_order_page && ECS_Shop_Layout::is_shop_session();
		}

		// Standard frontend page requests.
		if ( ! is_admin() ) {
			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				return false;
			}
			if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
				return false;
			}
			return true;
		}

		// WC AJAX endpoints (run through admin-ajax.php so is_admin() is true).
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			// WooCommerce wc-ajax requests.
			if ( isset( $_REQUEST['wc-ajax'] ) ) {
				$wc_action       = sanitize_key( wp_unslash( $_REQUEST['wc-ajax'] ) );
				$frontend_actions = array(
					'get_refreshed_fragments',
					'update_shipping_method',
					'apply_coupon',
					'remove_coupon',
					'update_order_review',
					'add_to_cart',
					'get_cart_totals',
					'reload_fragments',
				);
				if ( in_array( $wc_action, $frontend_actions, true ) ) {
					return true;
				}
			}

			// Our own plugin AJAX + Flatsome quick view.
			$action              = isset( $_REQUEST['action'] ) ? sanitize_key( $_REQUEST['action'] ) : '';
			$frontend_ajax       = array(
				'ecs_get_drawer_state',
				'ecs_update_cart_qty',
				'ecs_remove_cart_item',
				'ecs_load_products',
				'ecs_donate_remainder',
				'ux_quick_view',
				'flatsome_quickview',
			);
			if ( in_array( $action, $frontend_ajax, true ) ) {
				return true;
			}

			// Generic WC add-to-cart via admin-ajax.
			if ( 'woocommerce_add_to_cart' === $action ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An order email starts rendering its order table: show credits for a
	 * credit Order, euros for any other order. Paying with credits claims the
	 * shopper's invite before WooCommerce sends the admin "New order" email,
	 * so the invite test in should_show_tokens() can't be trusted here.
	 * The table holds every amount in the email: line subtotals, subtotal,
	 * shipping, fees, discounts, taxes and the total.
	 */
	public static function begin_email_order_table( $order ): void {
		self::$email_order_is_credit = $order instanceof \WC_Order && (bool) $order->get_meta( 'ecs_shop_id' );
	}

	/**
	 * The order table is done: back to the request's own context, so nothing
	 * carries over to the next email or to anything else in the request.
	 * If something throws inside the table, WooCommerce catches it and this
	 * never runs; the next order email's begin_email_order_table() overwrites
	 * the setting again.
	 */
	public static function end_email_order_table(): void {
		self::$email_order_is_credit = null;
	}

	/* --------------------------------------------------------
	 * Format helper
	 * ------------------------------------------------------ */

	/**
	 * Format a euro price as a token string.
	 */
	private static function format_tokens( float $euros ): string {
		$tokens = Employer_Credit_Shop::euros_to_tokens( $euros );
		return sprintf(
			/* translators: %d: number of credits */
			_n( '%d credit', '%d credits', $tokens, 'employer-credit-shop' ),
			$tokens
		);
	}

	/* --------------------------------------------------------
	 * Product price filters
	 * ------------------------------------------------------ */

	public function token_price_html( string $price_html, $product ): string {
		if ( ! self::should_show_tokens() ) {
			return $price_html;
		}

		$price = (float) $product->get_price();
		if ( $price <= 0 ) {
			return $price_html;
		}

		return '<span class="ecs-token-price">' . esc_html( self::format_tokens( $price ) ) . '</span>';
	}

	public function token_variable_price_html( string $price_html, $product ): string {
		if ( ! self::should_show_tokens() ) {
			return $price_html;
		}

		$min_price = (float) $product->get_variation_price( 'min' );
		$max_price = (float) $product->get_variation_price( 'max' );

		$min_tokens = Employer_Credit_Shop::euros_to_tokens( $min_price );
		$max_tokens = Employer_Credit_Shop::euros_to_tokens( $max_price );

		if ( $min_tokens === $max_tokens ) {
			$text = self::format_tokens( $min_price );
		} else {
			$text = sprintf(
				/* translators: 1: min tokens, 2: max tokens */
				__( '%1$d–%2$d credits', 'employer-credit-shop' ),
				$min_tokens,
				$max_tokens
			);
		}

		return '<span class="ecs-token-price">' . esc_html( $text ) . '</span>';
	}

	/* --------------------------------------------------------
	 * Cart price filters
	 * ------------------------------------------------------ */

	public function token_cart_item_price( string $price_html, array $cart_item, string $cart_item_key ): string {
		if ( ! self::should_show_tokens() ) {
			return $price_html;
		}

		$price = (float) $cart_item['data']->get_price();
		return '<span class="ecs-token-price">' . esc_html( self::format_tokens( $price ) ) . '</span>';
	}

	public function token_cart_item_subtotal( string $subtotal_html, array $cart_item, string $cart_item_key ): string {
		if ( ! self::should_show_tokens() ) {
			return $subtotal_html;
		}

		$tokens = Employer_Credit_Shop::line_tokens( $cart_item['data'], (int) $cart_item['quantity'] );

		return '<span class="ecs-token-price">' . esc_html( sprintf(
			/* translators: %d: number of credits */
			_n( '%d credit', '%d credits', $tokens, 'employer-credit-shop' ),
			$tokens
		) ) . '</span>';
	}

	/**
	 * Cart subtotal and total both render the cart's authoritative credit value.
	 * Converting the euro figures here instead would over-count charity lines,
	 * whose per-unit price is a rounded €1/3 (see Employer_Credit_Shop::cart_tokens).
	 */
	public function token_cart_subtotal( string $subtotal, bool $compound, $cart ): string {
		if ( ! self::should_show_tokens() ) {
			return $subtotal;
		}

		return self::render_tokens( Employer_Credit_Shop::cart_tokens() );
	}

	public function token_cart_total( string $total_html ): string {
		if ( ! self::should_show_tokens() ) {
			return $total_html;
		}

		return self::render_tokens( Employer_Credit_Shop::cart_tokens() );
	}

	/**
	 * Wrap an already-computed credit count in the display markup.
	 */
	private static function render_tokens( int $tokens ): string {
		return '<span class="ecs-token-price">' . esc_html( sprintf(
			/* translators: %d: number of credits */
			_n( '%d credit', '%d credits', $tokens, 'employer-credit-shop' ),
			$tokens
		) ) . '</span>';
	}

	/* --------------------------------------------------------
	 * Mini cart widget
	 * ------------------------------------------------------ */

	public function token_mini_cart_item( string $html, array $cart_item, string $cart_item_key ): string {
		if ( ! self::should_show_tokens() ) {
			return $html;
		}

		$price  = (float) $cart_item['data']->get_price();
		$qty    = (int) $cart_item['quantity'];
		$tokens = Employer_Credit_Shop::euros_to_tokens( $price );

		return '<span class="quantity">' . $qty . ' &times; <span class="ecs-token-price">' . esc_html( self::format_tokens( $price ) ) . '</span></span>';
	}

	/* --------------------------------------------------------
	 * Catch-all: replace wc_price() output with credits
	 * ------------------------------------------------------ */

	public function replace_formatted_price( string $return, $price, array $args, float $unformatted_price, $original_price ): string {
		if ( ! self::should_show_tokens() ) {
			return $return;
		}

		$credits = Employer_Credit_Shop::euros_to_tokens( abs( (float) $unformatted_price ) );
		return '<span class="ecs-token-price">' . esc_html( sprintf(
			_n( '%d credit', '%d credits', $credits, 'employer-credit-shop' ),
			$credits
		) ) . '</span>';
	}

	/**
	 * Replace currency symbol with "credits" as a fallback.
	 */
	public function replace_currency_symbol( string $symbol, string $currency ): string {
		if ( self::should_show_tokens() ) {
			return __( 'credits', 'employer-credit-shop' );
		}
		return $symbol;
	}

	/* --------------------------------------------------------
	 * Cart page redirect
	 * ------------------------------------------------------ */

	public function redirect_cart_to_checkout(): void {
		if ( ! is_cart() ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( ! ECS_Auth::user_has_any_active_invite() ) {
			return;
		}

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/* --------------------------------------------------------
	 * AJAX: load paginated + filtered products
	 * ------------------------------------------------------ */

	public function ajax_load_products(): void {
		check_ajax_referer( 'ecs_frontend', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error();
		}

		$shop_id     = absint( $_POST['shop_id'] ?? 0 );
		$page        = max( 1, absint( $_POST['page'] ?? 1 ) );
		$category    = sanitize_text_field( $_POST['category'] ?? 'all' );
		$max_price   = absint( $_POST['max_price'] ?? 0 );
		$sort        = sanitize_key( $_POST['sort'] ?? 'name_asc' );
		$per_page    = 24;

		if ( ! $shop_id ) {
			wp_send_json_error();
		}

		// Scope: credit shoppers may only load Shops they hold an active invite
		// for. Administrators and shop managers may preview any Shop.
		if ( ! ECS_Capabilities::can_preview_shops() ) {
			if ( ! ECS_Auth::get_invite_for_shop( $shop_id ) ) {
				wp_send_json_error();
			}
		}

		$product_ids = get_field( 'ecs_shop_products', $shop_id );
		if ( empty( $product_ids ) ) {
			wp_send_json_success( array( 'html' => '', 'total' => 0, 'pages' => 0, 'page' => 1 ) );
		}

		// Build query args.
		$args = array(
			'include'  => $product_ids,
			'limit'    => $per_page,
			'page'     => $page,
			'status'   => 'publish',
			'paginate' => true,
		);

		// Sort options. Price uses the WC `_price` numeric meta. Name sorts
		// the product title alphabetically. Unknown values fall through to
		// name_asc so a stale form value can never break the listing.
		switch ( $sort ) {
			case 'name_desc':
				$args['orderby'] = 'title';
				$args['order']   = 'DESC';
				break;
			case 'price_asc':
				$args['orderby']  = 'meta_value_num';
				$args['meta_key'] = '_price';
				$args['order']    = 'ASC';
				break;
			case 'price_desc':
				$args['orderby']  = 'meta_value_num';
				$args['meta_key'] = '_price';
				$args['order']    = 'DESC';
				break;
			case 'name_asc':
			default:
				$args['orderby'] = 'title';
				$args['order']   = 'ASC';
				break;
		}

		// Category filter.
		if ( 'all' !== $category && $category ) {
			$args['category'] = array( $category );
		}

		$results  = wc_get_products( $args );
		$products = $results->products;
		$total    = $results->total;
		$pages    = $results->max_num_pages;

		// Filter by max token price (post-query since WC doesn't support token filtering).
		if ( $max_price > 0 ) {
			$max_euros = Employer_Credit_Shop::tokens_to_euros( $max_price );
			$filtered  = array();
			foreach ( $products as $product ) {
				if ( (float) $product->get_price() <= $max_euros ) {
					$filtered[] = $product;
				}
			}

			// If price filtering reduced results, we need a full count.
			if ( count( $filtered ) < count( $products ) ) {
				// Get all IDs to count properly.
				$all_args = array(
					'include'  => $product_ids,
					'limit'    => -1,
					'status'   => 'publish',
					'return'   => 'ids',
				);
				if ( 'all' !== $category && $category ) {
					$all_args['category'] = array( $category );
				}
				$all_ids = wc_get_products( $all_args );
				$price_count = 0;
				foreach ( $all_ids as $pid ) {
					$p = wc_get_product( $pid );
					if ( $p && (float) $p->get_price() <= $max_euros ) {
						$price_count++;
					}
				}
				$total = $price_count;
				$pages = (int) ceil( $total / $per_page );
			}

			$products = $filtered;
		}

		// Render product cards HTML.
		ob_start();
		foreach ( $products as $product ) :
			$price       = (float) $product->get_price();
			$token_price = Employer_Credit_Shop::euros_to_tokens( $price );
			$image_id    = $product->get_image_id();
			$image_url   = $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : wc_placeholder_img_src( 'woocommerce_thumbnail' );
			?>
			<div class="ecs-product-card">
				<a href="<?php echo esc_url( get_permalink( $product->get_id() ) ); ?>" class="ecs-product-card__link">
					<div class="ecs-product-card__image">
						<img src="<?php echo esc_url( $image_url ); ?>" alt="<?php echo esc_attr( $product->get_name() ); ?>">
					</div>
					<div class="ecs-product-card__body">
						<h3 class="ecs-product-card__title"><?php echo esc_html( $product->get_name() ); ?></h3>
					<p class="ecs-product-card__price">
						<?php
						printf(
							esc_html( _n( '%d credit', '%d credits', $token_price, 'employer-credit-shop' ) ),
							$token_price
						);
						?>
					</p>
				</div>
				</a>
				<div class="ecs-product-card__actions">
					<?php if ( $product->is_in_stock() && $product->is_type( 'simple' ) ) : ?>
						<button type="button" class="ecs-product-card__button ecs-add-to-cart"
							data-product-id="<?php echo esc_attr( $product->get_id() ); ?>">
							<span class="ecs-product-card__add-icon"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><circle cx="9" cy="21" r="1"></circle><circle cx="20" cy="21" r="1"></circle><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path></svg></span>
							<span class="ecs-product-card__label"><?php esc_html_e( 'Add to Cart', 'employer-credit-shop' ); ?></span>
						</button>
					<?php elseif ( ! $product->is_in_stock() ) : ?>
						<button type="button" class="ecs-product-card__button" disabled>
							<?php esc_html_e( 'Out of stock', 'employer-credit-shop' ); ?>
						</button>
					<?php endif; ?>
				</div>
			</div>
			<?php
		endforeach;
		$html = ob_get_clean();

		wp_send_json_success( array(
			'html'  => $html,
			'total' => $total,
			'pages' => $pages,
			'page'  => $page,
		) );
	}

	/* --------------------------------------------------------
	 * Frontend assets
	 * ------------------------------------------------------ */

	public function enqueue_assets(): void {
		// Drawer lives on both the shop singular page and individual product pages,
		// so shop-frontend.js (open/close, qty, refresh) needs to load on both.
		if ( ! is_singular( 'shop' ) && ! is_product() ) {
			return;
		}

		if ( ! self::should_show_tokens() ) {
			return;
		}

		wp_enqueue_style(
			'ecs-shop-frontend',
			ECS_PLUGIN_URL . 'assets/css/shop-frontend.css',
			array(),
			ECS_VERSION
		);

		wp_enqueue_script(
			'ecs-shop-frontend',
			ECS_PLUGIN_URL . 'assets/js/shop-frontend.js',
			array( 'jquery' ),
			ECS_VERSION,
			true
		);

		// shopId is the SHOP CPT id the page belongs to — never get_the_ID(),
		// which on a product page returns the product id. Resolve it through
		// the context resolver so product pages carry a real shop reference:
		// the drawer's AJAX refresh runs on admin-ajax.php, where is_product()
		// is false, so ECS_Shop_Context::current() can no longer fall back to
		// product-membership there. Posting 0 and hoping for the WC-session
		// cart-shop breadcrumb only works once the cart is pinned — before the
		// first add-to-cart it yields a zero-balance payload that overwrites
		// the correctly rendered header. The posted id is re-validated against
		// the user's own invites in ECS_Cart_Drawer::resolve_response_shop_id().
		wp_localize_script( 'ecs-shop-frontend', 'ecsShop', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'ecs_frontend' ),
			'shopId'  => (int) ECS_Shop_Context::current(),
			'i18n'    => array(
				'loading'         => __( 'Loading…', 'employer-credit-shop' ),
				'adding'          => __( 'Adding…', 'employer-credit-shop' ),
				'added'           => __( 'Added!', 'employer-credit-shop' ),
				'addToCart'       => __( 'Add to Cart', 'employer-credit-shop' ),
				'tokensRemaining' => __( 'credits remaining', 'employer-credit-shop' ),
				'spent'           => __( 'spent', 'employer-credit-shop' ),
				'noResults'       => __( 'No products match your filters.', 'employer-credit-shop' ),
				'allProducts'     => __( 'All Products', 'employer-credit-shop' ),
				'item'            => __( 'item', 'employer-credit-shop' ),
				'items'           => __( 'items', 'employer-credit-shop' ),
				'credit'          => __( 'credit', 'employer-credit-shop' ),
				'credits'         => __( 'credits', 'employer-credit-shop' ),
				'donating'        => __( 'Donating…', 'employer-credit-shop' ),
				'donate'          => __( 'Donate to charity', 'employer-credit-shop' ),
			),
		) );
	}
}

new ECS_Token_Display();
