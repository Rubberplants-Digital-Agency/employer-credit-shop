<?php
/**
 * Shop layout — branded header on all shop session pages,
 * body class injection, and theme header/footer hiding.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Shop_Layout {

	const FAQ_BLOCK_ID = 'lightbox-veelgestelde-vragen';

	public function __construct() {
		// Add body class for all shop session pages.
		add_filter( 'body_class', array( $this, 'add_body_class' ) );

		// Render branded header on non-shop pages (product, checkout, order-received).
		// On single-shop pages the header is rendered by the template itself.
		add_action( 'wp_body_open', array( $this, 'render_session_header' ), 1 );

		// FAQ lightbox markup + inline open/close JS — renders once per request
		// on any page that shows the branded header (session header or single shop).
		add_action( 'wp_footer', array( $this, 'render_faq_modal' ), 5 );

		// Enqueue shop frontend CSS/JS on session pages beyond the shop page.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_session_assets' ) );

		// Inject the per-shop colour palette as :root CSS variables. Priority 99
		// prints it after the enqueued stylesheets so it wins the cascade.
		add_action( 'wp_head', array( $this, 'inject_color_vars' ), 99 );

		// Rename WC's "Billing details" / "Billing address" on checkout + order-received
		// for credit shoppers on Dutch locales.
		add_action( 'wp', array( $this, 'maybe_relabel_billing' ) );
	}

	/* --------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------ */

	/**
	 * Check if the current page is part of a credit shop session.
	 *
	 * "In a session" means: logged in as a credit shopper holding an invite
	 * that covers this request, AND the current request resolves to a shop
	 * context (a shop page, a credit-shop order, or a cart pinned to a shop).
	 *
	 * Normally the invite must be 'active'. Order pages are the exception —
	 * see is_order_page() below.
	 */
	public static function is_shop_session(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		// Admins preview shops without being "in a session".
		if ( current_user_can( 'manage_options' ) ) {
			return false;
		}

		$shop_id = ECS_Shop_Context::current();
		if ( null === $shop_id ) {
			return false;
		}

		if ( ECS_Auth::user_has_any_active_invite() ) {
			return true;
		}

		// On order pages the shopper's invite is already 'completed' —
		// ECS_Payment_Gateway::process_payment() flips it before returning the
		// redirect to the thank-you page — so the active-invite test above
		// fails on the shopper's own order. Without this branch the whole
		// order-received treatment (hero, close note, order-received.css, the
		// branded header, the billing relabel) silently drops off. Accept the
		// completed invite that produced this order; get_invite_for_shop()
		// matches on the current user, so it can't leak another shopper's shop.
		if ( self::is_order_page() ) {
			return null !== ECS_Auth::get_invite_for_shop( $shop_id );
		}

		return false;
	}

	/**
	 * True on the order-received (thank-you) and My Account view-order screens,
	 * the two places where a 'completed' invite is the expected state.
	 */
	private static function is_order_page(): bool {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return true;
		}
		if ( function_exists( 'is_view_order_page' ) && is_view_order_page() ) {
			return true;
		}

		return false;
	}

	/**
	 * Check if we're on a page that should show the branded header
	 * (but is NOT the single-shop template, which renders its own header).
	 */
	private static function needs_session_header(): bool {
		if ( ! self::is_shop_session() ) {
			return false;
		}

		// single-shop has its own header in the template.
		if ( is_singular( 'shop' ) ) {
			return false;
		}

		// Show on product pages, checkout, and order-received.
		if ( is_product() || is_checkout() || is_order_received_page() ) {
			return true;
		}

		return false;
	}

	/**
	 * Render an inline notice when the shopper is viewing Shop B's landing
	 * page while their cart is pinned to another shop. Tells them what's in
	 * the cart, from where, and offers an "Empty cart" button so they can
	 * switch shops without navigating to /cart/ manually.
	 */
	public static function render_cross_shop_cart_notice( int $viewed_shop_id ): void {
		$pinned = ECS_Security::pinned_cart_shop();
		if ( ! $pinned || $pinned === $viewed_shop_id ) {
			return;
		}
		if ( ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}

		$pinned_name = get_field( 'ecs_employer_name', $pinned ) ?: get_the_title( $pinned );
		$viewed_name = get_field( 'ecs_employer_name', $viewed_shop_id ) ?: get_the_title( $viewed_shop_id );
		$cart_tokens = Employer_Credit_Shop::cart_tokens();

		?>
		<div class="ecs-cross-shop-notice" role="alert">
			<div class="ecs-cross-shop-notice__body">
				<svg class="ecs-cross-shop-notice__icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<circle cx="12" cy="12" r="10"/>
					<line x1="12" y1="8" x2="12" y2="12"/>
					<line x1="12" y1="16" x2="12.01" y2="16"/>
				</svg>
				<div class="ecs-cross-shop-notice__text">
					<div class="ecs-cross-shop-notice__title">
						<?php
						printf(
							/* translators: 1: pinned shop name, 2: credits in cart, 3: shop being viewed */
							esc_html__( 'You have a cart from %1$s (%2$d credits). Empty it to start shopping %3$s.', 'employer-credit-shop' ),
							'<strong>' . esc_html( $pinned_name ) . '</strong>',
							(int) $cart_tokens,
							'<strong>' . esc_html( $viewed_name ) . '</strong>'
						);
						?>
					</div>
				</div>
				<button type="button" class="ecs-cross-shop-notice__btn" id="ecs-empty-cart-btn">
					<?php esc_html_e( 'Empty cart & shop here', 'employer-credit-shop' ); ?>
				</button>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the coin icon in the header's balance pill. Used inline in the
	 * single-shop template's own header and by render_session_header().
	 */
	public static function render_balance_icon(): void {
		?>
		<span class="ecs-shop-header__balance-icon"><img src="<?php echo esc_url( ECS_PLUGIN_URL . 'assets/images/coin.svg' ); ?>" width="30" height="30" alt=""></span>
		<?php
	}

	/**
	 * Render the FAQ trigger link. Used inline in the single-shop template's
	 * own header and by render_session_header() for product/checkout/order pages.
	 */
	public static function render_faq_trigger(): void {
		?>
		<button type="button"
			class="ecs-faq-trigger"
			id="ecs-faq-trigger"
			aria-haspopup="dialog"
			aria-controls="ecs-faq-modal"
			aria-expanded="false">
			<svg class="ecs-faq-trigger__icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
				<circle cx="12" cy="12" r="10"/>
				<path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/>
				<line x1="12" y1="17" x2="12.01" y2="17"/>
			</svg>
			<span class="ecs-faq-trigger__label"><?php esc_html_e( 'FAQ', 'employer-credit-shop' ); ?></span>
		</button>
		<?php
	}

	/**
	 * Render the FAQ modal once per request at footer time. Content comes from
	 * a Flatsome UX Block so the admin can edit it without touching code; the
	 * shortcode renders nothing harmful when Flatsome isn't active.
	 */
	public function render_faq_modal(): void {
		if ( ! ( self::is_shop_session() || is_singular( 'shop' ) ) ) {
			return;
		}
		?>
		<div class="ecs-faq-overlay" id="ecs-faq-overlay" aria-hidden="true"></div>
		<div class="ecs-faq-modal" id="ecs-faq-modal" role="dialog" aria-modal="true" aria-labelledby="ecs-faq-modal-title" aria-hidden="true" tabindex="-1">
			<button type="button" class="ecs-faq-modal__close" id="ecs-faq-close" aria-label="<?php esc_attr_e( 'Close', 'employer-credit-shop' ); ?>">
				<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<line x1="18" y1="6" x2="6" y2="18"/>
					<line x1="6" y1="6" x2="18" y2="18"/>
				</svg>
			</button>
			<h2 id="ecs-faq-modal-title" class="screen-reader-text"><?php esc_html_e( 'Frequently asked questions', 'employer-credit-shop' ); ?></h2>
			<div class="ecs-faq-modal__body">
				<?php echo do_shortcode( '[block id="' . esc_attr( self::FAQ_BLOCK_ID ) . '"]' ); ?>
			</div>
		</div>
		<script>
		(function () {
			var trigger = document.getElementById('ecs-faq-trigger');
			var modal   = document.getElementById('ecs-faq-modal');
			var overlay = document.getElementById('ecs-faq-overlay');
			var close   = document.getElementById('ecs-faq-close');
			if (!trigger || !modal || !overlay || !close) return;

			function open(e) {
				if (e) e.preventDefault();
				modal.classList.add('is-open');
				overlay.classList.add('is-open');
				modal.setAttribute('aria-hidden', 'false');
				overlay.setAttribute('aria-hidden', 'false');
				trigger.setAttribute('aria-expanded', 'true');
				document.body.classList.add('ecs-faq-open');
				modal.focus();
			}
			function shut(e) {
				if (e) e.preventDefault();
				modal.classList.remove('is-open');
				overlay.classList.remove('is-open');
				modal.setAttribute('aria-hidden', 'true');
				overlay.setAttribute('aria-hidden', 'true');
				trigger.setAttribute('aria-expanded', 'false');
				document.body.classList.remove('ecs-faq-open');
			}

			trigger.addEventListener('click', open);
			close.addEventListener('click', shut);
			overlay.addEventListener('click', shut);
			document.addEventListener('keydown', function (e) {
				if (e.key === 'Escape' && modal.classList.contains('is-open')) shut(e);
			});
		})();
		</script>
		<?php
	}

	/**
	 * Get the shop data for the current session.
	 *
	 * Driven by request context: header on Shop B's page renders Shop B's
	 * branding+balance regardless of which other shops the user is invited to.
	 */
	public static function get_session_shop_data(): ?array {
		$shop_id = ECS_Shop_Context::current();
		if ( ! $shop_id ) {
			return null;
		}

		$invite = ECS_Auth::get_invite_for_shop( $shop_id );

		$employer_name = get_field( 'ecs_employer_name', $shop_id ) ?: get_the_title( $shop_id );
		$logo_id       = get_field( 'ecs_employer_logo', $shop_id );
		$logo_url      = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$token_balance = $invite ? (int) $invite->token_balance : 0;

		// Only subtract the WC cart total from THIS shop's balance when the
		// cart is actually pinned to THIS shop. Otherwise the shopper is
		// viewing shop B while their cart is pinned to shop A — Shop A's cart
		// can't be spent from Shop B's balance, so the header should show
		// Shop B's balance untouched.
		$cart_shop_id      = ECS_Security::pinned_cart_shop();
		$cart_matches_page = $cart_shop_id && $cart_shop_id === (int) $shop_id;
		$cart_total_tokens = ( $cart_matches_page && WC()->cart ) ? Employer_Credit_Shop::cart_tokens() : 0;
		$remaining         = $token_balance - $cart_total_tokens;

		return array(
			'shop_id'        => (int) $shop_id,
			'shop_url'       => get_permalink( $shop_id ),
			'employer_name'  => $employer_name,
			'logo_url'       => $logo_url,
			'token_balance'  => $token_balance,
			'cart_tokens'    => $cart_total_tokens,
			'remaining'      => $remaining,
		);
	}

	/* --------------------------------------------------------
	 * Body class
	 * ------------------------------------------------------ */

	public function add_body_class( array $classes ): array {
		// Single-shop pages always use the white-label treatment (covers the
		// pre-login invite/auth-form state where is_shop_session() is false).
		if ( self::is_shop_session() || is_singular( 'shop' ) ) {
			$classes[] = 'ecs-shop-session';
		}

		return $classes;
	}

	/* --------------------------------------------------------
	 * Render branded header
	 * ------------------------------------------------------ */

	public function render_session_header(): void {
		if ( ! self::needs_session_header() ) {
			return;
		}

		$data = self::get_session_shop_data();
		if ( ! $data ) {
			return;
		}

		$hide_balance   = is_order_received_page();
		$static_balance = is_checkout() && ! is_order_received_page();

		?>
		<header class="ecs-shop-header">
			<div class="ecs-shop-header__inner">
				<a href="<?php echo esc_url( $data['shop_url'] ); ?>" class="ecs-shop-header__left">
					<?php if ( $data['logo_url'] ) : ?>
						<img src="<?php echo esc_url( $data['logo_url'] ); ?>" alt="<?php echo esc_attr( $data['employer_name'] ); ?>" class="ecs-shop-header__logo">
					<?php endif; ?>
					<span class="ecs-shop-header__company"><?php echo esc_html( $data['employer_name'] ); ?></span>
				</a>
				<div class="ecs-shop-header__actions">
					<?php self::render_faq_trigger(); ?>
					<?php if ( ! $hide_balance ) : ?>
						<div class="ecs-shop-header__balance<?php echo $static_balance ? ' ecs-shop-header__balance--static' : ''; ?>"<?php echo $static_balance ? '' : ' id="ecs-header-balance"'; ?>>
							<?php self::render_balance_icon(); ?>
							<span id="ecs-header-balance-text">
								<?php
								printf(
									esc_html__( '%1$d / %2$d credits remaining', 'employer-credit-shop' ),
									$data['remaining'],
									$data['token_balance']
								);
								?>
							</span>
						</div>
					<?php endif; ?>
				</div>
			</div>
		</header>
		<?php
	}

	/* --------------------------------------------------------
	 * Enqueue assets on session pages
	 * ------------------------------------------------------ */

	public function enqueue_session_assets(): void {
		// Pre-login single-shop views (invite/auth form) need the chrome-hide rules
		// too, so enqueue whenever we're rendering any singular shop page or
		// any downstream session page.
		$needs = is_singular( 'shop' )
			|| ( self::is_shop_session() && ( is_product() || is_checkout() || is_order_received_page() ) );

		if ( ! $needs ) {
			return;
		}

		wp_enqueue_style(
			'ecs-shop-frontend',
			ECS_PLUGIN_URL . 'assets/css/shop-frontend.css',
			array(),
			ECS_VERSION
		);
	}

	/* --------------------------------------------------------
	 * Per-shop colour palette
	 * ------------------------------------------------------ */

	/**
	 * Print the shop's brand colour (and derived shades) as :root CSS variables
	 * so the storefront themes per shop. Runs on every shop-session page,
	 * including checkout / order-received which don't load shop-frontend.css
	 * (where the default :root lives).
	 */
	public function inject_color_vars(): void {
		if ( ! ( self::is_shop_session() || is_singular( 'shop' ) ) ) {
			return;
		}

		$shop_id = ECS_Shop_Context::current();
		if ( ! $shop_id ) {
			return;
		}

		$hex = sanitize_hex_color( (string) get_field( 'ecs_primary_color', $shop_id ) );
		if ( ! $hex ) {
			$hex = ECS_Color::DEFAULT_PRIMARY;
		}

		$p = ECS_Color::palette( $hex );

		printf(
			'<style id="ecs-color-vars">:root{'
				. '--ecs-amber:%1$s;'
				. '--ecs-amber-dark:%2$s;'
				. '--ecs-amber-deep:%3$s;'
				. '--ecs-amber-light:%4$s;'
				. '--ecs-amber-pale:%5$s;'
				. '--ecs-amber-rgb:%6$s;'
				. '--ecs-amber-pale-rgb:%7$s;'
			. '}</style>' . "\n",
			esc_attr( $p['amber'] ),
			esc_attr( $p['dark'] ),
			esc_attr( $p['deep'] ),
			esc_attr( $p['light'] ),
			esc_attr( $p['pale'] ),
			esc_attr( $p['rgb'] ),
			esc_attr( $p['pale_rgb'] )
		);
	}

	/* --------------------------------------------------------
	 * WC label rename for Dutch (Billing details → Bestelgegevens)
	 * ------------------------------------------------------ */

	public function maybe_relabel_billing(): void {
		if ( ! self::is_shop_session() ) {
			return;
		}
		if ( ! is_checkout() && ! is_order_received_page() ) {
			return;
		}
		if ( 0 !== strpos( determine_locale(), 'nl' ) ) {
			return;
		}
		add_filter( 'gettext_woocommerce', array( $this, 'rename_billing_label' ), 10, 3 );
	}

	public function rename_billing_label( $translation, $text, $domain ) {
		if ( 'Billing details' === $text || 'Billing address' === $text ) {
			return 'Bestelgegevens';
		}
		return $translation;
	}
}

new ECS_Shop_Layout();
