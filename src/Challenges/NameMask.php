<?php
/**
 * Challenges: a customer's name as shown in public results, such as "Pr**a S**".
 *
 * First name: its first two letters, two stars, then its last letter. A first name of three letters or fewer
 * shows its first letter and two stars only, so a short name cannot be read whole. Surname: first letter and
 * two stars. The number of stars is fixed, so the length of the name is not revealed.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class NameMask {
	const FALLBACK = 'A customer';

	/** @return string[] letters of a word, multibyte safe. */
	private static function letters( string $w ): array {
		$parts = preg_split( '//u', $w, -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $parts ) ? $parts : array();
	}

	public static function mask( string $full ): string {
		$words = preg_split( '/\s+/u', trim( $full ), -1, PREG_SPLIT_NO_EMPTY );
		$words = array_values( array_filter( array_map( static function ( $w ) {
			return preg_replace( "/[^\\p{L}\\p{M}'-]/u", '', (string) $w );
		}, is_array( $words ) ? $words : array() ), 'strlen' ) );
		if ( ! $words ) {
			return self::FALLBACK;
		}
		$first = self::letters( $words[0] );
		$n     = count( $first );
		$out   = $n <= 3 ? $first[0] . '**' : $first[0] . $first[1] . '**' . $first[ $n - 1 ];
		if ( count( $words ) > 1 ) {
			$last = self::letters( $words[ count( $words ) - 1 ] );
			$out .= ' ' . $last[0] . '**';
		}
		return $out;
	}

	/**
	 * Tell two entrants with the same mask apart by a short reference from their opaque id.
	 *
	 * @param array<string,array{name:string,ref:string}> $by_entry entry id => name and opaque reference.
	 * @return array<string,string> entry id => display text.
	 */
	public static function display( array $by_entry ): array {
		$masked = array();
		$count  = array();
		foreach ( $by_entry as $id => $row ) {
			$masked[ $id ] = self::mask( (string) $row['name'] );
			$count[ $masked[ $id ] ] = ( $count[ $masked[ $id ] ] ?? 0 ) + 1;
		}
		$out = array();
		foreach ( $masked as $id => $m ) {
			$out[ $id ] = $count[ $m ] > 1 ? $m . ' #' . substr( preg_replace( '/[^a-z0-9]/i', '', (string) $by_entry[ $id ]['ref'] ), 0, 4 ) : $m;
		}
		return $out;
	}
}
