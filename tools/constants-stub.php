<?php
/**
 * Constants PHPStan needs that the WordPress function/class stubs do not carry, plus this
 * plugin's own bootstrap constants (defined in hvacb.php at runtime, which static analysis
 * never executes). Analysis-only: never loaded by WordPress, never shipped as behaviour.
 *
 * @package HVACB
 */

// WordPress result-type and time constants.
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'OBJECT', 'OBJECT' );
define( 'OBJECT_K', 'OBJECT_K' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MONTH_IN_SECONDS', 2592000 );
define( 'YEAR_IN_SECONDS', 31536000 );
define( 'LOGGED_IN_COOKIE', 'wordpress_logged_in_test' );
defined( 'ABSPATH' ) || define( 'ABSPATH', '/' ); // May already be set by tools/phpstan-shim.php.
define( 'WP_CONTENT_DIR', '/wp-content' );
define( 'WP_PLUGIN_DIR', '/wp-content/plugins' );
define( 'EMPTY_TRASH_DAYS', 30 );

// HVACB bootstrap constants, mirrored from hvacb.php.
define( 'HVACB_VERSION', '3.15.7' );
define( 'HVACB_FILE', '/hvacb/hvacb.php' );
define( 'HVACB_PATH', '/hvacb/' );
define( 'HVACB_URL', 'https://example.test/wp-content/plugins/hvacb/' );
define( 'HVACB_REST_NAMESPACE', 'hvacb/v1' );
define( 'HVACB_MIN_PHP', '7.4' );
define( 'HVACB_DEV_TOOLS', false );

// Optional, set in wp-config.php to pin the back-office brand so the settings screen
// cannot change it. PlatformBrand guards every read with defined(), but the guard sits
// in locked() and analysis cannot carry that through to the callers that return it.
// Declared here so those reads resolve; the runtime behaviour when it is absent is
// unchanged and still covered by the defined() check.
define( 'HVACB_PLATFORM_BRAND', 'hvacb' );
