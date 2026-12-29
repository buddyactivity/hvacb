<?php
/**
 * Adds "Add to calendar" and "Send your booking on WhatsApp" links, and a calendar (.ics) attachment,
 * to the booking emails. Works through the existing `hvacb_booking_email` filter, so BookingMail is unchanged.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\CalendarLinks;
use HVACB\Booking\WhatsAppShare;
use HVACB\Storefront\Brand;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

final class BookingMailExtras {

	private const CALENDAR_KINDS = array( 'confirmed', 'rescheduled' );
	private const WHATSAPP_KINDS = array( 'confirmed', 'request_received' );

	public static function register(): void {
		add_filter( 'hvacb_booking_email', array( __CLASS__, 'filter' ), 999, 3 );
	}

	/**
	 * @param mixed $mail
	 * @return mixed
	 */
	public static function filter( $mail, $kind = '', $b = array() ) {
		if ( ! is_array( $mail ) || empty( $mail['html'] ) || ! is_array( $b ) || empty( $b['id'] ) ) {
			return $mail;
		}
		try {
			$kind  = (string) $kind;
			$brand = Brand::get();
			$items = ( new BookingRepository() )->items( (int) $b['id'] );
			$names = implode( ', ', array_map( static function ( $i ) {
				return (string) $i['product_name'];
			}, $items ) );
			$unit  = \HVACB\Profiles\ProfileService::booking_label( (int) $b['id'] );
			if ( '' !== $unit ) {
				$names .= ' (' . $unit . ')';
			}
			$where = 'customer' === ( $b['service_location'] ?? '' ) ? self::customer_address( $b ) : (string) ( $brand['address'] ?? '' );
			$start = ! empty( $b['starts_at_utc'] ) ? strtotime( $b['starts_at_utc'] . ' UTC' ) : 0;
			$end   = ! empty( $b['ends_at_utc'] ) ? strtotime( $b['ends_at_utc'] . ' UTC' ) : 0;
			if ( $start && $end <= $start ) {
				$end = $start + HOUR_IN_SECONDS;
			}
			$links = array();
			$ics   = '';
			if ( $start && in_array( $kind, self::CALENDAR_KINDS, true ) ) {
				$title   = trim( $names . ( '' !== $names && ! empty( $brand['name'] ) ? ' - ' : '' ) . (string) ( $brand['name'] ?? '' ) );
				$details = 'Booking ' . (string) $b['booking_id'];
				$tz      = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : '';
				$tz      = ( false !== strpos( $tz, '/' ) ) ? $tz : '';
				$links[] = array( 'Add to Google Calendar', CalendarLinks::google( $title, $start, $end, $where, $details, $tz ) );
				$ics     = CalendarLinks::ics( (string) $b['booking_id'] . '@' . wp_parse_url( home_url(), PHP_URL_HOST ), $title, $start, $end, $where, $details );
			}
			if ( in_array( $kind, self::WHATSAPP_KINDS, true ) && WhatsAppShare::enabled() ) {
				$cur   = (string) $b['currency'];
				$staff = '';
				if ( ! empty( $b['staff_id'] ) ) {
					global $wpdb;
					$staff = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . $wpdb->prefix . 'hvacb_staff WHERE id = %d', (int) $b['staff_id'] ) );
				}
				$msg = WhatsAppShare::render( WhatsAppShare::template(), array(
					'business'  => (string) ( $brand['name'] ?? '' ),
					'name'      => (string) $b['customer_name'],
					'reference' => (string) $b['booking_id'],
					'services'  => $names,
					'when'      => $start ? wp_date( 'D j M Y, g:i a', $start ) : '',
					'staff'     => $staff,
					'where'     => $where,
					'total'     => Currency::format( (int) $b['total_minor'], $cur ),
					'payment'   => '',
				) );
				$links[] = array( 'Send your booking details on WhatsApp', WhatsAppShare::link( WhatsAppShare::number(), $msg ) );
			}
			if ( ! $links ) {
				return $mail;
			}
			$html = '<table role="presentation" align="center" width="100%" style="max-width:600px;margin:0 auto"><tr><td style="padding:8px 32px 28px;text-align:center;font-family:Arial,sans-serif">';
			foreach ( $links as $l ) {
				$html .= '<a href="' . esc_url( $l[1] ) . '" style="display:inline-block;margin:4px;padding:12px 20px;border-radius:10px;background:#0B1B3A;color:#ffffff;font-size:14px;font-weight:700;text-decoration:none">' . esc_html( $l[0] ) . '</a>';
			}
			$html .= '</td></tr></table>';
			$mail['html'] = ( false !== strripos( $mail['html'], '</body>' ) )
				? substr_replace( $mail['html'], $html, (int) strripos( $mail['html'], '</body>' ), 0 )
				: $mail['html'] . $html;
			if ( '' !== $ics ) {
				$hook = null;
				$hook = static function ( $phpmailer ) use ( $ics, &$hook ) {
					remove_action( 'phpmailer_init', $hook );
					try {
						$phpmailer->addStringAttachment( $ics, 'booking.ics', 'base64', 'text/calendar; charset=utf-8; method=PUBLISH' );
					} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
					}
				};
				add_action( 'phpmailer_init', $hook );
			}
		} catch ( \Throwable $e ) {
			return $mail; // extras must never stop the booking email
		}
		return $mail;
	}

	private static function customer_address( array $b ): string {
		$a = json_decode( (string) ( $b['service_address'] ?? '' ), true );
		return is_array( $a ) ? implode( ', ', array_filter( array( $a['address_line1'] ?? '', $a['city'] ?? '', $a['postal_code'] ?? '' ) ) ) : '';
	}
}
