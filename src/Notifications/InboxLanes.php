<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: which lane an inbox row belongs to, what its one primary action is, and
 * how urgent it looks. Built on the SAME next-step keys as Booking\NextStep and
 * the booking screen, so the Inbox never suggests a step the booking does not.
 *
 * No database, no WordPress, no translation at this level: the page and the REST
 * layer translate the labels this returns.
 */
final class InboxLanes {

	const LANE_NEEDS   = 'needs';
	const LANE_UPDATES = 'updates';
	const LANE_EARLIER = 'earlier';
	const LANE_ISSUES  = 'issues';

	/** A row older than this, with nothing to do, drops out of Updates. */
	const RECENT_DAYS = 7;

	/** Lane keys in display order. */
	public static function lanes(): array {
		return array( self::LANE_NEEDS, self::LANE_UPDATES, self::LANE_EARLIER, self::LANE_ISSUES );
	}

	public static function lane_label( string $lane ): string {
		$map = array(
			self::LANE_NEEDS   => 'Needs you',
			self::LANE_UPDATES => 'Updates',
			self::LANE_EARLIER => 'Earlier',
			self::LANE_ISSUES  => 'Customer issues',
		);
		return $map[ $lane ] ?? 'Updates';
	}

	/**
	 * Next-step keys that are real work for the business, in priority order.
	 * 'assign' is ours: NextStep has no such key, because a booking with nobody
	 * on it is still "review" to the booking screen.
	 */
	public static function action_keys(): array {
		return array( 'recheck', 'verify_payment', 'prepare_quote', 'convert_quote', 'review_request', 'remaining_payment', 'assign', 'in_progress' );
	}

	/** The lane a booking row belongs to. */
	public static function lane_for( string $step, bool $needs_assignment, int $age_days ): string {
		if ( 'closed' === $step ) {
			return self::LANE_EARLIER;
		}
		if ( in_array( $step, self::action_keys(), true ) ) {
			return self::LANE_NEEDS;
		}
		if ( $needs_assignment ) {
			return self::LANE_NEEDS;
		}
		return $age_days > self::RECENT_DAYS ? self::LANE_EARLIER : self::LANE_UPDATES;
	}

	/**
	 * The step to show, which is the booking's own next step unless nobody is
	 * assigned to work that still has to happen.
	 */
	public static function step_for( string $step, bool $needs_assignment ): string {
		if ( $needs_assignment && in_array( $step, array( 'review', 'manage_work', 'await_quote' ), true ) ) {
			return 'assign';
		}
		return $step;
	}

	/** The one primary verb on the row. */
	public static function action_label( string $step ): string {
		$map = array(
			'recheck'           => 'Recheck the order',
			'verify_payment'    => 'Verify payment',
			'prepare_quote'     => 'Send quote',
			'convert_quote'     => 'Create the order',
			'await_quote'       => 'Open quotation',
			'review_request'    => 'Confirm booking',
			'remaining_payment' => 'Request balance',
			'assign'            => 'Assign someone',
			'in_progress'       => 'Mark completed',
			'manage_work'       => 'Open the work',
			'closed'            => 'Open booking',
			'review'            => 'Open booking',
		);
		return $map[ $step ] ?? 'Open booking';
	}

	/** What the row is waiting on, in the owner's words. */
	public static function status_label( string $step ): string {
		$map = array(
			'recheck'           => 'Order needs a recheck',
			'verify_payment'    => 'Payment to check',
			'prepare_quote'     => 'Quote not sent',
			'convert_quote'     => 'Approved, no order yet',
			'await_quote'       => 'Waiting on the customer',
			'review_request'    => 'Needs confirming',
			'remaining_payment' => 'Balance due',
			'assign'            => 'Nobody assigned',
			'in_progress'       => 'Work in progress',
			'manage_work'       => 'Scheduled',
			'closed'            => 'Closed',
			'review'            => 'No action needed',
		);
		return $map[ $step ] ?? 'No action needed';
	}

	/**
	 * Visual weight: 'bad' for money and broken links, 'warn' for work waiting on
	 * the business, 'good' for settled, 'muted' for the rest.
	 */
	public static function tone( string $step ): string {
		if ( in_array( $step, array( 'recheck', 'verify_payment' ), true ) ) {
			return 'bad';
		}
		if ( in_array( $step, array( 'prepare_quote', 'convert_quote', 'review_request', 'remaining_payment', 'assign' ), true ) ) {
			return 'warn';
		}
		if ( in_array( $step, array( 'closed', 'review' ), true ) ) {
			return 'muted';
		}
		return 'good';
	}

	/**
	 * How long this has been waiting, as a short human string. Only rows in the
	 * Needs you lane age: a closed job waiting a year is not a problem.
	 */
	public static function age_label( int $seconds ): string {
		$seconds = max( 0, $seconds );
		if ( $seconds < 3600 ) {
			$minutes = (int) floor( $seconds / 60 );
			return $minutes < 1 ? 'Just now' : 'Waiting ' . $minutes . 'm';
		}
		if ( $seconds < 86400 ) {
			return 'Waiting ' . (int) floor( $seconds / 3600 ) . 'h';
		}
		$days  = (int) floor( $seconds / 86400 );
		$hours = (int) floor( ( $seconds % 86400 ) / 3600 );
		return $hours > 0 ? 'Waiting ' . $days . 'd ' . $hours . 'h' : 'Waiting ' . $days . 'd';
	}

	/** Past a day of waiting the age is called out, which is the speed-to-lead signal. */
	public static function age_is_late( int $seconds ): bool {
		return $seconds >= 86400;
	}

	/** Allowed snooze windows, in hours. */
	public static function snooze_hours(): array {
		return array( 1, 4, 24, 72 );
	}


	public static function valid_snooze( int $hours ): bool {
		return in_array( $hours, self::snooze_hours(), true );
	}
}
