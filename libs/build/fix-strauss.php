<?php
/**
 * Post-Strauss fix for thecodingmachine/safe + cleanup of vendor/ leftovers.
 *
 * Strauss only walks files declared in each package's Composer autoload. The
 * Safe library's PHP-version-specific subdirectories (generated/8.1/, etc.)
 * are loaded at runtime via require_once from a router file, so Strauss
 * never sees them and they end up missing from the prefixed copy. Sabberworm
 * relies on Safe\class_alias() — defined only in 8.1/classobj.php — so the
 * autoload then fatals when those files are missing.
 *
 * This script:
 *   1. Copies each bundled package's licence texts into vendor-prefixed/
 *      (see licences.php), failing the build if one is missing.
 *   2. Copies generated/8.x/ from vendor/ to vendor-prefixed/, rewriting
 *      `namespace Safe;` and `use Safe\` to the prefixed equivalents.
 *   3. Removes the original (now-redundant) prefixed packages from vendor/
 *      so we do not ship two copies and so no rogue autoload can load them.
 */

declare( strict_types=1 );

// A build script, run by Composer or by hand. Never from a web request.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require __DIR__ . '/licences.php';

$root           = dirname( __DIR__ );
$src_safe_root  = $root . '/vendor/thecodingmachine/safe/generated';
$dest_safe_root = $root . '/vendor-prefixed/thecodingmachine/safe/generated';
$prefix         = 'ECS\\Vendor\\';

// No build ships without the licence texts. This runs first because it needs
// vendor/, which the last step removes.
try {
	foreach ( ecs_copy_licences( $root, __DIR__ . '/licence-texts' ) as $file ) {
		echo "[fix-strauss] copied vendor-prefixed/{$file}\n";
	}
} catch ( RuntimeException $e ) {
	fwrite( STDERR, '[fix-strauss] ' . $e->getMessage() . "\n" );
	exit( 1 );
}

if ( ! is_dir( $src_safe_root ) ) {
	fwrite( STDERR, "[fix-strauss] vendor/thecodingmachine/safe/generated not found — nothing to copy.\n" );
	exit( 0 );
}

$copied = 0;
foreach ( new DirectoryIterator( $src_safe_root ) as $entry ) {
	if ( ! $entry->isDir() || $entry->isDot() ) {
		continue;
	}
	$name = $entry->getFilename();
	// Only PHP-version subdirectories like 8.1, 8.2, etc.
	if ( ! preg_match( '/^\d+\.\d+$/', $name ) ) {
		continue;
	}

	$src_dir  = $src_safe_root . '/' . $name;
	$dest_dir = $dest_safe_root . '/' . $name;
	if ( ! is_dir( $dest_dir ) && ! mkdir( $dest_dir, 0777, true ) && ! is_dir( $dest_dir ) ) {
		fwrite( STDERR, "[fix-strauss] failed to create {$dest_dir}\n" );
		exit( 1 );
	}

	foreach ( new DirectoryIterator( $src_dir ) as $file ) {
		if ( ! $file->isFile() || $file->getExtension() !== 'php' ) {
			continue;
		}
		$contents = file_get_contents( $src_dir . '/' . $file->getFilename() );
		if ( false === $contents ) {
			fwrite( STDERR, "[fix-strauss] failed to read {$file->getPathname()}\n" );
			exit( 1 );
		}
		$contents = preg_replace(
			array(
				'/^namespace Safe;/m',
				'/(\buse\s+)Safe\\\\/',
				'/(\buse\s+function\s+)Safe\\\\/',
			),
			array(
				'namespace ' . $prefix . 'Safe;',
				'$1' . $prefix . 'Safe\\',
				'$1' . $prefix . 'Safe\\',
			),
			$contents
		);
		file_put_contents( $dest_dir . '/' . $file->getFilename(), $contents );
		$copied++;
	}
}

echo "[fix-strauss] copied+prefixed {$copied} version-specific Safe files.\n";

// Strauss copies PHP files referenced by autoload but skips package-root
// assets like Dompdf's VERSION file, which Dompdf's constructor reads via
// file_get_contents() and fatals on if missing. Mirror anything at the
// prefixed package roots that's missing. (Licence files are handled above.)
$asset_extra = array(
	'dompdf/dompdf' => array( 'VERSION' ),
);
foreach ( $asset_extra as $pkg => $files ) {
	foreach ( $files as $file ) {
		$src  = $root . '/vendor/' . $pkg . '/' . $file;
		$dest = $root . '/vendor-prefixed/' . $pkg . '/' . $file;
		if ( is_file( $src ) && ! is_file( $dest ) ) {
			@mkdir( dirname( $dest ), 0777, true );
			copy( $src, $dest );
			echo "[fix-strauss] copied vendor-prefixed/{$pkg}/{$file}\n";
		}
	}
}

// Strauss cannot rewrite dynamic class names built via string concatenation —
// php-font-lib does this in two spots to instantiate font-format classes.
// Patch the literals so the prefixed classes can be located.
// php-font-lib also has a `getFontType()` that returns `$class_parts[1]` from
// `explode('\\\\', get_class($this))`. That index assumes the class lives 2
// levels deep (FontLib\\TrueType\\File); under prefixing it's 4 levels deep
// (ECS\\Vendor\\FontLib\\TrueType\\File) so the index needs to shift by the
// number of segments in the prefix.
$prefix_depth = substr_count( rtrim( $prefix, '\\' ), '\\' ) + 1; // ECS\Vendor\ → 2
$dynamic_class_patches = array(
	'/vendor-prefixed/dompdf/php-font-lib/src/FontLib/Font.php'                => array(
		'"FontLib\\\\$class"' => '"' . str_replace( '\\', '\\\\', $prefix ) . 'FontLib\\\\$class"',
	),
	'/vendor-prefixed/dompdf/php-font-lib/src/FontLib/TrueType/File.php'       => array(
		'"FontLib\\\\$type\\\\TableDirectoryEntry"' => '"' . str_replace( '\\', '\\\\', $prefix ) . 'FontLib\\\\$type\\\\TableDirectoryEntry"',
		'return $class_parts[1];'                   => 'return $class_parts[' . ( 1 + $prefix_depth ) . '];',
	),
);
foreach ( $dynamic_class_patches as $rel => $patches ) {
	$path = $root . $rel;
	if ( ! is_file( $path ) ) {
		continue;
	}
	$contents = (string) file_get_contents( $path );
	$changed  = false;
	foreach ( $patches as $needle => $replacement ) {
		if ( str_contains( $contents, $needle ) ) {
			$contents = str_replace( $needle, $replacement, $contents );
			$changed  = true;
		}
	}
	if ( $changed ) {
		file_put_contents( $path, $contents );
		echo "[fix-strauss] patched dynamic class names in {$rel}\n";
	}
}

// Reorder vendor-prefixed/autoload-files.php so dependencies load before
// dependents — Strauss emits the wrong order, listing sabberworm before
// thecodingmachine/safe, which makes Rule.php's `use function Safe\class_alias`
// fatal because Safe is not loaded yet at that point.
$autoload_files = $root . '/vendor-prefixed/autoload-files.php';
if ( is_file( $autoload_files ) ) {
	$source = (string) file_get_contents( $autoload_files );
	if ( preg_match_all( "#require_once __DIR__ \\. '([^']+)';#", $source, $m ) ) {
		$entries = $m[1];
		$rank    = static function ( string $path ): int {
			if ( str_contains( $path, '/thecodingmachine/safe/' ) ) {
				return 0;
			}
			if ( str_contains( $path, '/sabberworm/' ) ) {
				return 2;
			}
			return 1;
		};
		usort( $entries, static function ( string $a, string $b ) use ( $rank ): int {
			return $rank( $a ) <=> $rank( $b );
		} );
		$out = "<?php\n\n// autoload-files.php @generated by Strauss, reordered by build/fix-strauss.php\n// @see https://github.com/BrianHenryIE/strauss/\n\n";
		foreach ( $entries as $rel ) {
			$out .= "require_once __DIR__ . '" . $rel . "';\n";
		}
		file_put_contents( $autoload_files, $out );
		echo "[fix-strauss] reordered autoload-files.php (" . count( $entries ) . " entries; Safe first).\n";
	}
}

// Now scrub the original (unprefixed) vendor copies so we do not ship duplicates
// and so nothing can accidentally re-declare the global Safe\* functions.
$to_remove = array(
	'dompdf',
	'masterminds',
	'sabberworm',
	'thecodingmachine',
);
foreach ( $to_remove as $top ) {
	$dir = $root . '/vendor/' . $top;
	if ( is_dir( $dir ) ) {
		rrmdir( $dir );
		echo "[fix-strauss] removed vendor/{$top}\n";
	}
}

function rrmdir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = scandir( $dir );
	if ( false === $items ) {
		return;
	}
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . '/' . $item;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			rrmdir( $path );
		} else {
			@unlink( $path );
		}
	}
	@rmdir( $dir );
}
