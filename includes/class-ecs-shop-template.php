<?php
/**
 * Template loader — serves custom template for shop single pages.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Shop_Template {

	public function __construct() {
		add_filter( 'template_include', array( $this, 'load_template' ) );
	}

	/**
	 * Use the theme's single-shop.php if it exists, otherwise fall back to the plugin template.
	 */
	public function load_template( string $template ): string {
		if ( ! is_singular( 'shop' ) ) {
			return $template;
		}

		// Check active theme first.
		$theme_template = locate_template( 'single-shop.php' );
		if ( $theme_template ) {
			return $theme_template;
		}

		// Fall back to plugin template.
		$plugin_template = ECS_PLUGIN_DIR . 'templates/single-shop.php';
		if ( file_exists( $plugin_template ) ) {
			return $plugin_template;
		}

		return $template;
	}
}

new ECS_Shop_Template();
