<?php
/**
 * Defines ABSPATH for the command-line tools, and nothing else.
 *
 * Why this is needed: wpboilerplate/wpb-updater-checker-github registers its index.php in
 * Composer's `autoload.files`, and that file opens with `defined( 'ABSPATH' ) || exit;`.
 * Every process that loads vendor/autoload.php therefore terminates at that line unless
 * ABSPATH is already defined -- silently, with exit status 0 and no output. PHP_CodeSniffer
 * loads the root autoloader itself (it needs it to resolve installed_paths), so `phpcs`,
 * `phpcbf` and `phpstan` all died that way: `composer cs` reported only "could not parse
 * phpcs output" and `composer stan` printed nothing at all.
 *
 * Loaded through `php -d auto_prepend_file=` so that it runs before the autoloader, which is
 * the only point at which the constant can still be defined in time. The value matches the
 * one in tools/constants-stub.php; only its existence matters to the guard.
 *
 * Analysis-only: never loaded by WordPress, never shipped. WordPress defines ABSPATH itself
 * long before any plugin file runs, so the guard does its job at runtime.
 *
 * @package HVACB
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', '/' );
