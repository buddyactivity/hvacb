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
// Composer's own bin proxy (vendor/bin/*) advertises the project autoloader through this
// global, and phpcs uses it to load Composer-managed dependencies such as PHPCSUtils -- which
// every WPCS 3.x and PHPCSExtra sniff needs. Including the binary without it left those
// sniffs unloadable on CI ("Referenced sniff \"WordPress.DB.PreparedSQL\" does not exist",
// exit code 3) while PHPCompatibility 9.3.5, which does not use PHPCSUtils, resolved fine.
$GLOBALS['_composer_autoload_path'] = __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/phpstan/phpstan/phpstan';
