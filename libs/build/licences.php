<?php
/**
 * Licence texts for the bundled libraries.
 *
 * The libraries in vendor-prefixed/ are distributed with the plugin, and their
 * licences ask for their texts to travel with them. Loaded by fix-strauss.php;
 * defines functions only.
 */

declare( strict_types=1 );

// A build script, run by Composer or by hand. Never from a web request.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/** Names of the licence files a package keeps in its root folder. */
const ECS_LICENCE_FILE_PATTERN = '/^(licen[cs]e|copying)/i';

/**
 * Copies every bundled package's licence texts into vendor-prefixed/,
 * replacing what an earlier build left there.
 *
 * Per package: the licence files from the root of vendor/<package>/; the
 * GPLv3 text when the package is LGPL-3.0, which asks for both; and the DejaVu
 * font licence beside any DejaVu fonts it bundles.
 *
 * @param string $libs_dir  The libs/ folder.
 * @param string $texts_dir Folder with GPL-3.0.txt and DejaVu-LICENSE, the
 *                          texts packages need but do not ship.
 * @return string[] The files written, relative to vendor-prefixed/.
 * @throws RuntimeException When a licence text is missing or cannot be copied.
 */
function ecs_copy_licences( string $libs_dir, string $texts_dir ): array {
	$written  = array();
	$licences = ecs_package_licences( $libs_dir );
	foreach ( ecs_bundled_packages( $libs_dir ) as $package ) {
		if ( ! isset( $licences[ $package ] ) ) {
			throw new RuntimeException( "{$package} is not in composer.lock, so its licence is unknown." );
		}

		$src_dir  = "{$libs_dir}/vendor/{$package}";
		$dest_dir = "{$libs_dir}/vendor-prefixed/{$package}";
		if ( ! is_dir( $src_dir ) ) {
			throw new RuntimeException( "{$package} is not installed in vendor/{$package}/, so its licence files cannot be copied." );
		}
		$sources = ecs_licence_files( $src_dir );
		if ( array() === $sources ) {
			throw new RuntimeException( "{$package} has no licence file in vendor/{$package}/." );
		}

		// Start from a clean slate, so a licence file upstream renamed or
		// dropped, or a font licence left behind by moved fonts, goes.
		$old = array();
		if ( is_dir( $dest_dir ) ) {
			$old = array_merge( ecs_licence_files( $dest_dir ), ecs_find_files( $dest_dir, '/^LICENSE\.DejaVu$/' ) );
		}
		foreach ( array_unique( $old ) as $file ) {
			if ( ! @unlink( "{$dest_dir}/{$file}" ) ) {
				throw new RuntimeException( "Could not remove the old vendor-prefixed/{$package}/{$file}." );
			}
		}

		foreach ( $sources as $file ) {
			$written[] = ecs_copy_licence_file( "{$src_dir}/{$file}", $libs_dir, "{$package}/{$file}" );
		}

		// The LGPLv3 is a set of additional permissions on top of the GPLv3
		// and asks for a copy of both.
		if ( preg_grep( '/^LGPL-3\.0/', $licences[ $package ] ) ) {
			$written[] = ecs_copy_licence_file( "{$texts_dir}/GPL-3.0.txt", $libs_dir, "{$package}/LICENSE.GPL-3.0" );
		}

		// Dompdf bundles the DejaVu fonts, whose licence asks to go with them,
		// but does not ship that licence.
		$font_dirs = array();
		foreach ( ecs_find_files( $dest_dir, '/^DejaVu.*\.ttf$/i' ) as $font ) {
			$font_dirs[] = '.' === dirname( $font ) ? '' : dirname( $font ) . '/';
		}
		foreach ( array_unique( $font_dirs ) as $dir ) {
			$written[] = ecs_copy_licence_file( "{$texts_dir}/DejaVu-LICENSE", $libs_dir, "{$package}/{$dir}LICENSE.DejaVu" );
		}
	}
	return $written;
}

/**
 * The licence files in the root of $dir.
 *
 * @return string[] File names.
 */
function ecs_licence_files( string $dir ): array {
	$files = array();
	foreach ( (array) scandir( $dir ) as $file ) {
		if ( is_file( "{$dir}/{$file}" ) && preg_match( ECS_LICENCE_FILE_PATTERN, (string) $file ) ) {
			$files[] = (string) $file;
		}
	}
	return $files;
}

/**
 * Copies one licence text to vendor-prefixed/$dest, replacing what is there.
 *
 * @return string $dest
 * @throws RuntimeException When the copy fails.
 */
function ecs_copy_licence_file( string $src, string $libs_dir, string $dest ): string {
	if ( ! is_file( $src ) || ! @copy( $src, "{$libs_dir}/vendor-prefixed/{$dest}" ) ) {
		throw new RuntimeException( "Could not copy {$src} to vendor-prefixed/{$dest}." );
	}
	return $dest;
}

/**
 * The files anywhere under $root whose name matches $pattern.
 *
 * @return string[] Paths relative to $root, with forward slashes.
 */
function ecs_find_files( string $root, string $pattern ): array {
	if ( ! is_dir( $root ) ) {
		return array();
	}
	$root  = str_replace( '\\', '/', $root );
	$found = array();
	$files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $file ) {
		if ( $file->isFile() && preg_match( $pattern, $file->getFilename() ) ) {
			$found[] = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) + 1 );
		}
	}
	sort( $found );
	return $found;
}

/**
 * Each locked package's SPDX licence ids, from composer.lock.
 *
 * @return array<string, string[]> Package name => licence ids.
 * @throws RuntimeException When composer.lock cannot be read.
 */
function ecs_package_licences( string $libs_dir ): array {
	$lock = ecs_read_json( "{$libs_dir}/composer.lock" );
	if ( ! isset( $lock['packages'] ) || ! is_array( $lock['packages'] ) ) {
		throw new RuntimeException( 'composer.lock has no packages list.' );
	}
	$licences = array();
	foreach ( $lock['packages'] as $package ) {
		$licences[ $package['name'] ] = (array) ( $package['license'] ?? array() );
	}
	return $licences;
}

/**
 * The packages that ship: those listed for Strauss in composer.json, plus any
 * other package folder found in vendor-prefixed/.
 *
 * @return string[] Package names, like dompdf/dompdf.
 * @throws RuntimeException When composer.json has no Strauss package list.
 */
function ecs_bundled_packages( string $libs_dir ): array {
	$composer = ecs_read_json( "{$libs_dir}/composer.json" );
	$listed   = $composer['extra']['strauss']['packages'] ?? null;
	if ( ! is_array( $listed ) || array() === $listed ) {
		throw new RuntimeException( 'composer.json lists no packages under extra.strauss.packages.' );
	}
	$present = array();
	foreach ( glob( "{$libs_dir}/vendor-prefixed/*/*", GLOB_ONLYDIR ) ?: array() as $dir ) {
		$present[] = basename( dirname( $dir ) ) . '/' . basename( $dir );
	}
	$packages = array_values( array_unique( array_merge( $listed, $present ) ) );
	sort( $packages );
	return $packages;
}

/**
 * Decodes a JSON file.
 *
 * @throws RuntimeException When the file is missing or not valid JSON.
 */
function ecs_read_json( string $path ): array {
	$json = is_file( $path ) ? file_get_contents( $path ) : false;
	$data = false === $json ? null : json_decode( $json, true );
	if ( ! is_array( $data ) ) {
		throw new RuntimeException( "Could not read {$path} as JSON." );
	}
	return $data;
}
