<?php
namespace HVACB\Profiles;

use HVACB\Admin\Bookings\BookingPhotos;
use HVACB\Admin\Bookings\Scope;
use HVACB\Reputation\Satisfaction;

defined( 'ABSPATH' ) || exit;

/**
 * Staff-only history of one unit (one AC, one vehicle, one pet): every finished visit with its date, the work done,
 * the booking, the customer's answer and the before and after photo counts. It only reads what the booking already
 * holds; nothing new is stored.
 */
final class UnitHistory {

	/** Words for the customer's recorded answer. Empty when nothing was recorded. */
	public static function answer_label( string $result ): string {
		$map = array(
			'satisfied'     => __( 'Satisfied', 'hvacb' ),
			'not_satisfied' => __( 'Not satisfied', 'hvacb' ),
			'no_response'   => __( 'No response', 'hvacb' ),
		);
		return $map[ $result ] ?? '';
	}

	/** "2 before, 1 after", or an empty string when there are none. @param array<int,array{kind:string}> $photos */
	public static function photo_label( array $photos ): string {
		$n = array( 'before' => 0, 'after' => 0 );
		foreach ( $photos as $p ) {
			if ( isset( $n[ $p['kind'] ?? '' ] ) ) {
				++$n[ $p['kind'] ];
			}
		}
		$parts = array();
		if ( $n['before'] ) {
			/* translators: %d: number of photos */
			$parts[] = sprintf( __( '%d before', 'hvacb' ), $n['before'] );
		}
		if ( $n['after'] ) {
			/* translators: %d: number of photos */
			$parts[] = sprintf( __( '%d after', 'hvacb' ), $n['after'] );
		}
		return implode( ', ', $parts );
	}

	/** Work names per booking for one unit's visits: booking id => product id => name. */
	private static function work( array $history ): array {
		global $wpdb;
		$out = array();
		if ( ! $history ) {
			return $out;
		}
		$ids = array_values( array_unique( array_map( static function ( $h ) { return (int) $h['id']; }, $history ) ) );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT booking_id, product_id, product_name FROM ' . $wpdb->prefix . "hvacb_booking_items WHERE booking_id IN ($in)", $ids ), ARRAY_A ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only
		$names = array();
		foreach ( $rows as $r ) {
			$names[ (int) $r['booking_id'] ][ (int) $r['product_id'] ] = (string) $r['product_name'];
		}
		foreach ( $history as $h ) {
			$out[ (int) $h['id'] ][ (int) $h['product_id'] ] = $names[ (int) $h['id'] ][ (int) $h['product_id'] ] ?? '';
		}
		return $out;
	}

	/**
	 * @return array<int,array{id:int,ref:string,date:string,work:string,answer:string,photos:string}>
	 * A team member only sees visits of their own; owners and managers see all.
	 */
	public static function rows( int $profile, int $limit = 50 ): array {
		$history = ProfileStore::history( $profile, $limit );
		if ( Scope::is_team_member() ) {
			$me      = Scope::staff_id();
			$history = array_values( array_filter( $history, static function ( $h ) use ( $me ) { return (int) $h['staff_id'] === $me; } ) );
		}
		$work   = self::work( $history );
		$answer = Satisfaction::enabled();
		$photos = BookingPhotos::enabled();
		$out    = array();
		foreach ( $history as $h ) {
			$id    = (int) $h['id'];
			$names = array_filter( $work[ $id ] ?? array() );
			$when  = (string) ( $h['completed_at'] ?: $h['appointment_date'] );
			$res   = $answer ? Satisfaction::result( array( 'id' => $id ) ) : null;
			$out[] = array(
				'id'     => $id,
				'ref'    => (string) $h['booking_id'],
				'date'   => '' !== $when ? (string) mysql2date( 'j M Y', $when ) : '',
				'work'   => implode( ', ', array_unique( $names ) ),
				'answer' => $res ? self::answer_label( (string) $res['result'] ) : '',
				'photos' => $photos ? self::photo_label( BookingPhotos::photos( $id ) ) : '',
			);
		}
		return $out;
	}

	/** A collapsed "Service history" block for one unit. */
	public static function render( int $profile, int $skip_booking = 0 ): void {
		$rows = array_filter( self::rows( $profile ), static function ( $r ) use ( $skip_booking ) { return $r['id'] !== $skip_booking; } );
		if ( ! $rows ) {
			return;
		}
		$show_answer = Satisfaction::enabled();
		$show_photos = BookingPhotos::enabled();
		/* translators: %d: number of visits */
		echo '<details class="hvacb-unit-history" style="margin-top:8px"><summary>' . esc_html( sprintf( _n( 'Service history (%d visit)', 'Service history (%d visits)', count( $rows ), 'hvacb' ), count( $rows ) ) ) . '</summary>';
		echo '<table class="widefat striped" style="margin-top:6px"><thead><tr><th>' . esc_html__( 'Date', 'hvacb' ) . '</th><th>' . esc_html__( 'Work done', 'hvacb' ) . '</th><th>' . esc_html__( 'Booking', 'hvacb' ) . '</th>';
		echo $show_answer ? '<th>' . esc_html__( 'Customer', 'hvacb' ) . '</th>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup
		echo $show_photos ? '<th>' . esc_html__( 'Photos', 'hvacb' ) . '</th>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed markup
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>' . esc_html( $r['date'] ) . '</td><td>' . esc_html( $r['work'] ) . '</td><td><a href="' . esc_url( Scope::detail_url( $r['id'] ) ) . '">' . esc_html( $r['ref'] ) . '</a></td>';
			echo $show_answer ? '<td>' . esc_html( $r['answer'] ) . '</td>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
			echo $show_photos ? '<td>' . esc_html( $r['photos'] ) . '</td>' : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
			echo '</tr>';
		}
		echo '</tbody></table></details>';
	}
}
