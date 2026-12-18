<?php
/**
 * Run: php tests/test-licences.php
 *
 * The build copies each bundled library's licence texts into vendor-prefixed/.
 * Each case builds a small libs/ tree in a temporary folder and runs the copy
 * against it.
 */

require __DIR__ . '/bootstrap.php';
require ECS_PLUGIN_DIR . 'libs/build/licences.php';

/**
 * A libs/ tree: composer.json listing $packages for Strauss, composer.lock
 * with each package's licence ids, vendor/<package>/ holding $files and an
 * empty vendor-prefixed/<package>/. Also a folder of extra licence texts.
 *
 * @param array<string, array{licence: string[], files: array<string, string>}> $packages
 */
function make_libs( array $packages ): array {
	$root = sys_get_temp_dir() . '/ecs-licences-' . bin2hex( random_bytes( 4 ) );
	$libs = $root . '/libs';
	register_shutdown_function( 'remove_tree', $root );
	$lock = array();
	foreach ( $packages as $name => $package ) {
		$lock[] = array( 'name' => $name, 'license' => $package['licence'] );
		foreach ( $package['files'] as $file => $contents ) {
			write_file( "{$libs}/vendor/{$name}/{$file}", $contents );
		}
		mkdir( "{$libs}/vendor-prefixed/{$name}", 0777, true );
	}
	write_file( "{$libs}/composer.json", json_encode( array( 'extra' => array( 'strauss' => array( 'packages' => array_keys( $packages ) ) ) ) ) );
	write_file( "{$libs}/composer.lock", json_encode( array( 'packages' => $lock ) ) );
	write_file( "{$root}/texts/GPL-3.0.txt", 'GPLv3 text' );
	write_file( "{$root}/texts/DejaVu-LICENSE", 'DejaVu licence text' );
	return array( $libs, "{$root}/texts" );
}

function write_file( string $path, string $contents ): void {
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0777, true );
	}
	file_put_contents( $path, $contents );
}

/** Runs the copy and returns the exception message, or '' when it succeeded. */
function copy_error( string $libs, string $texts ): string {
	try {
		ecs_copy_licences( $libs, $texts );
		return '';
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
}

function remove_tree( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) {
		$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
	}
	rmdir( $dir );
}

// str_contains() needs PHP 8; the plugin supports PHP 7.4.
function contains( string $haystack, string $needle ): bool {
	return false !== strpos( $haystack, $needle );
}

function read_file( string $path ): string {
	return is_file( $path ) ? (string) file_get_contents( $path ) : '(missing)';
}

// A listed package's licence file lands next to its prefixed code.
list( $libs, $texts ) = make_libs( array(
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE' => 'MIT text', 'README.md' => 'readme' ) ),
) );
$error = copy_error( $libs, $texts );
check( 'copying a package with a licence file succeeds', '' === $error, $error );
check( 'the licence file is copied into vendor-prefixed', 'MIT text' === read_file( "{$libs}/vendor-prefixed/acme/widgets/LICENSE" ) );
check( 'other files are not copied', ! is_file( "{$libs}/vendor-prefixed/acme/widgets/README.md" ) );

// A newly listed package without a licence file stops the build.
list( $libs, $texts ) = make_libs( array(
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE' => 'MIT text' ) ),
	'acme/gadgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'README.md' => 'readme' ) ),
) );
$error = copy_error( $libs, $texts );
check( 'a package without a licence file fails the copy', contains( $error, 'acme/gadgets' ), $error ?: '(no error)' );

// A rebuild replaces a licence file copied by an earlier build.
list( $libs, $texts ) = make_libs( array(
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE' => 'MIT text, 2026' ) ),
) );
write_file( "{$libs}/vendor-prefixed/acme/widgets/LICENSE", 'MIT text, 2019' );
copy_error( $libs, $texts );
check( 'a rebuild refreshes an earlier licence copy', 'MIT text, 2026' === read_file( "{$libs}/vendor-prefixed/acme/widgets/LICENSE" ) );

// When upstream renames its licence file, the old copy does not linger.
list( $libs, $texts ) = make_libs( array(
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE.md' => 'MIT text' ) ),
) );
write_file( "{$libs}/vendor-prefixed/acme/widgets/LICENSE.txt", 'old MIT text' );
copy_error( $libs, $texts );
check( 'a rebuild removes a licence file upstream no longer ships', ! is_file( "{$libs}/vendor-prefixed/acme/widgets/LICENSE.txt" ) );
check( 'a rebuild copies the renamed licence file', 'MIT text' === read_file( "{$libs}/vendor-prefixed/acme/widgets/LICENSE.md" ) );

// A listed package that Composer has not installed cannot supply its licence.
list( $libs, $texts ) = make_libs( array(
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE' => 'MIT text' ) ),
) );
rename( "{$libs}/vendor/acme/widgets", "{$libs}/vendor/acme/widgets-gone" );
$error = copy_error( $libs, $texts );
check( 'a package missing from vendor/ fails the copy', contains( $error, 'not installed' ), $error ?: '(no error)' );

// A copy that cannot be written (here a folder is in the way) stops the build.
list( $libs, $texts ) = make_libs( array(
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE' => 'MIT text' ) ),
) );
mkdir( "{$libs}/vendor-prefixed/acme/widgets/LICENSE" );
$error = copy_error( $libs, $texts );
check( 'a failed copy fails the build', contains( $error, 'acme/widgets/LICENSE' ), $error ?: '(no error)' );

// The LGPLv3 builds on the GPLv3 and asks for both texts, so an LGPL-3.0
// package (whatever the -only/-or-later suffix) gets the GPLv3 text as well.
// LGPL-2.1 is self-contained.
list( $libs, $texts ) = make_libs( array(
	'acme/svg'   => array( 'licence' => array( 'LGPL-3.0-or-later' ), 'files' => array( 'LICENSE' => 'LGPLv3 text' ) ),
	'acme/fonts' => array( 'licence' => array( 'LGPL-2.1' ), 'files' => array( 'LICENSE' => 'LGPLv2.1 text' ) ),
) );
$error = copy_error( $libs, $texts );
check( 'copying an LGPL-3.0 package succeeds', '' === $error, $error );
check( 'an LGPL-3.0 package keeps its own licence', 'LGPLv3 text' === read_file( "{$libs}/vendor-prefixed/acme/svg/LICENSE" ) );
check( 'an LGPL-3.0 package also gets the GPLv3 text', 'GPLv3 text' === read_file( "{$libs}/vendor-prefixed/acme/svg/LICENSE.GPL-3.0" ) );
check( 'an LGPL-2.1 package does not get the GPLv3 text', ! is_file( "{$libs}/vendor-prefixed/acme/fonts/LICENSE.GPL-3.0" ) );

// Without the GPLv3 text to hand, an LGPL-3.0 package cannot ship complete.
list( $libs, $texts ) = make_libs( array(
	'acme/svg' => array( 'licence' => array( 'LGPL-3.0-only' ), 'files' => array( 'LICENSE' => 'LGPLv3 text' ) ),
) );
unlink( "{$texts}/GPL-3.0.txt" );
$error = copy_error( $libs, $texts );
check( 'a missing GPLv3 text fails the copy', contains( $error, 'GPL-3.0' ), $error ?: '(no error)' );

// Bundled DejaVu fonts get the DejaVu font licence in the folder they ship in.
list( $libs, $texts ) = make_libs( array(
	'acme/pdf'     => array( 'licence' => array( 'LGPL-2.1' ), 'files' => array( 'LICENSE.LGPL' => 'LGPLv2.1 text' ) ),
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE' => 'MIT text' ) ),
) );
write_file( "{$libs}/vendor-prefixed/acme/pdf/lib/fonts/DejaVuSans.ttf", 'font' );
write_file( "{$libs}/vendor-prefixed/acme/pdf/lib/fonts/Helvetica.afm", 'metrics' );
$error = copy_error( $libs, $texts );
check( 'copying a package with DejaVu fonts succeeds', '' === $error, $error );
check( 'DejaVu fonts get the DejaVu licence beside them', 'DejaVu licence text' === read_file( "{$libs}/vendor-prefixed/acme/pdf/lib/fonts/LICENSE.DejaVu" ) );
check( 'a package without DejaVu fonts does not get the DejaVu licence', array() === glob( "{$libs}/vendor-prefixed/acme/widgets/{,*/,*/*/}LICENSE.DejaVu", GLOB_BRACE ) );

// When the DejaVu fonts move, the licence moves with them.
rename( "{$libs}/vendor-prefixed/acme/pdf/lib/fonts", "{$libs}/vendor-prefixed/acme/pdf/fonts" );
unlink( "{$libs}/vendor-prefixed/acme/pdf/fonts/LICENSE.DejaVu" );
write_file( "{$libs}/vendor-prefixed/acme/pdf/lib/fonts/LICENSE.DejaVu", 'DejaVu licence text' );
copy_error( $libs, $texts );
check( 'a rebuild removes a DejaVu licence the fonts left behind', ! is_file( "{$libs}/vendor-prefixed/acme/pdf/lib/fonts/LICENSE.DejaVu" ) );
check( 'a rebuild puts the DejaVu licence beside the moved fonts', 'DejaVu licence text' === read_file( "{$libs}/vendor-prefixed/acme/pdf/fonts/LICENSE.DejaVu" ) );

// A package that ends up in vendor-prefixed/ without being listed for Strauss
// (say, a dependency it pulled in) ships too, so it needs its licence as well.
list( $libs, $texts ) = make_libs( array(
	'acme/widgets' => array( 'licence' => array( 'MIT' ), 'files' => array( 'LICENSE' => 'MIT text' ) ),
	'acme/helper'  => array( 'licence' => array( 'MIT' ), 'files' => array( 'COPYING' => 'helper MIT text' ) ),
) );
write_file( "{$libs}/composer.json", json_encode( array( 'extra' => array( 'strauss' => array( 'packages' => array( 'acme/widgets' ) ) ) ) ) );
$error = copy_error( $libs, $texts );
check( 'copying an unlisted bundled package succeeds', '' === $error, $error );
check( 'an unlisted bundled package gets its licence', 'helper MIT text' === read_file( "{$libs}/vendor-prefixed/acme/helper/COPYING" ) );

finish();
