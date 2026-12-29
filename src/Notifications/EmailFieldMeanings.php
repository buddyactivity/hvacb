<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Event-correct descriptions for the six shared text fields.
 *
 * The set of allowed fields is unchanged (it still comes from EmailRequestDesign::fields());
 * only the explanation the designer reads is made specific to the event, so a "completed"
 * email is never described as an "unconfirmed request".
 */
final class EmailFieldMeanings {
	/** @return array<string,string> field name => meaning for this email */
	public static function fields( string $key ): array {
		$fields = EmailRequestDesign::fields();
		$about  = self::about( $key );
		if ( null === $about ) { return $fields; // request and enquiry keep their original wording
		}
		$fields['customer.name']       = 'First name or full name of the customer this email is sent to';
		$fields['booking.reference']   = 'Public reference of ' . $about['ref'] . ' that the customer can quote (never an internal id)';
		$fields['booking.services']    = $about['services'] . ' (may be absent; leave the line out when empty)';
		$fields['business.phone']      = 'Business contact number. Show it as text beside any call button (may be absent)';
		$fields['terminology.booking'] = 'The business\'s own word for a booking, for example Service Request. Use it instead of the word booking';
		return $fields;
	}

	/** @return array{ref:string,services:string}|null */
	private static function about( string $key ): ?array {
		switch ( $key ) {
			case 'booking.request_received':
			case 'booking.enquiry_received':
				return null;
			case 'booking.declined':
				return array( 'ref' => 'the declined request', 'services' => 'Services that were requested' );
			case 'booking.cancelled':
				return array( 'ref' => 'the cancelled booking', 'services' => 'Services on the cancelled booking' );
			case 'booking.completed':
				return array( 'ref' => 'the completed visit', 'services' => 'Services that were carried out' );
			case 'booking.no_show':
				return array( 'ref' => 'the missed appointment', 'services' => 'Services booked for the missed appointment' );
			case 'booking.reminder_24h':
			case 'booking.reminder_same_day':
				return array( 'ref' => 'the confirmed upcoming appointment', 'services' => 'Services booked for this appointment' );
			case 'booking.rescheduled':
				return array( 'ref' => 'the rescheduled booking', 'services' => 'Services on the rescheduled booking' );
			case 'booking.confirmed':
				return array( 'ref' => 'the confirmed booking', 'services' => 'Confirmed service line descriptions' );
			default:
				return array( 'ref' => 'the booking this notice is about', 'services' => 'Services on that booking' );
		}
	}
}
