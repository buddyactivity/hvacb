#!/usr/bin/env php
<?php
/**
 * Verifies that a brace-adding formatting pass did not change behaviour.
 *
 *   php tools/verify-brace-pass.php <old-git-ref> [<new-git-ref>]
 *   php tools/verify-brace-pass.php HEAD~1
 *
 * Two checks, because the first alone is not enough:
 *
 *  1. TOKEN EQUIVALENCE. Strip whitespace, comments and brace tokens from both versions and
 *     compare. Catches any token added, removed or reordered.
 *
 *  2. BRACE PLACEMENT. Check 1 passes even when a brace lands in the wrong place:
 *
 *         if ( $a ) foo(); bar();      and      if ( $a ) { foo(); bar(); }
 *
 *     have identical brace-stripped token streams but different control flow. So for every
 *     control structure that was UNBRACED in the old version, confirm the new version's
 *     braces enclose exactly that body and nothing more.
 *
 * Together they establish equivalence. Check 1 alone does not, and an earlier version of
 * this project's documentation claimed otherwise.
 *
 * Exit 0 = equivalent. Exit 1 = review needed.
 *
 * @package HVACB
 */

$old = $argv[1] ?? null;
$new = $argv[2] ?? null;
if ( ! $old ) {
	fwrite( STDERR, "usage: php tools/verify-brace-pass.php <old-git-ref> [<new-git-ref>]\n" );
	exit( 1 );
}
$root = dirname( __DIR__ );
chdir( $root );

$range = $new ? escapeshellarg( $old ) . ' ' . escapeshellarg( $new ) : escapeshellarg( $old );
$files = array_filter( explode( "\n", trim( (string) shell_exec( "git diff --name-only $range -- '*.php' 2>/dev/null" ) ) ) );
if ( ! $files ) {
	echo "no changed PHP files between those refs.\n";
	exit( 0 );
}

$IGN  = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );
$KEYS = array( 'if', 'elseif', 'else', 'for', 'foreach', 'while' );

/**
 * Normalised token list plus, for each index, the brace characters that immediately precede it.
 *
 * @param string $code PHP source.
 * @param array  $ign  Token types to drop.
 * @return array{0:array,1:array}
 */
function hvacb_norm( string $code, array $ign ): array {
	$out     = array();
	$braces  = array();
	$pending = array();
	foreach ( token_get_all( $code ) as $x ) {
		if ( is_array( $x ) ) {
			if ( in_array( $x[0], $ign, true ) ) { continue; }
			$out[]                        = array( $x[1], $x[2] );
			$braces[ count( $out ) - 1 ]  = $pending;
			$pending                      = array();
		} else {
			if ( '{' === $x || '}' === $x ) { $pending[] = $x; continue; }
			$out[]                       = array( $x, null );
			$braces[ count( $out ) - 1 ] = $pending;
			$pending                     = array();
		}
	}
	$braces[ count( $out ) ] = $pending;
	return array( $out, $braces );
}

$tokenMismatch = array();
$placeMismatch = array();
$bodies        = 0;
$checked       = 0;

foreach ( $files as $f ) {
	$newSrc = $new
		? shell_exec( 'git show ' . escapeshellarg( "$new:$f" ) . ' 2>/dev/null' )
		: ( is_file( $f ) ? file_get_contents( $f ) : null );
	$oldSrc = shell_exec( 'git show ' . escapeshellarg( "$old:$f" ) . ' 2>/dev/null' );
	if ( null === $oldSrc || '' === $oldSrc || null === $newSrc || false === $newSrc ) { continue; }
	$checked++;

	list( $O, $ob ) = hvacb_norm( (string) $oldSrc, $IGN );
	list( $N, $nb ) = hvacb_norm( (string) $newSrc, $IGN );

	// Check 1.
	$a = array_map( static function ( $x ) { return $x[0]; }, $O );
	$b = array_map( static function ( $x ) { return $x[0]; }, $N );
	if ( $a !== $b ) { $tokenMismatch[] = $f; continue; }

	// Check 2.
	$n = count( $O );
	for ( $i = 0; $i < $n; $i++ ) {
		$kw = strtolower( (string) $O[ $i ][0] );
		if ( ! in_array( $kw, $KEYS, true ) ) { continue; }
		$j = $i + 1;
		if ( 'else' !== $kw ) {
			if ( ! isset( $O[ $j ] ) || '(' !== $O[ $j ][0] ) { continue; }
			$d = 0;
			for ( ; $j < $n; $j++ ) {
				if ( '(' === $O[ $j ][0] ) { $d++; } elseif ( ')' === $O[ $j ][0] ) { $d--; if ( ! $d ) { $j++; break; } }
			}
		}
		if ( $j >= $n ) { continue; }
		if ( in_array( '{', $ob[ $j ] ?? array(), true ) ) { continue; } // already braced
		if ( ':' === $O[ $j ][0] ) { continue; }                          // alternative syntax
		if ( 'else' === $kw && 'if' === strtolower( (string) $O[ $j ][0] ) ) { continue; }

		// Where does the old body end?
		$head   = strtolower( (string) $O[ $j ][0] );
		$nested = in_array( $head, array( 'if', 'elseif', 'for', 'foreach', 'while', 'switch', 'try', 'do' ), true );
		$end    = -1;
		$d      = 0;
		if ( $nested ) {
			$bd   = 0;
			$seen = false;
			for ( $k = $j; $k < $n; $k++ ) {
				foreach ( $ob[ $k ] ?? array() as $bc ) {
					if ( '{' === $bc ) { $bd++; $seen = true; } elseif ( '}' === $bc ) { $bd--; }
				}
				if ( $seen && 0 === $bd ) { $end = $k - 1; break; }
				$c = $O[ $k ][0];
				if ( '(' === $c || '[' === $c ) { $d++; } elseif ( ')' === $c || ']' === $c ) { $d--; } elseif ( ';' === $c && 0 === $d && ! $seen ) { $end = $k; break; }
			}
		} else {
			for ( $k = $j; $k < $n; $k++ ) {
				$c = $O[ $k ][0];
				if ( '(' === $c || '[' === $c ) { $d++; } elseif ( ')' === $c || ']' === $c ) { $d--; } elseif ( ';' === $c && 0 === $d ) { $end = $k; break; }
			}
		}
		if ( $end < 0 ) { continue; }

		$bodies++;
		$openOk  = in_array( '{', $nb[ $j ] ?? array(), true );
		$closeOk = in_array( '}', $nb[ $end + 1 ] ?? array(), true );
		if ( ! $openOk || ! $closeOk ) {
			$placeMismatch[] = sprintf( '%s:%s  open=%s close=%s', $f, $O[ $i ][1] ?? '?', $openOk ? 'ok' : 'MISSING', $closeOk ? 'ok' : 'MISPLACED' );
		}
	}
}

printf( "files compared: %d\n", $checked );
printf( "check 1 - token equivalence: %s\n", $tokenMismatch ? count( $tokenMismatch ) . ' FILE(S) DIFFER BEYOND BRACES' : 'pass' );
foreach ( array_slice( $tokenMismatch, 0, 10 ) as $m ) { echo "    $m\n"; }
printf( "check 2 - brace placement: %d originally-unbraced bodies examined, %s\n", $bodies, $placeMismatch ? count( $placeMismatch ) . ' MISPLACED' : 'all enclose exactly the original body' );
foreach ( array_slice( $placeMismatch, 0, 10 ) as $m ) { echo "    $m\n"; }

if ( $tokenMismatch || $placeMismatch ) { echo "\nRESULT: review needed.\n"; exit( 1 ); }
echo "\nRESULT: behaviour-preserving.\n";
exit( 0 );
