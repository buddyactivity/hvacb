<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || exit;

/** Opening hours as the storefront prints them. The rules live in HoursRules. */
final class Hours {
	/** "7:00 PM" in the site's time format. */
	public static function label( $hhmm ): string {
		$dt = \DateTime::createFromFormat( 'H:i', (string) $hhmm, wp_timezone() );
		return $dt ? wp_date( get_option( 'time_format', 'g:i A' ), $dt->getTimestamp(), wp_timezone() ) : (string) $hhmm;
	}

	/** @return array{known:bool,open:bool,text:string,week:array} `week` lists {day,label,closed,text} for the Contact page. */
	public static function status(): array {
		$hours = Settings::get( 'hours', HoursRules::defaults() );
		$out   = array( 'known' => false, 'open' => false, 'text' => '', 'week' => array() );
		if ( empty( $hours['enabled'] ) ) {
			return $out;
		}
		foreach ( HoursRules::DAYS as $key => $label ) {
			$d      = $hours['days'][ $key ];
			$closed = ! empty( $d['closed'] );
			$out['week'][] = array(
				'day' => $key, 'label' => __( $label, 'hvacb' ), 'closed' => $closed, // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
				'text' => $closed ? __( 'Closed', 'hvacb' ) : self::label( $d['open'] ) . ' – ' . self::label( $d['close'] ),
			);
		}
		$now = current_datetime();
		$st  = HoursRules::status( $hours, strtolower( substr( $now->format( 'D' ), 0, 3 ) ), (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' ) );
		$out['known'] = $st['known'];
		$out['open']  = $st['open'];
		switch ( $st['state'] ) {
			case 'open':
				/* translators: %s: closing time */
				$out['text'] = sprintf( __( 'Open now · closes %s', 'hvacb' ), self::label( $st['time'] ) );
				break;
			case 'opens_later':
				/* translators: %s: opening time */
				$out['text'] = sprintf( __( 'Closed · opens %s', 'hvacb' ), self::label( $st['time'] ) );
				break;
			case 'closed_today':
				$out['text'] = __( 'Closed today', 'hvacb' );
				break;
			default:
				$out['text'] = __( 'Closed now', 'hvacb' );
		}
		return $out;
	}
}
