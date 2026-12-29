<?php
namespace HVACB\Profiles;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure rules. Stored values look like field => array( 'v' => value, 'by' => 'customer' | 'staff' | 'service' ).
 * 'service' means it came from the booked service. Staff-checked values are never overwritten by the others.
 */
final class ProfileRules {
	const MAX_LEN = 120;

	/** Keep only known fields with usable values. @return array<string,string> */
	public static function clean( array $type, $input ): array {
		$out = array();
		foreach ( (array) $input as $key => $value ) {
			$field = $type['fields'][ $key ] ?? null;
			if ( ! $field || ! is_scalar( $value ) ) {
				continue;
			}
			$value = trim( preg_replace( '/[\x00-\x1f<>]+/u', ' ', (string) $value ) );
			if ( '' === $value ) {
				continue;
			}
			if ( 'choice' === $field['type'] && ! isset( $field['options'][ $value ] ) ) {
				continue;
			}
			if ( 'number' === $field['type'] && ! preg_match( '/^\d{1,6}$/', $value ) ) {
				continue;
			}
			if ( 'date' === $field['type'] && ! self::is_date( $value ) ) {
				continue;
			}
			$out[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::MAX_LEN ) : substr( $value, 0, self::MAX_LEN );
		}
		return $out;
	}

	public static function merge( array $stored, array $incoming, string $by ): array {
		foreach ( $incoming as $key => $value ) {
			if ( 'staff' !== $by && 'staff' === ( $stored[ $key ]['by'] ?? '' ) ) {
				continue;
			}
			// The booked service is the weakest source: it only fills gaps.
			if ( 'service' === $by && isset( $stored[ $key ] ) ) {
				continue;
			}
			$stored[ $key ] = array( 'v' => (string) $value, 'by' => $by );
		}
		return $stored;
	}

	/** Merge one stored set into another, keeping each value's own source. */
	public static function absorb( array $into, array $from ): array {
		foreach ( $from as $key => $item ) {
			$into = self::merge( $into, array( $key => $item['v'] ), (string) $item['by'] );
		}
		return $into;
	}

	/**
	 * The short unit name that may go into emails and calendar entries, or '' when there is nothing
	 * the service name does not already say. Private fields are never used.
	 */
	public static function short_label( array $type, string $label, array $stored ): string {
		if ( '' !== trim( $label ) ) {
			return trim( $label );
		}
		foreach ( (array) $type['title'] as $field ) {
			if ( 'service' !== ( $stored[ $field ]['by'] ?? 'service' ) && empty( $type['fields'][ $field ]['private'] ) ) {
				return self::name( $type, '', self::flat( $stored ) );
			}
		}
		return '';
	}

	/**
	 * A warranty given on one job: what is covered and the last day it applies.
	 * Null when the input cannot be used; an empty date clears the warranty.
	 *
	 * @return array{warranty_note:string,warranty_until:?string}|null
	 */
	public static function warranty( string $note, string $until, string $today ): ?array {
		$until = trim( $until );
		if ( '' === $until ) {
			return array( 'warranty_note' => '', 'warranty_until' => null );
		}
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $until, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || $until < $today ) {
			return null;
		}
		$note = trim( preg_replace( '/[\x00-\x1f<>]+/u', ' ', $note ) );
		if ( '' === $note ) {
			return null;
		}
		return array( 'warranty_note' => function_exists( 'mb_substr' ) ? mb_substr( $note, 0, self::MAX_LEN ) : substr( $note, 0, self::MAX_LEN ), 'warranty_until' => $until );
	}

	public static function is_date( string $value ): bool {
		return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** Dates on a unit falling from today to $days ahead. @return array<string,string> field => date */
	public static function coming( array $type, array $stored, string $today, int $days ): array {
		$last = gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) + $days * 86400 );
		$out  = array();
		foreach ( $type['fields'] as $key => $field ) {
			$v = (string) ( $stored[ $key ]['v'] ?? '' );
			if ( 'date' === $field['type'] && self::is_date( $v ) && $v >= $today && $v <= $last ) {
				$out[ $key ] = $v;
			}
		}
		return $out;
	}

	/**
	 * May a plan tied to one unit be used here? '' yes, else why not: one_unit, other_unit, choose.
	 *
	 * @param int     $bound The unit the plan is tied to, 0 when none yet.
	 * @param array[] $used  One entry per unit on the covered lines: id (0 if not chosen), new.
	 * @param int[]   $owned The customer's active units.
	 */
	public static function plan_unit( int $bound, array $used, array $owned ): string {
		if ( ! $used ) {
			return '';
		}
		if ( count( $used ) > 1 ) {
			return 'one_unit';
		}
		$c = $used[0];
		if ( ! $bound ) {
			return ! $c['id'] && ! $c['new'] && count( $owned ) > 1 ? 'choose' : '';
		}
		if ( $c['new'] || ( $c['id'] && (int) $c['id'] !== $bound ) ) {
			return 'other_unit';
		}
		return $c['id'] || array( $bound ) === array_values( $owned ) ? '' : 'choose';
	}

	/** @return array<string,string> */
	public static function flat( array $stored ): array {
		$out = array();
		foreach ( $stored as $key => $item ) {
			$out[ $key ] = (string) ( $item['v'] ?? '' );
		}
		return $out;
	}

	public static function display( array $type, string $key, string $value ): string {
		if ( 'date' === ( $type['fields'][ $key ]['type'] ?? '' ) && function_exists( 'mysql2date' ) && self::is_date( $value ) ) {
			return (string) mysql2date( get_option( 'date_format' ), $value );
		}
		return (string) ( $type['fields'][ $key ]['options'][ $value ] ?? $value );
	}

	/** "Split · 1.5 ton" from the preset's title fields. */
	public static function summary( array $type, array $flat ): string {
		$parts = array();
		foreach ( $type['title'] as $key ) {
			if ( ! empty( $flat[ $key ] ) ) {
				$parts[] = self::display( $type, $key, $flat[ $key ] );
			}
		}
		return implode( ' · ', $parts );
	}

	/** The name shown for a profile: the owner's own label, else its summary. */
	public static function name( array $type, string $label, array $flat ): string {
		if ( '' !== $label ) {
			return $label;
		}
		$summary = self::summary( $type, $flat );
		return '' !== $summary ? $summary : ucfirst( $type['noun'] );
	}

	/** Could this saved profile be the one this service is for? Only the preset's "match" fields can rule it out. */
	public static function compatible( array $type, array $flat, array $mapped ): bool {
		foreach ( $type['fields'] as $key => $field ) {
			if ( ! empty( $field['match'] ) && ! empty( $mapped[ $key ] ) && ! empty( $flat[ $key ] ) && $mapped[ $key ] !== $flat[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Where a completed visit's unit belongs.
	 *
	 * @param int   $chosen     Profile picked by the customer or staff, 0 for none.
	 * @param bool  $new        Someone said this is a different unit.
	 * @param int[] $candidates Compatible active profiles of this customer not already used on this booking.
	 * @param int   $total      All active profiles of this customer.
	 * @return array{0:string,1:int} link|create|none and the profile id
	 */
	public static function target( int $chosen, bool $new, array $candidates, int $total ): array {
		if ( $chosen > 0 ) {
			return array( 'link', $chosen );
		}
		if ( $new || 0 === $total ) {
			return array( 'create', 0 );
		}
		if ( 1 === $total && 1 === count( $candidates ) ) {
			return array( 'link', (int) $candidates[0] );
		}
		return 1 === $total ? array( 'create', 0 ) : array( 'none', 0 );
	}

	/**
	 * Does another visit (later, or already booked) cover the units of this one, so no reminder is needed?
	 *
	 * @param int[] $mine  Profiles on the completed visit for this service. Empty = no saved units: old rule applies.
	 * @param int[] $other Units on the other booking for the same service: profile id, 0 unknown, -1 a different unit.
	 * @param int   $total Active profiles this customer has.
	 */
	public static function suppresses( array $mine, array $other, int $total ): bool {
		if ( ! $mine ) {
			return true;
		}
		$known = array_filter( $other, static function ( $id ) { return 0 !== (int) $id; } );
		if ( ! $known ) {
			return $total <= 1; // an unassigned booking can only mean the single saved unit
		}
		return ! array_diff( $mine, $known );
	}
}
