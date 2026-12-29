<?php
/**
 * Builds "Add to calendar" links: a Google Calendar URL and an RFC 5545 .ics file.
 * Pure (no WordPress calls) so it can be unit tested.
 *
 * @package HVACB
 */

namespace HVACB\Booking;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

final class CalendarLinks {

	/** Google Calendar "template" URL. Times are UTC unix timestamps. */
	public static function google( string $title, int $start, int $end, string $where = '', string $details = '', string $tz = '' ): string {
		$args = array(
			'action'   => 'TEMPLATE',
			'text'     => $title,
			'dates'    => gmdate( 'Ymd\THis\Z', $start ) . '/' . gmdate( 'Ymd\THis\Z', $end ),
			'details'  => $details,
			'location' => $where,
		);
		if ( '' !== $tz ) {
			$args['ctz'] = $tz;
		}
		return 'https://calendar.google.com/calendar/render?' . str_replace( '%2F', '/', http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/** Escape a TEXT value per RFC 5545. */
	public static function esc( string $s ): string {
		$s = str_replace( array( "\\", ';', ',' ), array( "\\\\", '\;', '\,' ), $s );
		return str_replace( array( "\r\n", "\r", "\n" ), '\n', $s );
	}

	/** Fold a content line at 75 octets without splitting a UTF-8 character. */
	public static function fold( string $line ): string {
		$out   = '';
		$limit = 75;
		while ( strlen( $line ) > $limit ) {
			$cut = $limit;
			while ( $cut > 0 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) {
				--$cut;
			}
			$out  .= substr( $line, 0, $cut ) . "\r\n ";
			$line  = substr( $line, $cut );
			$limit = 74;
		}
		return $out . $line;
	}

	/** A complete one-event calendar file (CRLF line endings). */
	public static function ics( string $uid, string $title, int $start, int $end, string $where = '', string $details = '', ?int $now = null, string $alarm = 'Booking reminder' ): string {
		$now   = $now ?? time();
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//HVACB//Booking//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . self::esc( $uid ),
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z', $now ),
			'DTSTART:' . gmdate( 'Ymd\THis\Z', $start ),
			'DTEND:' . gmdate( 'Ymd\THis\Z', $end ),
			'SUMMARY:' . self::esc( $title ),
		);
		if ( '' !== $where ) {
			$lines[] = 'LOCATION:' . self::esc( $where );
		}
		if ( '' !== $details ) {
			$lines[] = 'DESCRIPTION:' . self::esc( $details );
		}
		$lines[] = 'BEGIN:VALARM';
		$lines[] = 'ACTION:DISPLAY';
		$lines[] = 'TRIGGER:-PT60M';
		$lines[] = 'DESCRIPTION:' . self::esc( $alarm );
		$lines[] = 'END:VALARM';
		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( self::class, 'fold' ), $lines ) ) . "\r\n";
	}
}
