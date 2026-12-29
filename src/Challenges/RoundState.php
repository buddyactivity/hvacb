<?php
/**
 * Challenges: the legal moves of a round. A finalized round never goes back to selecting, and nothing replaces a winner.
 *
 * @package HVACB
 */

namespace HVACB\Challenges;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class RoundState {
	const SCHEDULED    = 'scheduled';
	const OPEN         = 'open';
	const GRACE        = 'grace';
	const FINALIZING   = 'finalizing';
	const FINALIZED    = 'finalized';
	const CLOSED       = 'closed';
	const CANCELLED    = 'cancelled';
	const NEEDS_REVIEW = 'needs_review';

	/** @return array<string,string[]> */
	private static function moves(): array {
		return array(
			self::SCHEDULED    => array( self::OPEN, self::CANCELLED ),
			self::OPEN         => array( self::GRACE, self::FINALIZING, self::CANCELLED, self::NEEDS_REVIEW ),
			self::GRACE        => array( self::FINALIZING, self::CANCELLED, self::NEEDS_REVIEW ),
			self::FINALIZING   => array( self::FINALIZED, self::NEEDS_REVIEW ),
			self::NEEDS_REVIEW => array( self::FINALIZING, self::CANCELLED ),
			self::FINALIZED    => array( self::CLOSED ),
			self::CLOSED       => array(),
			self::CANCELLED    => array(),
		);
	}

	public static function can( string $from, string $to ): bool {
		return in_array( $to, self::moves()[ $from ] ?? array(), true );
	}

	/**
	 * The states to step through, in order, to get from $from to the phase the clock says the round is in.
	 * With no grace days the round goes straight from open to finalizing. Empty when nothing is to be done.
	 *
	 * @return string[]
	 */
	public static function path( string $from, string $phase, bool $zero_grace ): array {
		$line = $zero_grace ? array( self::SCHEDULED, self::OPEN, self::FINALIZING ) : array( self::SCHEDULED, self::OPEN, self::GRACE, self::FINALIZING );
		$a    = array_search( $from, $line, true );
		$b    = array_search( $phase, $line, true );
		if ( false === $b && self::GRACE === $phase ) {
			$b = array_search( self::FINALIZING, $line, true ); // zero grace has no grace phase
		}
		if ( false === $a || false === $b || $a >= $b ) {
			return array();
		}
		return array_slice( $line, $a + 1, $b - $a );
	}

	/** Cancelling is allowed only before selection is final. */
	public static function cancellable( string $state ): bool {
		return self::can( $state, self::CANCELLED );
	}

	/** Entries still change (orders, refunds) while the round is in these states. */
	public static function accepting_changes( string $state ): bool {
		return in_array( $state, array( self::OPEN, self::GRACE, self::FINALIZING ), true );
	}
}
