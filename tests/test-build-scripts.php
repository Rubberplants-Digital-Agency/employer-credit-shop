<?php
/**
 * The build scripts in libs/build/ only run from the command line.
 * Run: php tests/test-build-scripts.php
 *
 * Each script is copied to a temporary folder and run there by php-cgi, a
 * web server SAPI. open_basedir keeps it inside that folder and URL fopen and
 * the process functions are off, so a script without the guard cannot reach
 * the network or the repository; it just prints what it got up to. Without
 * php-cgi next to this PHP, the scripts are checked for the guard instead.
 */

require __DIR__ . '/bootstrap.php';

$build_dir = ECS_PLUGIN_DIR . 'libs/build';
$scripts   = array( 'build.php', 'fix-strauss.php', 'licences.php' );

function remove_sandbox( string $dir ): void {
	foreach ( glob( $dir . '/*' ) ?: array() as $file ) {
		unlink( $file );
	}
	rmdir( $dir );
}

/** The php-cgi binary beside the PHP running this test, or ''. */
function php_cgi_binary(): string {
	foreach ( array( 'php-cgi.exe', 'php-cgi' ) as $name ) {
		$path = dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . $name;
		if ( is_file( $path ) ) {
			return $path;
		}
	}
	return '';
}

/**
 * Run $script from a sandboxed copy of the build folder with php-cgi and
 * return its output. The script is required from a wrapper that prints a
 * marker afterwards, so a script that only defines functions shows too.
 */
function run_under_cgi( string $cgi, string $build_dir, string $script ): string {
	$sandbox = sys_get_temp_dir() . '/ecs-build-' . bin2hex( random_bytes( 4 ) );
	mkdir( $sandbox );
	foreach ( glob( $build_dir . '/*.php' ) ?: array() as $file ) {
		copy( $file, $sandbox . '/' . basename( $file ) );
	}
	file_put_contents( $sandbox . '/run.php', "<?php require __DIR__ . '/{$script}'; echo 'ran past the guard';" );

	$command = implode( ' ', array(
		escapeshellarg( $cgi ),
		'-n -q',
		'-d ' . escapeshellarg( 'open_basedir=' . $sandbox ),
		'-d allow_url_fopen=0',
		'-d ' . escapeshellarg( 'disable_functions=shell_exec,passthru,exec,system,proc_open,popen' ),
		escapeshellarg( $sandbox . '/run.php' ),
	) );
	$output = (string) shell_exec( $command . ' 2>&1' );
	remove_sandbox( $sandbox );
	return trim( $output );
}

$cgi = php_cgi_binary();

foreach ( $scripts as $script ) {
	if ( $cgi ) {
		$output = run_under_cgi( $cgi, $build_dir, $script );
		check( "$script does nothing when run by a web server", '' === $output, substr( $output, 0, 300 ) );
		continue;
	}
	echo "php-cgi not found beside PHP; checking $script for the guard instead\n";
	$source = (string) file_get_contents( "$build_dir/$script" );
	check( "$script refuses to run outside the command line", 1 === preg_match( "/if \\( 'cli' !== PHP_SAPI \\) \\{\\s*exit;/", $source ) );
}

finish();
