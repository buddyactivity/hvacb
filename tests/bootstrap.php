<?php
/**
 * Test bootstrap: loads HVACB's own autoloader with no WordPress present.
 *
 * Only classes that carry no WordPress dependency may be exercised here. The two
 * shims below exist because Core\RegionProfile -- which Support\PhoneNormalizer
 * reads its dialling rules from -- calls get_option() and apply_filters(). Both
 * shims return the default, so the tests exercise RegionProfile's real shipped
 * data rather than PhoneNormalizer's fallback catch block. Nothing else about
 * WordPress is emulated: a test that needs more than this belongs in the
 * dev-tools QA suites that run inside WordPress, not here.
 *
 * @package HVACB
 */

// Shipped inside the plugin directory, so it is web-reachable. Tests are a command-line
// tool and must never execute over HTTP.
if ( 'cli' !== PHP_SAPI ) { exit; }

define( 'HVACB_TESTING', true );

// Guards in src/ read `defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit`,
// but a few files predate HVACB_TESTING and check ABSPATH alone.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

if ( ! function_exists( 'get_option' ) ) {
	/** Test shim: always the caller's default, so rules are exercised at their shipped defaults. */
	function get_option( $name, $default = false ) {
		return $default;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/** Test shim: no filters are registered outside WordPress, so the value passes through. */
	function apply_filters( $hook, $value ) {
		return $value;
	}
}

if ( ! function_exists( 'current_time' ) ) {
	/** Test shim: a fixed UTC timestamp, so assertions are deterministic. */
	function current_time( $format, $gmt = 0 ) {
		return 'mysql' === $format ? '2026-11-22 09:00:00' : gmdate( $format, 1795327200 );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/** Test shim. */
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
}

/*
 * PHP 8.0 string functions. WordPress core polyfills these in wp-includes/compat.php
 * (since WP 5.9), which is why PHPCompatibilityWP reports the plugin clean at PHP 7.4
 * even though src/ calls them 160 times. These tests run WITHOUT WordPress, so the
 * polyfills have to be here too or a PHP 7.4 test run would fail where production does not.
 * Identical semantics to core's.
 */
if ( ! function_exists( 'str_contains' ) ) {
	function str_contains( $haystack, $needle ) {
		return '' === $needle || false !== strpos( $haystack, $needle );
	}
}
if ( ! function_exists( 'str_starts_with' ) ) {
	function str_starts_with( $haystack, $needle ) {
		return 0 === strpos( $haystack, $needle );
	}
}
if ( ! function_exists( 'str_ends_with' ) ) {
	function str_ends_with( $haystack, $needle ) {
		return '' === $needle || ( strlen( $haystack ) >= strlen( $needle ) && 0 === substr_compare( $haystack, $needle, -strlen( $needle ) ) );
	}
}

// $wpdb result-format constants.
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

if ( ! function_exists( 'absint' ) ) {
	/** Test shim: WordPress's own definition. */
	function absint( $v ) {
		return abs( (int) $v );
	}
}

if ( ! function_exists( '__' ) ) {
	/** Test shim: no translation outside WordPress, so the original string passes through. */
	function __( $text, $domain = null ) {
		return $text;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/** Test shim: WordPress's own definition. */
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Test shim with the same surface the plugin relies on. Only the three
	 * accessors used by the code under test are implemented.
	 */
	class WP_Error {
		private $code;
		private $message;
		private $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message() {
			return $this->message;
		}

		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/** Test shim. */
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

require_once dirname( __DIR__ ) . '/src/Core/Autoloader.php';
\HVACB\Core\Autoloader::register( dirname( __DIR__ ) . '/src/' );

require_once __DIR__ . '/Framework.php';
