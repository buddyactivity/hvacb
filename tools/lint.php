#!/usr/bin/env php
<?php
/**
 * Syntax-checks every PHP file and exits non-zero if any file fails.
 *
 * This exists because the obvious shell one-liner does not work. Piping `php -l` through
 * `grep -v 'No syntax errors'` discards php's exit status, and appending `|| true` -- which
 * an earlier version of composer.json did -- turns a failing check into a passing command.
 * A release gate that cannot fail is not a gate.
 *
 *   php tools/lint.php              check the plugin
 *   php tools/lint.php src/Booking  check a subtree
 *
 * Exit 0 = every file parsed. Exit 1 = at least one did not.
 *
 * @package HVACB
 */

$roots = array_slice( $argv, 1 );
if ( ! $roots ) {
	$roots = array( 'hvacb.php', 'uninstall.php', 'src', 'templates', 'tools', 'tests' );
}

$files = array();
foreach ( $roots as $root ) {
	if ( is_file( $root ) ) {
		if ( substr( $root, -4 ) === '.php' ) { $files[] = $root; }
		continue;
	}
	if ( ! is_dir( $root ) ) {
		fwrite( STDERR, "lint: no such path: $root\n" );
		exit( 1 );
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		if ( $f->isFile() && $f->getExtension() === 'php' ) { $files[] = $f->getPathname(); }
	}
}
sort( $files );

if ( ! $files ) {
	fwrite( STDERR, "lint: found no PHP files to check\n" );
	exit( 1 );
}

$php    = defined( 'PHP_BINARY' ) && PHP_BINARY ? PHP_BINARY : 'php';
$failed = array();
foreach ( $files as $f ) {
	$out  = array();
	$code = 0;
	exec( escapeshellarg( $php ) . ' -l ' . escapeshellarg( $f ) . ' 2>&1', $out, $code );
	if ( 0 !== $code ) {
		$failed[ $f ] = trim( implode( "\n", $out ) );
	}
}

$n = count( $files );
if ( $failed ) {
	foreach ( $failed as $f => $msg ) {
		echo "FAIL $f\n     $msg\n";
	}
	printf( "\n%d of %d file(s) failed to parse.\n", count( $failed ), $n );
	exit( 1 );
}
printf( "%d PHP files parsed cleanly (PHP %s).\n", $n, PHP_VERSION );
exit( 0 );
