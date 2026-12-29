<?php
namespace HVACB\Profiles;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingRules;

defined( 'ABSPATH' ) || exit;

final class ProfileService {
	const MAX_UNITS = 10;

	/** One slot per unit of every service line that asks. @return array<string,array> keyed "variant:unit" */
	public static function slots( array $items ): array {
		$out   = array();
		$count = array();
		foreach ( $items as $i ) {
			$pid = (int) ( $i['product_id'] ?? 0 );
			$vid = (int) ( $i['variant_id'] ?? 0 );
			if ( ! $pid || ! $vid || 'none' === ProfileSettings::ask( $pid ) ) {
				continue;
			}
			for ( $n = 0; $n < (int) ( $i['quantity'] ?? 1 ); $n++ ) {
				$unit = $count[ $vid ] ?? 0;
				if ( $unit >= self::MAX_UNITS ) {
					break;
				}
				$count[ $vid ]            = $unit + 1;
				$out[ $vid . ':' . $unit ] = array( 'product_id' => $pid, 'variant_id' => $vid, 'unit' => $unit, 'name' => (string) ( $i['product_name'] ?? '' ) );
			}
		}
		return $out;
	}

	public static function has_owner( array $b ): bool {
		$email = (string) ( $b['customer_email'] ?? '' );
		return is_email( $email ) && ! BookingRules::is_sentinel( $email );
	}

	/** Keep what was said at booking time. No profile is created here. */
	public static function capture( array $booking, array $choices, string $by ): void {
		$type = ProfileSettings::type();
		if ( ! $type || ! self::has_owner( $booking ) ) {
			return;
		}
		$slots = self::slots( ( new BookingRepository() )->items( (int) $booking['id'] ) );
		foreach ( $slots as $key => $slot ) {
			$c      = (array) ( $choices[ $key ] ?? array() );
			$id     = (int) ( $c['id'] ?? 0 );
			$mine   = $id ? ProfileStore::find( $id ) : null;
			$id     = $mine && 0 === strcasecmp( $mine['owner_email'], (string) $booking['customer_email'] ) && $mine['type'] === $type['key'] ? $id : 0;
			$said   = ProfileRules::clean( $type, $c['values'] ?? array() );
			if ( 'customer' === $by ) { // a customer may only say what the booking sheet asks
				$said = array_intersect_key( $said, array_filter( $type['fields'], static function ( $f ) { return ! empty( $f['capture'] ); } ) );
			}
			$values = ProfileRules::merge( array(), $said, $by );
			$new    = ! $id && ! empty( $c['new'] );
			$label  = $id ? '' : substr( sanitize_text_field( (string) ( $c['label'] ?? '' ) ), 0, 60 );
			if ( $id || $new || $values || '' !== $label ) {
				ProfileStore::save_visit( (int) $booking['id'], $slot['product_id'], $slot['variant_id'], $slot['unit'], array( 'profile_id' => $id, 'is_new' => $new ? 1 : 0, 'label' => $label, 'values' => $values ) );
			}
		}
	}

	/**
	 * Create or update profiles for a completed visit. Safe to run again: linked units are left linked.
	 * Unconfirmed and cancelled bookings never reach this.
	 */
	public static function finalize( $booking ): void {
		$type = ProfileSettings::type();
		if ( ! $type || ! is_array( $booking ) || 'success' !== (string) ( $booking['status'] ?? '' ) || 'completed' !== (string) ( $booking['fulfilment_status'] ?? '' )
			|| ! empty( $booking['is_test'] ) || ! empty( $booking['is_enquiry'] ) || ! self::has_owner( $booking ) ) {
			return;
		}
		$id     = (int) $booking['id'];
		$email  = (string) $booking['customer_email'];
		$visits = ProfileStore::visits_for( $id );
		$used   = array_filter( array_map( 'intval', array_column( $visits, 'profile_id' ) ) );
		$before = ProfileStore::owned( $email, $type['key'] ); // as it was before this visit
		foreach ( self::slots( ( new BookingRepository() )->items( $id ) ) as $key => $slot ) {
			$visit  = $visits[ $key ] ?? null;
			$mapped = ProfileSettings::mapped( $slot['product_id'], $slot['variant_id'] );
			$values = ProfileRules::merge( $visit['values'] ?? array(), $mapped, 'service' );
			$chosen = (int) ( $visit['profile_id'] ?? 0 );
			$free   = array();
			foreach ( $before as $p ) {
				if ( ! in_array( (int) $p['id'], $used, true ) && ProfileRules::compatible( $type, ProfileRules::flat( $p['values'] ), $mapped ) ) {
					$free[] = (int) $p['id'];
				}
			}
			list( $do, $target ) = ProfileRules::target( $chosen, ! empty( $visit['is_new'] ), $free, count( $before ) );
			if ( 'create' === $do ) {
				$target = ProfileStore::create( $email, $type['key'], (string) ( $visit['label'] ?? '' ), $values, $id );
			} elseif ( 'link' === $do ) {
				$p = ProfileStore::find( $target );
				if ( $p ) {
					ProfileStore::update( $target, array( 'values' => ProfileRules::absorb( $p['values'], $values ) ) );
				}
			}
			if ( $target ) {
				$used[] = $target;
			}
			ProfileStore::save_visit( $id, $slot['product_id'], $slot['variant_id'], $slot['unit'], array( 'profile_id' => $target, 'values' => $values ) );
		}
		self::unit_note( $id, $type );
	}

	/**
	 * One staff note on the booking listing the units it served, so the booking page and the customer's Bit CRM
	 * contact and deal carry them without any new place to look. Private fields are left out. Kept in step
	 * on every save: one note per booking, rewritten in place. A failure here never blocks a visit.
	 */
	public static function unit_note( int $booking, array $type ): void {
		try {
			global $wpdb;
			$lines = array();
			foreach ( ProfileStore::visits_for( $booking ) as $v ) {
				$p      = (int) $v['profile_id'] > 0 ? ProfileStore::find( (int) $v['profile_id'] ) : null;
				$values = ProfileRules::flat( $p ? $p['values'] : (array) $v['values'] );
				$parts  = array();
				foreach ( $type['fields'] as $key => $field ) {
					if ( ! empty( $field['private'] ) || '' === ( $values[ $key ] ?? '' ) ) {
						continue;
					}
					$parts[] = $field['label'] . ': ' . ProfileRules::display( $type, $key, $values[ $key ] );
				}
				$name = $p ? ProfileRules::name( $type, (string) $p['label'], $values ) : ProfileRules::short_label( $type, (string) ( $v['label'] ?? '' ), (array) $v['values'] );
				$line = ucfirst( $type['noun'] ) . ' - ' . ( '' !== $name ? $name : __( 'not identified', 'hvacb' ) );
				$lines[ $line . "\n" . implode( "\n", $parts ) ] = trim( $line . ( $parts ? "\n" . implode( "\n", $parts ) : '' ) );
			}
			if ( ! $lines ) {
				return;
			}
			$b = ( new BookingRepository() )->find( $booking );
			if ( ! $b ) {
				return;
			}
			$table = $wpdb->prefix . 'hvacb_booking_activity';
			$key   = 'unit-details:' . $booking;
			$text  = implode( "\n\n", array_values( $lines ) );
			$have  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE business_id = %d AND dedupe_key = %s", (int) $b['business_id'], $key ) );
			if ( $have ) {
				$wpdb->update( $table, array( 'message' => $text ), array( 'id' => $have ) );
			} else {
				$wpdb->insert( $table, array( 'business_id' => (int) $b['business_id'], 'booking_id' => $booking, 'dedupe_key' => $key, 'event_type' => 'booking_internal_note', 'title' => sprintf( /* translators: %s: AC, vehicle or pet */ __( 'Saved %s', 'hvacb' ), $type['plural'] ), 'message' => $text, 'created_at' => current_time( 'mysql', true ) ) );
			}
			if ( class_exists( '\\HVACB\\Admin\\Bookings\\BookingNotes' ) ) {
				\HVACB\Admin\Bookings\BookingNotes::mirror_to_crm( $booking );
			}
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/** A staff member checks or corrects one unit on one booking. */
	public static function staff_save( array $booking, string $key, array $input, string $label, int $profile, string $mode ): bool {
		$confirm_only = 'confirm' === $mode;
		$move         = 'move' === $mode; // only says which unit this job was for
		$type  = ProfileSettings::type();
		$slots = self::slots( ( new BookingRepository() )->items( (int) $booking['id'] ) );
		if ( ! $type || ! isset( $slots[ $key ] ) || ! self::has_owner( $booking ) ) {
			return false;
		}
		$slot   = $slots[ $key ];
		$visits = ProfileStore::visits_for( (int) $booking['id'] );
		$visit  = $visits[ $key ] ?? null;
		$p      = $profile > 0 ? ProfileStore::find( $profile ) : null;
		if ( $p && ( 0 !== strcasecmp( $p['owner_email'], (string) $booking['customer_email'] ) || $p['type'] !== $type['key'] ) ) {
			return false;
		}
		$values = ProfileRules::merge( $visit['values'] ?? array(), ProfileSettings::mapped( $slot['product_id'], $slot['variant_id'] ), 'service' );
		if ( $p ) {
			$values = ProfileRules::absorb( $values, $p['values'] );
		}
		$input = $move ? array() : ( $confirm_only ? ProfileRules::flat( $values ) : ProfileRules::clean( $type, $input ) );
		if ( 'save' === $mode ) {
			foreach ( $type['fields'] as $field => $def ) {
				if ( ! isset( $input[ $field ] ) ) {
					unset( $values[ $field ] ); // the form shows every field, so a cleared box means remove
				}
			}
		}
		$values = ProfileRules::merge( $values, $input, 'staff' );
		if ( $p ) {
			$fields = array( 'values' => $values );
			if ( 'save' === $mode ) {
				$fields['label'] = $label;
			}
			ProfileStore::update( $profile, $fields );
		}
		ProfileStore::save_visit( (int) $booking['id'], $slot['product_id'], $slot['variant_id'], $slot['unit'], array(
			'profile_id' => $p ? $profile : 0, 'is_new' => ( $profile < 0 || ( $confirm_only && ! empty( $visit['is_new'] ) ) ) ? 1 : 0, 'values' => $values, 'verified_by' => $move ? 0 : get_current_user_id(),
		) + ( 'save' === $mode ? array( 'label' => $label ) : array() ) );
		self::finalize( $booking ); // a completed job gets its profile at once
		if ( 'save' === $mode && '' !== $label ) {
			$linked = (int) ( ProfileStore::visits_for( (int) $booking['id'] )[ $key ]['profile_id'] ?? 0 );
			if ( $linked ) {
				ProfileStore::update( $linked, array( 'label' => $label ) );
			}
		}
		return true;
	}

	/** Units named on a whole booking, for customer messages. '' when profiles are off or nothing is known. */
	public static function booking_label( int $booking ): string {
		$type = ProfileSettings::type();
		if ( ! $type || $booking < 1 ) {
			return '';
		}
		$names = array();
		foreach ( ProfileStore::visits_for( $booking ) as $v ) {
			$p     = (int) $v['profile_id'] > 0 ? ProfileStore::find( (int) $v['profile_id'] ) : null;
			$name  = $p ? ProfileRules::name( $type, (string) $p['label'], ProfileRules::flat( $p['values'] ) ) : ProfileRules::short_label( $type, (string) ( $v['label'] ?? '' ), (array) $v['values'] );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		return implode( ', ', array_unique( $names ) );
	}

	/** Names of the units a booking served for one service, e.g. "Bedroom AC". */
	public static function unit_names( int $booking, int $product ): string {
		$names = array();
		foreach ( ProfileStore::units_on( $booking, $product ) as $id ) {
			$p    = $id > 0 ? ProfileStore::find( $id ) : null;
			$type = $p ? ProfileTypes::by_key( $p['type'] ) : null;
			if ( $type ) {
				$names[] = ProfileRules::name( $type, (string) $p['label'], ProfileRules::flat( $p['values'] ) );
			}
		}
		return implode( ', ', array_unique( $names ) );
	}
}
