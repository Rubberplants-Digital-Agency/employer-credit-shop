<?php
/**
 * Charity products — always worth exactly 1 credit.
 *
 * Charity ("Goede Doelen") products exist so a shopper can spend a remainder
 * that no real product fits. For that to work the unit has to be the smallest
 * possible: 1 credit. Anything larger strands credits, because
 * ECS_Checkout_Validation::validate_checkout() demands remaining === 0 and the
 * donate button can only add whole units — at 3 credits per unit a remainder of
 * 43 donates 42 and leaves the shopper permanently unable to check out.
 *
 * A euro price alone cannot express "1 credit": at multiplier 3 that is €1/3,
 * which is not representable in cents. So this class forces the price to the
 * closest sub-cent value that still converts DOWN to 1 credit — €0.3333 at
 * multiplier 3 — so an order's euro value tracks its credit value instead of
 * being 3x too high.
 *
 * Rounding DOWN in unit_price() is the load-bearing detail. euros_to_tokens()
 * uses ceil(), so €0.3334 would read back as 2 credits. This is also why the
 * old "price it at €0.34" note was wrong.
 *
 * That price only holds up because Employer_Credit_Shop converts credits per
 * unit rather than on a summed euro total: ceil( 0.3333 * 3 ) is 1 every time,
 * while summing first loses a credit per 100 units. Products are priced in
 * whole euros by client agreement, so per-unit conversion is exact for them and
 * charity is the only line that needs the sub-cent price.
 *
 * ::order_tokens() is the one place that still reads CREDITS_PER_UNIT directly:
 * a stored order line is cent-rounded, so 5 units come back as €1.67 and would
 * re-derive to 2 credits each.
 *
 * The price is locked in the admin: the pricing fields render read-only, and
 * any value that gets through anyway (quick edit, bulk edit, a direct POST) is
 * written back on save, so an edit visibly reverts on reload.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Charity {

	/** Product category that marks a product as a charity donation. */
	const CATEGORY_SLUG = 'goede-doelen';

	/** Credits one charity unit is always worth, whatever the conversion rate. */
	const CREDITS_PER_UNIT = 1;

	/** Request-level cache of every charity product ID, or null until resolved. */
	private static $product_ids = null;

	/** Re-entrancy guard: the lookup query must not trigger its own price filters. */
	private static $resolving = false;

	public static function init(): void {
		// Runtime price authority — wins over whatever sits in the DB, so a
		// stale or hand-edited price can never reach the cart.
		add_filter( 'woocommerce_product_get_price', array( __CLASS__, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_product_get_regular_price', array( __CLASS__, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_product_variation_get_price', array( __CLASS__, 'filter_price' ), 99, 2 );
		add_filter( 'woocommerce_product_variation_get_regular_price', array( __CLASS__, 'filter_price' ), 99, 2 );

		// No sale price — it would only render a bogus strikethrough, since
		// get_price() above is already fixed.
		add_filter( 'woocommerce_product_get_sale_price', array( __CLASS__, 'filter_sale_price' ), 99, 2 );
		add_filter( 'woocommerce_product_variation_get_sale_price', array( __CLASS__, 'filter_sale_price' ), 99, 2 );

		if ( is_admin() ) {
			// Write the price back on every admin save path. The full editor
			// saves the object afterwards; quick/bulk edit already saved, so
			// those need an explicit re-save.
			add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'force_price_on_save' ), 99 );
			add_action( 'woocommerce_product_quick_edit_save', array( __CLASS__, 'force_price_after_save' ), 99 );
			add_action( 'woocommerce_product_bulk_edit_save', array( __CLASS__, 'force_price_after_save' ), 99 );

			// Explain the lock and stop the fields accepting input.
			add_action( 'woocommerce_product_options_pricing', array( __CLASS__, 'render_price_lock' ) );
		}
	}

	/* --------------------------------------------------------
	 * Value
	 * ------------------------------------------------------ */

	/**
	 * Euro price of one charity unit: CREDITS_PER_UNIT expressed in euros,
	 * truncated to the finest precision WooCommerce actually keeps
	 * (price decimals + 2, so 4 by default).
	 *
	 * Truncated rather than rounded because euros_to_tokens() ceil()s: the
	 * value must convert back to CREDITS_PER_UNIT and never one credit more.
	 */
	public static function unit_price(): float {
		$multiplier = (float) ECS_TOKEN_MULTIPLIER;
		if ( $multiplier <= 0 ) {
			return 0.0;
		}

		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() + 2 : 4;
		$factor   = 10 ** max( 0, $decimals );

		return floor( ( self::CREDITS_PER_UNIT / $multiplier ) * $factor ) / $factor;
	}

	/* --------------------------------------------------------
	 * Detection
	 * ------------------------------------------------------ */

	/**
	 * True when the product (or, for a variation, its parent) sits in the
	 * charity category or any of its children.
	 */
	public static function is_charity_product( int $product_id ): bool {
		if ( $product_id <= 0 ) {
			return false;
		}

		$ids = self::charity_product_ids();
		if ( ! $ids ) {
			return false;
		}

		if ( in_array( $product_id, $ids, true ) ) {
			return true;
		}

		// Variations carry no categories of their own — fall back to the parent.
		if ( 'product_variation' === get_post_type( $product_id ) ) {
			$parent = (int) wp_get_post_parent_id( $product_id );
			if ( $parent && in_array( $parent, $ids, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every product ID in the charity category, resolved once per request.
	 *
	 * Deliberately one query for the whole (small) set rather than a term
	 * lookup per product: is_charity_product() is called from the
	 * woocommerce_product_get_price filter, which fires for every product on a
	 * catalogue page.
	 *
	 * include_children matches the scoping ECS_Shop_Fields applies to the
	 * charity relationship field.
	 */
	private static function charity_product_ids(): array {
		if ( null !== self::$product_ids ) {
			return self::$product_ids;
		}

		// Too early to ask — don't cache the empty answer, so a later call retries.
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return array();
		}

		// Should anything inside the lookup reach a price getter, answer "not
		// charity" for that pass rather than recursing into this query again.
		if ( self::$resolving ) {
			return array();
		}
		self::$resolving = true;

		$ids = get_posts( array(
			'post_type'              => 'product',
			'post_status'            => 'any',
			'numberposts'            => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'tax_query'              => array(
				array(
					'taxonomy'         => 'product_cat',
					'field'            => 'slug',
					'terms'            => self::CATEGORY_SLUG,
					'include_children' => true,
				),
			),
		) );

		self::$resolving   = false;
		self::$product_ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		return self::$product_ids;
	}

	/** Drop the cached set — category assignments change during an admin save. */
	private static function forget(): void {
		self::$product_ids = null;
	}

	/* --------------------------------------------------------
	 * Price filters
	 * ------------------------------------------------------ */

	public static function filter_price( $price, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $price;
		}
		if ( ! self::is_charity_product( (int) $product->get_id() ) ) {
			return $price;
		}

		return (string) self::unit_price();
	}

	public static function filter_sale_price( $price, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $price;
		}
		if ( ! self::is_charity_product( (int) $product->get_id() ) ) {
			return $price;
		}

		return '';
	}

	/* --------------------------------------------------------
	 * Admin: price lock
	 * ------------------------------------------------------ */

	/**
	 * Stamp the correct price onto a product being saved. Used on the full
	 * product editor, where WooCommerce saves the object for us afterwards.
	 */
	public static function force_price_on_save( $product ): void {
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		self::forget();

		if ( ! self::is_charity_product( (int) $product->get_id() ) ) {
			return;
		}

		$price = (string) self::unit_price();
		$product->set_regular_price( $price );
		$product->set_sale_price( '' );
		$product->set_price( $price );
	}

	/**
	 * Same, for quick edit and bulk edit — those fire after $product->save(),
	 * so the corrected price needs writing back explicitly.
	 */
	public static function force_price_after_save( $product ): void {
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		self::force_price_on_save( $product );

		if ( self::is_charity_product( (int) $product->get_id() ) ) {
			$product->save();
		}
	}

	/**
	 * Note + read-only treatment on the product editor's pricing fields.
	 */
	public static function render_price_lock(): void {
		global $thepostid, $post;

		$product_id = (int) ( $thepostid ? $thepostid : ( isset( $post->ID ) ? $post->ID : 0 ) );
		if ( ! $product_id || ! self::is_charity_product( $product_id ) ) {
			return;
		}

		$credits = self::CREDITS_PER_UNIT;
		$price   = self::unit_price();
		?>
		<p class="form-field ecs-charity-price-lock" style="background:#fff8e5;border-left:4px solid #dba617;padding:10px 12px;margin:8px 0;">
			<?php
			printf(
				/* translators: 1: number of credits, 2: euro amount */
				esc_html( _n(
					'Locked to %1$d credit (%2$s). Charity products are always worth one credit so any remainder can be donated exactly — edits here are reverted on save.',
					'Locked to %1$d credits (%2$s). Charity products are always worth one credit so any remainder can be donated exactly — edits here are reverted on save.',
					$credits,
					'employer-credit-shop'
				) ),
				(int) $credits,
				// Formatted by hand: wc_price() output is rewritten into credits
				// by ECS_Token_Display, which would make this note circular.
				esc_html( get_woocommerce_currency_symbol() . number_format_i18n( $price, 4 ) )
			);
			?>
		</p>
		<script>
			( function () {
				var ids = [ '_regular_price', '_sale_price' ];
				ids.forEach( function ( id ) {
					var el = document.getElementById( id );
					if ( el ) {
						el.readOnly = true;
						el.style.background = '#f0f0f1';
						el.style.color = '#787c82';
					}
				} );
			}() );
		</script>
		<?php
	}
}
