<?php
/**
 * Minimal test framework for HVACB's WordPress-free rule classes.
 *
 * Deliberately not PHPUnit: these tests must run on a plain PHP binary with no
 * Composer install and no network, because the package registry is not always
 * reachable from the environments this plugin is maintained in. The whole
 * framework is the four assertions below.
 *
 * @package HVACB
 */

namespace HVACB\Tests;

defined( 'HVACB_TESTING' ) || exit;

final class Runner {

	/** @var array<int,array{group:string,name:string,fn:callable}> */
	private static $tests = array();
	private static $group = 'ungrouped';
	private static $passed = 0;
	/** @var string[] */
	private static $failures = array();
	private static $assertions = 0;

	public static function group( string $name ): void {
		self::$group = $name;
	}

	public static function add( string $name, callable $fn ): void {
		self::$tests[] = array( 'group' => self::$group, 'name' => $name, 'fn' => $fn );
	}

	public static function count_assertion(): void {
		++self::$assertions;
	}

	public static function run( ?string $filter = null ): int {
		$last = '';
		foreach ( self::$tests as $t ) {
			if ( null !== $filter && false === stripos( $t['group'] . ' ' . $t['name'], $filter ) ) {
				continue;
			}
			if ( $t['group'] !== $last ) {
				echo "\n" . $t['group'] . "\n";
				$last = $t['group'];
			}
			try {
				( $t['fn'] )();
				++self::$passed;
				echo "  ok    " . $t['name'] . "\n";
			} catch ( AssertionFailed $e ) {
				self::$failures[] = $t['group'] . ' / ' . $t['name'] . ': ' . $e->getMessage();
				echo "  FAIL  " . $t['name'] . "\n        " . $e->getMessage() . "\n";
			} catch ( \Throwable $e ) {
				self::$failures[] = $t['group'] . ' / ' . $t['name'] . ': unexpected ' . get_class( $e ) . ': ' . $e->getMessage();
				echo "  ERROR " . $t['name'] . "\n        " . get_class( $e ) . ': ' . $e->getMessage() . "\n";
			}
		}

		$failed = count( self::$failures );
		echo "\n" . str_repeat( '-', 60 ) . "\n";
		echo sprintf( "%d passed, %d failed, %d assertions\n", self::$passed, $failed, self::$assertions );
		if ( $failed ) {
			echo "\nFailures:\n";
			foreach ( self::$failures as $f ) {
				echo '  - ' . $f . "\n";
			}
			return 1;
		}
		return 0;
	}
}

final class AssertionFailed extends \Exception {}

function describe( string $name ): void {
	Runner::group( $name );
}

function test( string $name, callable $fn ): void {
	Runner::add( $name, $fn );
}

function fail_with( string $message ): void {
	throw new AssertionFailed( $message );
}

/** Strict equality, with a readable diff for arrays and scalars. */
function assert_same( $expected, $actual, string $message = '' ): void {
	Runner::count_assertion();
	if ( $expected !== $actual ) {
		fail_with( ( '' !== $message ? $message . ' -- ' : '' )
			. 'expected ' . export( $expected ) . ', got ' . export( $actual ) );
	}
}

function assert_true( $actual, string $message = '' ): void {
	Runner::count_assertion();
	if ( true !== $actual ) {
		fail_with( ( '' !== $message ? $message . ' -- ' : '' ) . 'expected true, got ' . export( $actual ) );
	}
}

function assert_false( $actual, string $message = '' ): void {
	Runner::count_assertion();
	if ( false !== $actual ) {
		fail_with( ( '' !== $message ? $message . ' -- ' : '' ) . 'expected false, got ' . export( $actual ) );
	}
}

/** Asserts the callable throws $class. Returns the exception for further checks. */
function assert_throws( string $class, callable $fn, string $message = '' ): \Throwable {
	Runner::count_assertion();
	try {
		$fn();
	} catch ( \Throwable $e ) {
		if ( ! ( $e instanceof $class ) ) {
			fail_with( ( '' !== $message ? $message . ' -- ' : '' ) . 'expected ' . $class . ', got ' . get_class( $e ) );
		}
		return $e;
	}
	fail_with( ( '' !== $message ? $message . ' -- ' : '' ) . 'expected ' . $class . ', nothing thrown' );
}

function export( $v ): string {
	if ( is_bool( $v ) ) { return $v ? 'true' : 'false'; }
	if ( null === $v ) { return 'null'; }
	if ( is_string( $v ) ) { return "'" . $v . "'"; }
	if ( is_array( $v ) ) { return str_replace( array( "\n", '  ' ), array( '', ' ' ), var_export( $v, true ) ); }
	return (string) $v;
}
