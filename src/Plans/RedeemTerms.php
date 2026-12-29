<?php
namespace HVACB\Plans;

use HVACB\Core\TerminologyRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * The words for a plan's redemption rules, in the business's own terminology and the site's date and time format.
 * The rules themselves live in RedeemRules (pure); this class only writes them out for customers and the owner.
 */
final class RedeemTerms {

	/** ISO weekday (1 = Monday ... 7 = Sunday) => short name in the site language. */
	public static function day_names(): array {
		global $wp_locale;
		$out = array();
		for ( $n = 1; $n <= 7; $n++ ) {
			$out[ $n ] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $n % 7 ) );
		}
		return $out;
	}

	/** "HH:MM" in the site's time format. */
	public static function time( string $hm ): string {
		$ts = strtotime( '2000-01-01 ' . substr( $hm, 0, 5 ) . ':00 UTC' );
		return $ts ? wp_date( (string) get_option( 'time_format', 'g:i a' ), $ts, new \DateTimeZone( 'UTC' ) ) : $hm;
	}

	/** One text per window, for example "Mon-Fri, 12:00 pm to 3:00 pm". */
	public static function windows( array $r ): array {
		return RedeemRules::window_texts( $r, self::day_names(), array( __CLASS__, 'time' ), __( 'any time', 'hvacb' ), __( 'to', 'hvacb' ) );
	}

	private static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
	}

	/** "Up to 1 booking per day" / "Up to 2 bookings every 30 days". */
	public static function period_text( array $r ): string {
		$n    = (int) $r['period_uses'];
		$days = (int) $r['period_days'];
		$word = self::lower( 1 === $n ? TerminologyRegistry::singular( 'booking' ) : TerminologyRegistry::plural( 'booking' ) );
		if ( 1 === $days ) {
			/* translators: 1: number, 2: booking word */
			return sprintf( __( 'Up to %1$d %2$s per day', 'hvacb' ), $n, $word );
		}
		/* translators: 1: number, 2: booking word, 3: number of days */
		return sprintf( __( 'Up to %1$d %2$s every %3$d days', 'hvacb' ), $n, $word, $days );
	}

	/** Shown when a plan is not valid at the chosen time. */
	public static function window_message( array $r, bool $scheduled ): string {
		$valid = implode( '; ', self::windows( $r ) );
		/* translators: %s: when the plan can be used, for example "Mon-Fri, 12:00 pm to 3:00 pm" */
		$head = sprintf( __( 'Valid %s.', 'hvacb' ), $valid );
		return $head . ' ' . ( $scheduled ? __( 'Choose a time in that window.', 'hvacb' ) : __( 'Please book then.', 'hvacb' ) );
	}

	public static function period_message( array $r ): string {
		/* translators: %s: the limit, for example "Up to 1 booking per day" */
		return sprintf( __( '%s on this plan. Choose another day.', 'hvacb' ), self::period_text( $r ) );
	}

	/**
	 * The rules as short lines for the plan card. Empty when the plan has no limits.
	 *
	 * @param string $one  the plan's unit word, singular ("visit")
	 * @param string $many the plan's unit word, plural ("visits")
	 * @return string[]
	 */
	public static function lines( array $r, string $one, string $many ): array {
		$out = array();
		$one = self::lower( $one );
		if ( 'booking' === $r['basis'] ) {
			/* translators: 1: unit word, 2: booking word */
			$out[] = sprintf( __( 'One %1$s covers the whole %2$s.', 'hvacb' ), $one, self::lower( TerminologyRegistry::singular( 'booking' ) ) );
		} elseif ( 'line' === $r['basis'] ) {
			/* translators: 1: unit word, 2: service word */
			$out[] = sprintf( __( 'One %1$s covers each %2$s once, however many you book.', 'hvacb' ), $one, self::lower( TerminologyRegistry::singular( 'service' ) ) );
		}
		if ( 'booking' !== $r['basis'] && (int) $r['max_units'] > 0 ) {
			/* translators: 1: number, 2: unit word (plural), 3: booking word */
			$out[] = sprintf( __( 'Up to %1$d %2$s per %3$s.', 'hvacb' ), (int) $r['max_units'], self::lower( 1 === (int) $r['max_units'] ? $one : $many ), self::lower( TerminologyRegistry::singular( 'booking' ) ) );
		}
		if ( (int) $r['period_uses'] > 0 ) {
			$out[] = self::period_text( $r ) . '.';
		}
		if ( ! empty( $r['windows'] ) ) {
			/* translators: %s: when the plan can be used */
			$out[] = sprintf( __( 'Valid %s.', 'hvacb' ), implode( '; ', self::windows( $r ) ) );
		}
		return $out;
	}
}
