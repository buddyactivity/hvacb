<?php
namespace HVACB\Account;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: how a customer's own bookings are grouped and worded on "My account".
 * Customer words only. Never returns staff notes, phones or internal states. Addresses go only to the customer who proved the email.
 */
final class AccountRules {
	/** Rows still being created, or that never became a booking, are not shown. */
	public static function visible( array $b ): bool {
		return empty( $b['is_test'] ) && ! in_array( (string) ( $b['status'] ?? '' ), array( 'pending', 'failed' ), true );
	}

	/** @return array{0:string,1:string} key, tone */
	public static function status( array $b, string $today ): array {
		if ( 'cancelled' === ( $b['status'] ?? '' ) ) {
			return array( 'declined' === ( $b['confirmation_status'] ?? '' ) ? 'declined' : 'cancelled', 'muted' );
		}
		$done = (string) ( $b['fulfilment_status'] ?? '' );
		if ( 'completed' === $done ) { return array( 'completed', 'good' ); }
		if ( 'no_show' === $done ) { return array( 'missed', 'muted' ); }
		if ( 'in_progress' === $done ) { return array( 'in_progress', 'info' ); }
		if ( 'awaiting_payment' === ( $b['status'] ?? '' ) ) { return array( 'awaiting_payment', 'warn' ); }
		$date = (string) ( $b['appointment_date'] ?? '' );
		if ( '' !== $date && $date < $today ) { return array( 'awaiting_update', 'muted' ); }
		if ( ! empty( $b['is_enquiry'] ) ) { return array( 'enquiry', 'info' ); }
		if ( 'requested' === ( $b['confirmation_status'] ?? '' ) ) { return array( 'waiting', 'warn' ); }
		return array( 'confirmed', 'info' );
	}

	public static function is_upcoming( string $status ): bool {
		return in_array( $status, array( 'confirmed', 'waiting', 'enquiry', 'in_progress', 'awaiting_payment' ), true );
	}

	/** Money still to pay, in minor units; 0 when nothing should be asked for. */
	public static function due( array $b ): int {
		if ( 'cancelled' === ( $b['status'] ?? '' ) || ! empty( $b['is_enquiry'] ) || 'no_show' === ( $b['fulfilment_status'] ?? '' ) ) { return 0; }
		if ( in_array( (string) ( $b['payment_state'] ?? '' ), array( 'paid', 'refunded', 'part_refunded' ), true ) ) { return 0; }
		return max( 0, (int) ( $b['total_minor'] ?? 0 ) - (int) ( $b['paid_minor'] ?? 0 ) );
	}

	/**
	 * Upcoming soonest first (undated first), past newest first.
	 *
	 * @param array[] $rows booking rows
	 * @return array{upcoming:array[],past:array[]} each entry: row, status, tone
	 */
	public static function split( array $rows, string $today ): array {
		$out = array( 'upcoming' => array(), 'past' => array() );
		foreach ( $rows as $b ) {
			if ( ! self::visible( $b ) ) { continue; }
			list( $status, $tone ) = self::status( $b, $today );
			$out[ self::is_upcoming( $status ) ? 'upcoming' : 'past' ][] = array( 'row' => $b, 'status' => $status, 'tone' => $tone );
		}
		$when = static function ( array $e ): string {
			$r = $e['row'];
			return (string) ( $r['appointment_date'] ?? '' ) . ' ' . (string) ( $r['appointment_start_time'] ?? '' );
		};
		usort( $out['upcoming'], static function ( $x, $y ) use ( $when ) { return strcmp( $when( $x ), $when( $y ) ); } );
		usort( $out['past'], static function ( $x, $y ) {
			return strcmp( (string) ( $y['row']['appointment_date'] ?? $y['row']['created_at'] ?? '' ), (string) ( $x['row']['appointment_date'] ?? $x['row']['created_at'] ?? '' ) );
		} );
		return $out;
	}

	/** Bookings are shown only to a customer who proved this exact email with a code. */
	public static function proved( string $proved, string $email ): bool {
		return '' !== $email && 0 === strcasecmp( $proved, $email );
	}

	/**
	 * Whole points a booking is expected to earn once the service is done, from the owner's earning rule; 0 when none.
	 * Customer-facing "about": the real award is made by the server when the order settles.
	 *
	 * @param array $cfg      earning_mode, earning_percentage, booking_points, earning_variations
	 * @param int[] $variants variation ids on the booking
	 */
	public static function expected_points( array $b, array $cfg, array $variants, bool $sells_plan ): int {
		if ( $sells_plan || ! empty( $b['is_enquiry'] ) || 'cancelled' === ( $b['status'] ?? '' ) ) {
			return 0;
		}
		$only = array_map( 'intval', (array) ( $cfg['earning_variations'] ?? array() ) );
		if ( $only && ! array_intersect( $only, array_map( 'intval', $variants ) ) ) {
			return 0;
		}
		if ( 'percentage' === ( $cfg['earning_mode'] ?? '' ) ) {
			return \HVACB\Loyalty\PointsMath::earned_percent( (int) ( $b['total_minor'] ?? 0 ), (int) ( $b['tax_minor'] ?? 0 ), (float) ( $cfg['earning_percentage'] ?? 0 ) );
		}
		return max( 0, (int) ( $cfg['booking_points'] ?? 0 ) );
	}

	/** @return array{0:string,1:string} customer word and tone for the payment of one booking */
	public static function pay_word( array $b ): array {
		$state = (string) ( $b['payment_state'] ?? '' );
		if ( 'refunded' === $state ) { return array( 'Refunded', 'muted' ); }
		if ( 'part_refunded' === $state ) { return array( 'Partly refunded', 'info' ); }
		if ( 'paid' === $state || ( (int) ( $b['total_minor'] ?? 0 ) > 0 && (int) ( $b['paid_minor'] ?? 0 ) >= (int) ( $b['total_minor'] ?? 0 ) ) ) { return array( 'Paid', 'good' ); }
		if ( (int) ( $b['paid_minor'] ?? 0 ) > 0 ) { return array( 'Part paid', 'warn' ); }
		return array( 'Unpaid', 'warn' );
	}

	/** Bookings worth listing under Payments: a priced booking that is not a cancelled one with nothing paid. */
	public static function has_payment( array $b ): bool {
		if ( ! self::visible( $b ) || ! empty( $b['is_enquiry'] ) || (int) ( $b['total_minor'] ?? 0 ) < 1 ) { return false; }
		return ! ( 'cancelled' === ( $b['status'] ?? '' ) && (int) ( $b['paid_minor'] ?? 0 ) < 1 );
	}

	/**
	 * The customer's saved addresses from the store (FluentCart), newest first, each once.
	 * An address saved as both service and billing is listed once as "Service and billing".
	 *
	 * @param array[] $rows fct_customer_addresses rows (type, address_1, address_2, city, state, postcode, country), newest first
	 * @return array[] each: kind (service|billing|both), label, line, address (booking form fields)
	 */
	public static function saved_addresses( array $rows, int $limit = 6 ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$a = array(
				'address_line1' => trim( (string) ( $r['address_1'] ?? '' ) ), 'address_line2' => trim( (string) ( $r['address_2'] ?? '' ) ),
				'city' => trim( (string) ( $r['city'] ?? '' ) ), 'state' => trim( (string) ( $r['state'] ?? '' ) ),
				'postal_code' => trim( (string) ( $r['postcode'] ?? '' ) ), 'country' => strtoupper( trim( (string) ( $r['country'] ?? '' ) ) ),
			);
			if ( '' === $a['address_line1'] ) { continue; }
			$kind = 'billing' === ( $r['type'] ?? '' ) ? 'billing' : 'service';
			$line = implode( ', ', array_filter( array( $a['address_line1'], $a['address_line2'], $a['city'], $a['state'], $a['postal_code'] ), 'strlen' ) );
			$key  = strtolower( $line );
			if ( isset( $out[ $key ] ) ) {
				if ( $out[ $key ]['kind'] !== $kind ) { $out[ $key ]['kind'] = 'both'; }
				continue;
			}
			$out[ $key ] = array( 'kind' => $kind, 'line' => $line, 'address' => $a );
		}
		$labels = array( 'service' => __( 'Service address', 'hvacb' ), 'billing' => __( 'Billing address', 'hvacb' ), 'both' => __( 'Service and billing', 'hvacb' ) );
		$list   = array();
		foreach ( array_slice( array_values( $out ), 0, $limit ) as $x ) {
			$x['label'] = $labels[ $x['kind'] ];
			$list[]     = $x;
		}
		return $list;
	}
}
