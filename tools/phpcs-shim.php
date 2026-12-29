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
// installed_paths is normally persisted into vendor/squizlabs/php_codesniffer/CodeSniffer.conf
// by dealerdirect/phpcodesniffer-composer-installer, which does it by invoking phpcs during
// `composer install`. By that point the update checker's index.php is already in Composer's
// autoload.files, so that invocation exits silently and the file is never written -- while the
// installer still reports "installed_paths set to ...". A developer who installed before the
// package was added keeps a working conf and sees nothing wrong; CI starts from a clean
// vendor/ and every external standard is missing ("Referenced sniff \"PHPCompatibilityWP\"
// does not exist", exit code 3). Passing the paths per run removes the dependency on that
// persisted state entirely, so a fresh clone behaves like a warm one.
$hvacb_standards = array();
foreach ( array(
	'phpcompatibility/php-compatibility',
	'phpcompatibility/phpcompatibility-paragonie',
	'phpcompatibility/phpcompatibility-wp',
	'phpcsstandards/phpcsextra',
	'phpcsstandards/phpcsutils',
	'wp-coding-standards/wpcs',
) as $hvacb_standard ) {
	$hvacb_dir = __DIR__ . '/../vendor/' . $hvacb_standard;
	if ( is_dir( $hvacb_dir ) ) {
		$hvacb_standards[] = $hvacb_dir;
	}
}
if ( array() !== $hvacb_standards ) {
	$argv[]          = '--runtime-set';
	$argv[]          = 'installed_paths';
	$argv[]          = implode( ',', $hvacb_standards );
	$argc            = count( $argv );
	$_SERVER['argv'] = $argv;
	$_SERVER['argc'] = $argc;
}

require __DIR__ . '/../vendor/squizlabs/php_codesniffer/bin/phpcs';
