<?php
/**
 * Button text must be readable on whatever brand colour the owner picked.
 *
 * The rule itself lives in EmailBrand::on_color(), which is the one copy in the
 * plugin. These tests exercise it across the kind of colours a service business
 * actually chooses, so a future change to that function cannot quietly make a
 * mid-tone or pale brand colour unreadable.
 *
 * @package HVACB
 */

namespace HVACB\Tests;

use HVACB\Marketing\EmailBrand as B;

defined( 'HVACB_TESTING' ) || exit;

/** Brand colours a service business might plausibly choose. */
function brand_palette(): array {
    return array(
        'mid orange' => '#f5780f',
        'amber'      => '#F59E0B',
        'pale mint'  => '#D1FAE5',
        'white'      => '#ffffff',
        'yellow'     => '#FFE000',
        'teal'       => '#286760',
        'navy'       => '#0b2554',
        'plum'       => '#79576b',
        'brand plum' => '#8E4A6B',
        'green'      => '#15803D',
        'red'        => '#B91C1C',
        'blue'       => '#2563EB',
        'near black' => '#0F172A',
        'default'    => B::FALLBACK,
    );
}

/** WCAG contrast ratio, computed here so the test does not trust the code under test. */
function ratio( string $a, string $b ): float {
    $lum = static function ( string $hex ): float {
        $hex = ltrim( $hex, '#' );
        $ch  = array();
        foreach ( array( 0, 2, 4 ) as $i ) {
            $v    = hexdec( substr( $hex, $i, 2 ) ) / 255;
            $ch[] = $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
        }
        return 0.2126 * $ch[0] + 0.7152 * $ch[1] + 0.0722 * $ch[2];
    };
    $la = $lum( $a );
    $lb = $lum( $b );
    return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
}

describe( 'Email button contrast: the choice is always the better one' );

test( 'it never picks the less readable of the two', function () {
    foreach ( brand_palette() as $name => $hex ) {
        $chosen = B::on_color( $hex );
        $got    = ratio( $hex, $chosen );
        $best   = max( ratio( $hex, '#111827' ), ratio( $hex, '#ffffff' ) );
        assert_true( $got >= $best - 0.0001, $name . ' chose the worse colour' );
    }
} );

test( 'nothing falls below three to one', function () {
    foreach ( brand_palette() as $name => $hex ) {
        $got = ratio( $hex, B::on_color( $hex ) );
        assert_true( $got >= 3.0, sprintf( '%s is only %.2f:1', $name, $got ) );
    }
} );

describe( 'Email button contrast: the cases a lightness threshold gets wrong' );

test( 'a mid orange takes dark text, not white', function () {
    assert_same( '#111827', B::on_color( '#f5780f' ) );
    assert_true( ratio( '#f5780f', '#111827' ) > 6.0 );
    assert_true( ratio( '#f5780f', '#ffffff' ) < 3.0 );
} );

test( 'an amber takes dark text', function () {
    assert_same( '#111827', B::on_color( '#F59E0B' ) );
} );

test( 'a very pale colour takes dark text', function () {
    assert_same( '#111827', B::on_color( '#D1FAE5' ) );
    assert_same( '#111827', B::on_color( '#ffffff' ) );
} );

test( 'a dark colour still takes white text', function () {
    assert_same( '#ffffff', B::on_color( '#0b2554' ) );
    assert_same( '#ffffff', B::on_color( '#0F172A' ) );
    assert_same( '#ffffff', B::on_color( '#8E4A6B' ) );
} );

describe( 'Email brand colour: reading and resolving it' );

test( 'shorthand hex expands to its long form', function () {
    assert_same( '#ffffff', B::hex( '#fff' ) );
    assert_same( '#000000', B::hex( '#000' ) );
    assert_same( B::on_color( '#ffffff' ), B::on_color( '#fff' ) );
} );

test( 'an unusable colour is rejected rather than guessed at', function () {
    foreach ( array( '', 'nonsense', '#12', 'rgb(1,2,3)', '#GGGGGG', '0b2554' ) as $bad ) {
        assert_same( '', B::hex( $bad ), 'input: ' . $bad );
    }
} );

test( 'an unreadable colour still returns a usable text colour', function () {
    // on_color falls back to the brand default rather than returning nothing.
    assert_same( B::on_color( B::FALLBACK ), B::on_color( 'nonsense' ) );
} );

test( 'a near-grey makes a poor brand colour and is refused', function () {
    assert_true( B::neutral( '#808080' ) );
    assert_true( B::neutral( '#ffffff' ) );
    assert_true( B::neutral( '#000000' ) );
    assert_true( B::neutral( '#cccccc' ) );
    assert_false( B::neutral( '#f5780f' ) );
    assert_false( B::neutral( '#8E4A6B' ) );
} );

test( 'the neutral test is channel spread, not darkness', function () {
    // #0F172A is almost black but distinctly blue: spread 27, over the 24 limit,
    // so it counts as a real colour. Darkness alone does not make a colour grey.
    assert_false( B::neutral( '#0F172A' ) );
    assert_true( B::neutral( '#111111' ) );
} );

test( 'the owner colour wins, then the storefront, then the default', function () {
    assert_same( array( 'color' => '#f5780f', 'source' => 'owner' ), B::resolve( '#f5780f', '#2563EB' ) );
    assert_same( array( 'color' => '#2563eb', 'source' => 'storefront' ), B::resolve( '', '#2563EB' ) );
    assert_same( array( 'color' => B::FALLBACK, 'source' => 'fallback' ), B::resolve( '', '' ) );
} );

test( 'a grey chosen by the owner is skipped, not used', function () {
    assert_same( 'storefront', B::resolve( '#808080', '#2563EB' )['source'] );
    assert_same( 'fallback', B::resolve( '#808080', '#cccccc' )['source'] );
} );
