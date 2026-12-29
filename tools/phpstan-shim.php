<?php
/**
 * Runs phpstan with ABSPATH defined. See tools/phpcs-shim.php for why this is a wrapper
 * rather than `php -d auto_prepend_file=`.
 *
 * Analysis-only: never loaded by WordPress, never shipped.
 *
 * @package HVACB
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', '/' );
require __DIR__ . '/../vendor/phpstan/phpstan/phpstan';
