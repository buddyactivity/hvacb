#!/usr/bin/env php
<?php
/**
 * The coding-standard gate, with a baseline.
 *
 * Why this exists: `phpcs` on this project reports 172 errors. A gate that can never pass is
 * a gate the team learns to ignore, and reclassifying sniffs until the number reaches zero
 * would be suppressing real findings to go green. So instead the current violations are
 * recorded per file and per sniff in .phpcs-baseline.json, and this script fails only when a
 * file acquires MORE violations of a sniff than the baseline records.
 *
 * The result: today it passes, the moment someone adds a new violation it fails, and the
 * baseline is a visible number that should only ever go down.
 *
 *   php tools/cs-gate.php            check against the baseline
 *   php tools/cs-gate.php --update   re-record the baseline (do this when you FIX things)
 *   php tools/cs-gate.php --summary  show the baseline totals
 *
 * @package HVACB
 */

$root     = dirname( __DIR__ );
$baseFile = $root . '/.phpcs-baseline.json';
$update   = in_array( '--update', $argv, true );
$summary  = in_array( '--summary', $argv, true );

$phpcs = getenv( 'PHPCS' );
if ( ! $phpcs ) {
	// tools/phpcs-shim.php first: vendor/autoload.php exits unless ABSPATH is defined, and
	// phpcs loads that autoloader itself, so the bare binary prints nothing at all and the
	// JSON parse below fails. See tools/phpcs-shim.php.
	foreach ( array( $root . '/tools/phpcs-shim.php', $root . '/vendor/bin/phpcs', $root . '/vendor/squizlabs/php_codesniffer/bin/phpcs' ) as $c ) {
		if ( is_file( $c ) ) { $phpcs = $c; break; }
	}
}
if ( ! $phpcs ) {
	fwrite( STDERR, "cs-gate: phpcs not found. Run composer install, or set PHPCS=/path/to/phpcs.\n" );
	exit( 1 );
}

if ( $summary && is_file( $baseFile ) ) {
	$b = json_decode( (string) file_get_contents( $baseFile ), true );
	printf( "baseline recorded %s, %d violation(s) across %d file(s)\n",
		$b['generated'] ?? '?', (int) ( $b['total'] ?? 0 ), count( $b['files'] ?? array() ) );
	foreach ( ( $b['by_sniff'] ?? array() ) as $s => $n ) { printf( "  %5d  %s\n", $n, $s ); }
	exit( 0 );
}

$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $phpcs )
	. ' --standard=' . escapeshellarg( $root . '/phpcs.xml.dist' )
	. ' --report=json -q 2>/dev/null';
$json = shell_exec( 'cd ' . escapeshellarg( $root ) . ' && ' . $cmd );
$data = json_decode( (string) $json, true );
if ( ! is_array( $data ) || ! isset( $data['files'] ) ) {
	fwrite( STDERR, "cs-gate: could not parse phpcs output. Run phpcs directly to see why.\n" );
	exit( 1 );
}

$current = array();
$bySniff = array();
$total   = 0;
foreach ( $data['files'] as $file => $info ) {
	$rel = ltrim( str_replace( $root, '', $file ), '/' );
	foreach ( $info['messages'] as $m ) {
		if ( 'ERROR' !== strtoupper( (string) $m['type'] ) ) { continue; }
		$src = (string) $m['source'];
		$current[ $rel ][ $src ] = ( $current[ $rel ][ $src ] ?? 0 ) + 1;
		$bySniff[ $src ]         = ( $bySniff[ $src ] ?? 0 ) + 1;
		$total++;
	}
}
ksort( $current );
arsort( $bySniff );

if ( $update ) {
	file_put_contents( $baseFile, wp_json_pretty( array(
		'note'      => 'Recorded PHPCS errors. tools/cs-gate.php fails when a file gains more violations of a sniff than this records. Regenerate only after FIXING things, never to make a failure go away.',
		'generated' => gmdate( 'Y-m-d' ),
		'total'     => $total,
		'by_sniff'  => $bySniff,
		'files'     => $current,
	) ) );
	printf( "baseline updated: %d error(s) across %d file(s)\n", $total, count( $current ) );
	exit( 0 );
}

if ( ! is_file( $baseFile ) ) {
	fwrite( STDERR, "cs-gate: no baseline. Create one with: php tools/cs-gate.php --update\n" );
	exit( 1 );
}
$base     = json_decode( (string) file_get_contents( $baseFile ), true );
$baseline = $base['files'] ?? array();

$new = array();
foreach ( $current as $file => $sniffs ) {
	foreach ( $sniffs as $src => $n ) {
		$allowed = (int) ( $baseline[ $file ][ $src ] ?? 0 );
		if ( $n > $allowed ) { $new[] = sprintf( '%s  %s  %d > %d allowed', $file, $src, $n, $allowed ); }
	}
}

$fixedCount = (int) ( $base['total'] ?? 0 ) - $total;
if ( $new ) {
	echo "NEW coding-standard violations:\n";
	foreach ( $new as $n ) { echo "  $n\n"; }
	printf( "\n%d new violation group(s). Fix them, or if you are deliberately accepting them, say so in the review and run --update.\n", count( $new ) );
	exit( 1 );
}
printf( "cs-gate: no new violations. %d error(s) against a baseline of %d", $total, (int) ( $base['total'] ?? 0 ) );
echo $fixedCount > 0 ? sprintf( " (%d fewer than baseline - run --update to lock it in).\n", $fixedCount ) : ".\n";
exit( 0 );

/** Minimal pretty-printer so this works without WordPress loaded. */
function wp_json_pretty( array $d ): string {
	return (string) json_encode( $d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
}
