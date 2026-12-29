<?php
/**
 * Dependencies: which integrations are reported as missing.
 *
 * Only the detection and filtering are covered here. Rendering the notice needs WordPress and
 * is verified by switching the other plugins off on a real site.
 *
 * @package HVACB
 */

defined( 'HVACB_TESTING' ) || exit;

use HVACB\Core\Dependencies as D;
use function HVACB\Tests\assert_false;
use function HVACB\Tests\assert_same;
use function HVACB\Tests\assert_true;
use function HVACB\Tests\describe;
use function HVACB\Tests\test;

describe( 'Core\Dependencies' );

test( 'a class that exists counts as present, one that does not counts as missing', function () {
	assert_true( D::is_present( array( 'detect' => '\HVACB\Core\Dependencies' ) ), 'own class is present' );
	assert_false( D::is_present( array( 'detect' => '\Vendor\Plugin\DefinitelyNotLoaded' ) ), 'absent class' );
} );

test( 'a leading backslash picks the class test, its absence picks the function test', function () {
	// strlen() always exists as a function and never as a class, so it separates the two paths.
	assert_true( D::is_present( array( 'detect' => 'strlen' ) ), 'function form' );
	assert_false( D::is_present( array( 'detect' => '\strlen' ) ), 'class form must not match a function' );
} );

test( 'missing() keeps only what is absent, and keeps the keys', function () {
	$plugins = array(
		'here' => array( 'detect' => '\HVACB\Core\Dependencies' ),
		'gone' => array( 'detect' => '\Vendor\Plugin\DefinitelyNotLoaded' ),
	);
	$missing = D::missing( $plugins );
	assert_same( array( 'gone' ), array_keys( $missing ), 'only the absent one is reported' );
} );

test( 'every declared plugin carries the fields the notice renders', function () {
	foreach ( array_merge( D::required(), D::optional() ) as $key => $plugin ) {
		foreach ( array( 'name', 'slug', 'file', 'detect', 'why' ) as $field ) {
			assert_true( isset( $plugin[ $field ] ) && '' !== $plugin[ $field ], $key . ' has a ' . $field );
		}
		// An activate link is built from "file", so it has to be a real plugin path.
		assert_true( false !== strpos( $plugin['file'], '/' ), $key . ' file is a plugin path' );
	}
} );

test( 'FluentCart is the only hard requirement', function () {
	assert_same( array( 'fluent-cart' ), array_keys( D::required() ), 'required set' );
	assert_same( array( 'mycred', 'mailerpress', 'bit-crm' ), array_keys( D::optional() ), 'optional set' );
} );
