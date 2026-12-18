<?php
/**
 * Build the prefixed vendor tree for distribution.
 *
 * Runs Strauss (downloading the PHAR on first use) and then a small post-fix
 * step that backfills version-specific files Strauss misses. Wired into
 * composer's post-install/post-update hooks.
 *
 * We use the Strauss PHAR rather than `brianhenryie/strauss` as a Composer
 * dependency because that pulls in `composer/composer`, whose autoload is
 * stripped by composer.phar at install time — leaving Strauss unable to find
 * Composer\Factory at runtime.
 */

declare( strict_types=1 );

// A build script, run by Composer or by hand. Never from a web request.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$build_dir   = __DIR__;
$libs_dir    = dirname( $build_dir );
$phar_path   = $build_dir . '/strauss.phar';
$phar_url    = 'https://github.com/BrianHenryIE/strauss/releases/download/0.21.1/strauss.phar';
// SHA-256 of the 0.21.1 release asset. Change it together with $phar_url.
$phar_sha256 = '2d1ef2ad24ae64bc8e98004a52434857f752acde3a29ea7b9c2fe327823f66e8';

if ( ! is_file( $phar_path ) ) {
	echo "[build] downloading Strauss PHAR from {$phar_url}\n";
	$bytes = @file_get_contents( $phar_url );
	if ( false === $bytes || strlen( $bytes ) < 100000 ) {
		fwrite( STDERR, "[build] failed to download Strauss PHAR.\n" );
		exit( 1 );
	}
	if ( ! hash_equals( $phar_sha256, hash( 'sha256', $bytes ) ) ) {
		fwrite( STDERR, "[build] the downloaded Strauss PHAR does not match its pinned SHA-256; not running it.\n" );
		exit( 1 );
	}
	file_put_contents( $phar_path, $bytes );
}

// A PHAR left over from an earlier build must match too.
if ( ! hash_equals( $phar_sha256, (string) hash_file( 'sha256', $phar_path ) ) ) {
	fwrite( STDERR, "[build] {$phar_path} does not match its pinned SHA-256. Delete it so it is downloaded again.\n" );
	exit( 1 );
}

chdir( $libs_dir );

// Strauss pulls in league/flysystem → mime-type-detection, which instantiates
// PHP's finfo class at boot. If fileinfo is not enabled in the active php.ini
// (common on bare Windows PHP installs), pass it via -d so the subprocess can
// boot Strauss. Probe the *bare* PHP binary rather than the current process,
// since the parent may have been launched with its own -d override.
$probe        = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( "echo extension_loaded('fileinfo')?1:0;" );
$bare_has_fi  = trim( (string) shell_exec( $probe ) ) === '1';
$ext_flag     = $bare_has_fi ? '' : ' -d ' . escapeshellarg( 'extension=fileinfo' );

$strauss_cmd  = escapeshellarg( PHP_BINARY ) . $ext_flag . ' ' . escapeshellarg( $phar_path );
$strauss_exit = 0;
passthru( $strauss_cmd, $strauss_exit );
if ( 0 !== $strauss_exit ) {
	fwrite( STDERR, "[build] strauss failed (exit {$strauss_exit}).\n" );
	exit( $strauss_exit );
}

$fix_cmd  = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $build_dir . '/fix-strauss.php' );
$fix_exit = 0;
passthru( $fix_cmd, $fix_exit );
exit( $fix_exit );
