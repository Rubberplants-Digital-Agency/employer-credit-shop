<?php
/**
 * Colour palette helper.
 *
 * Derives the shop's amber-family shades from a single primary hex via HSL
 * lightness shifts, so any brand colour produces a coherent set of shades plus
 * rgba triplets. The lightness deltas are calibrated so the legacy default
 * #d78e00 reproduces (visually) the original hand-picked palette.
 */

defined( 'ABSPATH' ) || exit;

class ECS_Color {

	/** Legacy default primary, used when no colour is set or parsing fails. */
	const DEFAULT_PRIMARY = '#d78e00';

	/** Brand accent used in emails before the per-shop primary colour landed. */
	const LEGACY_EMAIL_PRIMARY = '#4338ca';
	const LEGACY_EMAIL_PALE    = '#eef2ff';

	/**
	 * Build the email palette for a shop: the primary accent + a pale tint
	 * for soft-fill blocks (credit-balance box, charity pill background, etc).
	 * Used by transactional emails so each shop's brand colour carries through
	 * to the inbox. Falls back to the legacy purple/pale when no per-shop
	 * primary is set.
	 *
	 * @return array{primary:string, pale:string}
	 */
	public static function email_palette( int $shop_id ): array {
		$hex = sanitize_hex_color( (string) get_field( 'ecs_primary_color', $shop_id ) );
		if ( ! $hex ) {
			return array(
				'primary' => self::LEGACY_EMAIL_PRIMARY,
				'pale'    => self::LEGACY_EMAIL_PALE,
			);
		}
		$palette = self::palette( $hex );
		return array(
			'primary' => $palette['amber'],
			'pale'    => $palette['pale'],
		);
	}

	/**
	 * Build the CSS-variable palette for a primary colour.
	 *
	 * @param string $hex Primary colour, e.g. "#d78e00" or "#d80".
	 * @return array{amber:string,dark:string,deep:string,light:string,pale:string,rgb:string,pale_rgb:string}
	 *               Hex strings (with leading #) plus "r, g, b" triplets for rgba().
	 */
	public static function palette( string $hex ): array {
		$rgb = self::hex_to_rgb( $hex );

		// Preserve the original hand-tuned palette exactly for the default colour
		// (and any unparseable value). Existing shops have no custom colour set, so
		// this keeps their storefront byte-identical after the upgrade — only a
		// deliberately chosen custom colour uses the derived shades below.
		if ( null === $rgb || self::DEFAULT_PRIMARY === self::rgb_to_hex( $rgb ) ) {
			return self::default_palette();
		}

		list( $h, $s, $l ) = self::rgb_to_hsl( $rgb[0], $rgb[1], $rgb[2] );

		$dark  = self::hsl_to_rgb( $h, $s, self::clamp_l( $l - 6 ) );
		$deep  = self::hsl_to_rgb( $h, $s, self::clamp_l( $l - 12 ) );
		$light = self::hsl_to_rgb( $h, $s, self::clamp_l( $l + 10 ) );
		$pale  = self::hsl_to_rgb( $h, $s, 91.0 );

		return array(
			'amber'    => self::rgb_to_hex( $rgb ),
			'dark'     => self::rgb_to_hex( $dark ),
			'deep'     => self::rgb_to_hex( $deep ),
			'light'    => self::rgb_to_hex( $light ),
			'pale'     => self::rgb_to_hex( $pale ),
			'rgb'      => $rgb[0] . ', ' . $rgb[1] . ', ' . $rgb[2],
			'pale_rgb' => $pale[0] . ', ' . $pale[1] . ', ' . $pale[2],
		);
	}

	/**
	 * The original hand-picked amber palette, used verbatim for the default colour.
	 */
	private static function default_palette(): array {
		return array(
			'amber'    => '#d78e00',
			'dark'     => '#b87700',
			'deep'     => '#9a6400',
			'light'    => '#f0a91a',
			'pale'     => '#fdf0d5',
			'rgb'      => '215, 142, 0',
			'pale_rgb' => '253, 240, 213',
		);
	}

	/* --------------------------------------------------------
	 * Conversions
	 * ------------------------------------------------------ */

	private static function clamp_l( float $l ): float {
		return max( 0.0, min( 100.0, $l ) );
	}

	/**
	 * "#rgb" / "#rrggbb" → array(r, g, b) in 0-255, or null when unparseable.
	 */
	private static function hex_to_rgb( string $hex ): ?array {
		$hex = ltrim( trim( $hex ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return null;
		}
		return array(
			(int) hexdec( substr( $hex, 0, 2 ) ),
			(int) hexdec( substr( $hex, 2, 2 ) ),
			(int) hexdec( substr( $hex, 4, 2 ) ),
		);
	}

	/**
	 * array(r, g, b) → "#rrggbb".
	 */
	private static function rgb_to_hex( array $rgb ): string {
		return sprintf(
			'#%02x%02x%02x',
			max( 0, min( 255, (int) round( $rgb[0] ) ) ),
			max( 0, min( 255, (int) round( $rgb[1] ) ) ),
			max( 0, min( 255, (int) round( $rgb[2] ) ) )
		);
	}

	/**
	 * r, g, b (0-255) → array(h 0-360, s 0-100, l 0-100).
	 */
	private static function rgb_to_hsl( int $r, int $g, int $b ): array {
		$r /= 255;
		$g /= 255;
		$b /= 255;

		$max = max( $r, $g, $b );
		$min = min( $r, $g, $b );
		$l   = ( $max + $min ) / 2;
		$d   = $max - $min;

		if ( 0.0 === $d ) {
			return array( 0.0, 0.0, $l * 100 );
		}

		$s = $d / ( 1 - abs( 2 * $l - 1 ) );

		if ( $max === $r ) {
			$h = fmod( ( $g - $b ) / $d, 6 );
		} elseif ( $max === $g ) {
			$h = ( ( $b - $r ) / $d ) + 2;
		} else {
			$h = ( ( $r - $g ) / $d ) + 4;
		}
		$h *= 60;
		if ( $h < 0 ) {
			$h += 360;
		}

		return array( $h, $s * 100, $l * 100 );
	}

	/**
	 * h (0-360), s (0-100), l (0-100) → array(r, g, b) in 0-255.
	 */
	private static function hsl_to_rgb( float $h, float $s, float $l ): array {
		$s /= 100;
		$l /= 100;

		$c = ( 1 - abs( 2 * $l - 1 ) ) * $s;
		$x = $c * ( 1 - abs( fmod( $h / 60, 2 ) - 1 ) );
		$m = $l - $c / 2;

		if ( $h < 60 ) {
			$rp = $c;
			$gp = $x;
			$bp = 0;
		} elseif ( $h < 120 ) {
			$rp = $x;
			$gp = $c;
			$bp = 0;
		} elseif ( $h < 180 ) {
			$rp = 0;
			$gp = $c;
			$bp = $x;
		} elseif ( $h < 240 ) {
			$rp = 0;
			$gp = $x;
			$bp = $c;
		} elseif ( $h < 300 ) {
			$rp = $x;
			$gp = 0;
			$bp = $c;
		} else {
			$rp = $c;
			$gp = 0;
			$bp = $x;
		}

		return array(
			(int) round( ( $rp + $m ) * 255 ),
			(int) round( ( $gp + $m ) * 255 ),
			(int) round( ( $bp + $m ) * 255 ),
		);
	}
}
