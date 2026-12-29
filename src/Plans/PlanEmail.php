<?php
namespace HVACB\Plans;

use HVACB\Notifications\EmailCopy;
use HVACB\Notifications\EmailKit;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the seven plan emails. Every value arrives already formatted for a person (dates as "24 Oct 2027",
 * counts as "1 visit"), so nothing here prints a raw id, timestamp or code. What each says lives in EmailCopy.
 * Kinds: activated, used, expiring, expired, visit_due, visit_overdue, visit_offer.
 */
final class PlanEmail {
	const KINDS = array( 'activated', 'used', 'expiring', 'expired', 'visit_due', 'visit_overdue', 'visit_offer' );

	private static function h( $s ) {
		return function_exists( 'esc_html' ) ? esc_html( (string) $s ) : htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * @param string $kind one of KINDS
	 * @param array  $v name, business, plan, granted (text), left (text), ends (text or ''), booking (reference or ''), link (url or '')
	 * @return array{subject:string,html:string,spec:array}|null html is an EmailKit fragment
	 */
	public static function build( $kind, array $v ) {
		$v   += array( 'ends' => '', 'left' => '', 'plan' => '', 'granted' => '', 'name' => '' );
		$mail = EmailCopy::plan( (string) $kind, $v );
		if ( ! $mail ) {
			return null;
		}
		return array( 'subject' => $mail['subject'], 'html' => EmailKit::fragment( $mail['spec'], EmailCopy::brand( $v ) ), 'spec' => $mail['spec'] );
	}

	/** Which entitlements need an "ends soon" email today: live, balance left, notice days set, not already told. */
	public static function due_for_notice( array $e, $balance, $today ) {
		$days = (int) ( $e['rules']['renewal_notice_days'] ?? 0 );
		if ( $days < 1 || empty( $e['expires_on'] ) || ! empty( $e['notice_sent_at'] ) || $balance < 1 || 'cancelled' === ( $e['status'] ?? '' ) ) {
			return false;
		}
		if ( $e['expires_on'] < $today ) {
			return false;
		}
		$limit = ( new \DateTimeImmutable( $today ) )->modify( '+' . $days . ' days' )->format( 'Y-m-d' );
		return $e['expires_on'] <= $limit;
	}

	/** The daily note to the team: visits that fell due and are still not booked. @param array[] $rows customer, phone, email, plan, visit, due, status */
	public static function team_digest( array $rows, $business ) {
		if ( ! $rows ) {
			return null;
		}
		$html = '<p>' . self::h( __( 'These plan visits are due and not booked yet. Please contact the customers.', 'hvacb' ) ) . '</p><ul>';
		foreach ( $rows as $r ) {
			$html .= '<li><strong>' . self::h( $r['customer'] ) . '</strong> · ' . self::h( $r['plan'] ) . ' · ' . self::h( sprintf( __( 'visit %s, due %s', 'hvacb' ), $r['visit'], $r['due'] ) )
				. ( 'missed' === $r['status'] ? ' · ' . self::h( __( 'overdue', 'hvacb' ) ) : '' )
				. ' · ' . self::h( trim( $r['phone'] . ' ' . $r['email'] ) ) . '</li>';
		}
		return array( 'subject' => sprintf( __( 'Plan visits to follow up (%d)', 'hvacb' ), count( $rows ) ), 'html' => $html . '</ul><p>' . self::h( $business ) . '</p>' );
	}
}
