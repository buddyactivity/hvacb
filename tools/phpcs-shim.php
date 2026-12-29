<?php
/**
 * Runs phpcs with ABSPATH defined.
 *
 * wpboilerplate/wpb-updater-checker-github registers its index.php in Composer's
 * autoload.files, and that file opens with `defined( 'ABSPATH' ) || exit;`. Any process
 * that loads vendor/autoload.php therefore terminates there -- silently, exit status 0, no
 * output -- and phpcs loads the root autoloader itself to resolve installed_paths.
 *
 * A wrapper rather than `php -d auto_prepend_file=`: auto_prepend_file is PHP_INI_PERDIR and
 * is not honoured on the command line by every build (it works on the Homebrew PHP used for
 * local development and is ignored by the PHP 8.3 that GitHub Actions installs, where
 * `composer cs` failed with "could not parse phpcs output" while passing locally). Including
 * the real binary from here needs no ini support at all. __DIR__ inside the included file
 * still resolves to its own directory, so phpcs finds its own autoloader normally.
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
require __DIR__ . '/../vendor/squizlabs/php_codesniffer/bin/phpcs';
