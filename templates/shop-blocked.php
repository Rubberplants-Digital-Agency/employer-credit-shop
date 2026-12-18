<?php
/**
 * Public shop archive replacement — friendly "nothing here" message.
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>

<main class="ecs-blocked">
	<div class="ecs-blocked__card">
		<div class="ecs-blocked__icon" aria-hidden="true">
			<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><line x1="20" y1="20" x2="16.65" y2="16.65"/></svg>
		</div>
		<h1 class="ecs-blocked__title"><?php esc_html_e( 'Nothing to see here.', 'employer-credit-shop' ); ?></h1>
		<p class="ecs-blocked__text"><?php esc_html_e( "This page isn't publicly available.", 'employer-credit-shop' ); ?></p>
		<a class="ecs-blocked__btn" href="<?php echo esc_url( home_url( '/' ) ); ?>">
			<?php esc_html_e( 'Back to home', 'employer-credit-shop' ); ?>
		</a>
	</div>
</main>

<style>
	/* Flatsome still emits its shop-page-title banner from a separate hook — hide it. */
	.shop-page-title,
	.shop-page-title-section,
	.page-title-inner {
		display: none !important;
	}
	.ecs-blocked {
		max-width: 560px;
		margin: 80px auto;
		padding: 0 24px;
	}
	.ecs-blocked__card {
		background: #fff;
		border-radius: 20px;
		padding: 48px 40px;
		text-align: center;
		box-shadow: 0 8px 40px rgba(45, 45, 45, 0.06);
	}
	.ecs-blocked__icon {
		width: 72px;
		height: 72px;
		margin: 0 auto 20px;
		border-radius: 50%;
		background: #fdf0d5;
		color: #b87700;
		display: flex;
		align-items: center;
		justify-content: center;
	}
	.ecs-blocked__title {
		font-size: 1.6rem;
		font-weight: 700;
		color: #2d2d2d;
		margin: 0 0 8px;
		line-height: 1.2;
	}
	.ecs-blocked__text {
		color: #7a7a7a;
		margin: 0 0 28px;
		font-size: 0.95rem;
	}
	.ecs-blocked__btn {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		padding: 14px 28px;
		border-radius: 10px;
		background: #d78e00;
		color: #fff !important;
		font-weight: 700;
		font-size: 0.95rem;
		text-decoration: none;
		box-shadow: 0 4px 20px rgba(215, 142, 0, 0.2);
		transition: all 0.3s ease;
	}
	.ecs-blocked__btn:hover {
		background: #b87700;
		box-shadow: 0 8px 28px rgba(215, 142, 0, 0.35);
		transform: translateY(-2px);
	}
	@media (max-width: 549px) {
		.ecs-blocked { margin: 40px auto; }
		.ecs-blocked__card { padding: 32px 22px; }
	}
</style>

<?php get_footer();
