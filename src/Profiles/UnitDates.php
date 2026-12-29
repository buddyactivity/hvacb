<?php
namespace HVACB\Profiles;

use HVACB\Marketing\CampaignBuilder;
use HVACB\Marketing\EmailBrand;
use HVACB\Marketing\EngagementCoordinator;
use HVACB\Marketing\EngagementLedger;
use HVACB\Marketing\EngagementTriggers;
use HVACB\Marketing\ServiceReminderOptOut;
use HVACB\Notifications\TransactionalLayout;

defined( 'ABSPATH' ) || exit;

/**
 * Dates kept on a unit (insurance, emissions test, maker warranty, vaccination). The owner always gets
 * a list to call from; emails to customers go out only when the owner switches them on.
 */
final class UnitDates {
	const MAX_PER_RUN = 50;

	/** @return array[] email, name, field, label, date, soonest first */
	public static function coming( int $days ): array {
		$type = ProfileSettings::type();
		if ( ! $type ) {
			return array();
		}
		$today = current_time( 'Y-m-d' );
		$out   = array();
		foreach ( ProfileStore::dated( $type ) as $p ) {
			foreach ( ProfileRules::coming( $type, $p['values'], $today, $days ) as $field => $date ) {
				$out[] = array( 'profile' => (int) $p['id'], 'email' => (string) $p['owner_email'], 'name' => ProfileRules::name( $type, (string) $p['label'], ProfileRules::flat( $p['values'] ) ),
					'field' => $field, 'label' => (string) $type['fields'][ $field ]['label'], 'date' => $date );
			}
		}
		usort( $out, static function ( $a, $b ) { return strcmp( $a['date'], $b['date'] ); } );
		return $out;
	}

	/** Daily. One email per customer, each date mentioned once. */
	public static function run(): void {
		$s = ProfileSettings::get();
		if ( empty( $s['remind'] ) ) {
			return;
		}
		$by = array();
		foreach ( self::coming( (int) $s['lead_days'] ) as $row ) {
			$key = EngagementTriggers::dedupe_key( 'repeat_bookings', array( 'unitdate', $row['profile'], $row['field'], $row['date'] ) );
			if ( '' !== $key && ! EngagementLedger::sent( $key ) ) {
				$by[ strtolower( $row['email'] ) ][ $key ] = $row;
			}
		}
		$sent = 0;
		foreach ( $by as $email => $rows ) {
			if ( $sent >= self::MAX_PER_RUN ) {
				break;
			}
			if ( ! is_email( $email ) || ServiceReminderOptOut::opted_out( $email ) || EngagementCoordinator::marketing_recovery_pause( $email ) ) {
				continue;
			}
			$mine = array();
			foreach ( $rows as $key => $row ) {
				// Claim before sending: a missed reminder is safer than a repeated one.
				if ( EngagementLedger::claim( $key, 'repeat_bookings', __( 'Date reminder sent', 'hvacb' ) ) ) {
					$mine[] = $row;
				}
			}
			if ( $mine ) {
				self::send( $email, $mine );
				++$sent;
			}
		}
	}

	private static function send( string $email, array $rows ): void {
		$brand   = CampaignBuilder::brand();
		$colour  = EmailBrand::hex( (string) ( $brand['color'] ?? '' ) ) ?: EmailBrand::FALLBACK;
		$subject = 1 === count( $rows )
			/* translators: %s: unit name */
			? sprintf( __( 'Reminder: %s', 'hvacb' ), $rows[0]['name'] )
			: __( 'Dates coming up', 'hvacb' );
		$list = '';
		foreach ( $rows as $r ) {
			$list .= '<li style="margin:0 0 6px"><strong>' . esc_html( $r['name'] ) . '</strong>: ' . esc_html( $r['label'] . ' ' . mysql2date( get_option( 'date_format' ), $r['date'] ) ) . '</li>';
		}
		$optout = ServiceReminderOptOut::link( $email, 'reminders' );
		$body   = '<p>' . esc_html__( 'A reminder from your records with us:', 'hvacb' ) . '</p><ul>' . $list . '</ul>'
			. '<p><a href="' . esc_url( (string) ( $brand['book_url'] ?? home_url( '/' ) ) ) . '" style="display:inline-block;background:' . esc_attr( $colour ) . ';color:' . esc_attr( EmailBrand::on_color( $colour ) ) . ';font-weight:700;text-decoration:none;padding:14px 28px;border-radius:12px">' . esc_html__( 'Book now', 'hvacb' ) . '</a></p>'
			. ( '' !== $optout ? '<p style="font-size:14px;color:#6b7280"><a href="' . esc_url( $optout ) . '" style="color:#6b7280">' . esc_html__( 'Stop these reminders', 'hvacb' ) . '</a></p>' : '' );
		wp_mail( $email, $subject, TransactionalLayout::wrap( $brand, $subject, $body ), array( 'Content-Type: text/html; charset=UTF-8' ) );
	}
}
