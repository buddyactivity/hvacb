<?php
/**
 * Unit test runner for HVACB's WordPress-free rule classes.
 *
 * Usage:  php tests/run.php [filter]
 * Exit code 0 when every test passes, 1 otherwise.
 *
 * @package HVACB
 */

// Shipped inside the plugin directory, so it is web-reachable. Tests are a command-line
// tool and must never execute over HTTP.
if ( 'cli' !== PHP_SAPI ) { exit; }

require_once __DIR__ . '/bootstrap.php';

foreach ( glob( __DIR__ . '/unit/*.php' ) as $file ) {
	require_once $file;
}

$filter = $argv[1] ?? null;
exit( \HVACB\Tests\Runner::run( $filter ) );
