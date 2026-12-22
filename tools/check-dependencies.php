<?php
/**
 * Checks every plugin source file against the dependency direction rule.
 *
 * Usage: php tools/check-dependencies.php
 *
 * @package Aiw
 */

namespace Aiw\Tools;

require __DIR__ . '/DependencyRule.php';

$aiw_base       = str_replace( '\\', '/', dirname( __DIR__ ) . '/plugin/src/' );
$aiw_violations = array();
$aiw_files      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $aiw_base, \FilesystemIterator::SKIP_DOTS ) );
$aiw_count      = 0;

foreach ( $aiw_files as $aiw_file ) {
	if ( 'php' !== $aiw_file->getExtension() ) {
		continue;
	}

	++$aiw_count;
	$aiw_path       = str_replace( '\\', '/', $aiw_file->getPathname() );
	$aiw_violations = array_merge( $aiw_violations, DependencyRule::check( (string) file_get_contents( $aiw_path ), substr( $aiw_path, strlen( $aiw_base ) ) ) );
}

if ( 0 === $aiw_count ) {
	echo "No source files found.\n";
	exit( 1 );
}

if ( $aiw_violations ) {
	echo implode( "\n", $aiw_violations ) . "\n";
	exit( 1 );
}

echo "Dependency direction is respected in {$aiw_count} files.\n";
