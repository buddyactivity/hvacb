<?php
namespace HVACB\Reputation;

use HVACB\Admin\Bookings\BookingActions;

defined( 'ABSPATH' ) || exit;

/**
 * Optional "satisfaction code" at the end of a job (Booking rules > Other rules).
 *
 * The customer gets two 6-digit codes in the service-completed email: one means "satisfied", one means
 * "not satisfied". The technician asks for a code and types it on the booking page. Nothing about the codes
 * is stored: each is derived from the booking and the site secret, so staff cannot read them anywhere.
 * The answer is stored once per booking in the booking history. A "not satisfied" answer opens a service
 * case through the existing reputation module; neither answer changes review invitations or points.
 */
final class Satisfaction {
	const OPTION    = 'hvacb_booking';
	const KEY       = 'satisfaction_enabled';
	const MAX_TRIES = 5;

	public static function enabled(): bool {
		$o = get_option( self::OPTION, array() );
		return is_array( $o ) && ! empty( $o[ self::KEY ] );
	}

	/** A real, confirmed, finished job: the only kind that has codes. */
	public static function eligible( array $b ): bool {
		return 'success' === (string) ( $b['status'] ?? '' ) && empty( $b['is_enquiry'] ) && empty( $b['is_test'] )
			&& 'confirmed' === (string) ( $b['confirmation_status'] ?? '' ) && 'completed' === (string) ( $b['fulfilment_status'] ?? '' );
	}

	private static function derive( array $b, string $kind ): int {
		$h = hash_hmac( 'sha256', 'hvacb-satisfaction|' . (int) $b['id'] . '|' . (string) ( $b['booking_id'] ?? '' ) . '|' . $kind, wp_salt( 'auth' ) );
		return (int) ( hexdec( substr( $h, 0, 8 ) ) % 1000000 );
	}

	/** @return array{ok:string,issue:string} the two codes for this booking */
	public static function codes( array $b ): array {
		$ok    = self::derive( $b, 'ok' );
		$issue = self::derive( $b, 'issue' );
		if ( $issue === $ok ) {
			$issue = ( $issue + 1 ) % 1000000;
		}
		return array( 'ok' => sprintf( '%06d', $ok ), 'issue' => sprintf( '%06d', $issue ) );
	}

	/** For the completed email: the codes, or null when the feature is off or the job does not qualify. */
	public static function email_codes( array $b ): ?array {
		// The booking array handed to the completed event may not show the new status yet, so it is not required here.
		return self::enabled() && 'success' === (string) ( $b['status'] ?? '' ) && empty( $b['is_enquiry'] ) && empty( $b['is_test'] ) ? self::codes( $b ) : null;
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hvacb_booking_activity';
	}

	/** @return array{result:string,title:string,message:string,at:string}|null */
	public static function result( array $b ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT event_type, title, message, created_at FROM ' . self::table() . ' WHERE booking_id = %d AND dedupe_key = %s LIMIT 1',
			(int) $b['id'], 'satisfaction:' . (int) $b['id']
		), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array( 'result' => substr( (string) $row['event_type'], strlen( 'booking_satisfaction_' ) ), 'title' => (string) $row['title'], 'message' => (string) $row['message'], 'at' => (string) $row['created_at'] );
	}

	private static function tries( array $b ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . self::table() . " WHERE booking_id = %d AND event_type = 'booking_satisfaction_wrong_code'", (int) $b['id']
		) );
	}

	private static function insert( array $b, string $event, string $dedupe, string $title, string $message ): bool {
		global $wpdb;
		$done = $wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . self::table() . ' (business_id, dedupe_key, event_type, booking_id, title, message, created_at) VALUES (%d, %s, %s, %d, %s, %s, %s)',
			(int) $b['business_id'], substr( $dedupe, 0, 191 ), $event, (int) $b['id'], sanitize_text_field( $title ), sanitize_textarea_field( $message ), current_time( 'mysql', true )
		) );
		return (int) $done > 0;
	}

	/** Record the customer's answer. Returns true, or a WP_Error whose message can be shown to the team member. */
	public static function enter( array $b, string $code, bool $no_response, int $user ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'satisfaction_off', __( 'The satisfaction code is switched off in Booking rules.', 'hvacb' ) );
		}
		if ( ! self::eligible( $b ) ) {
			return new \WP_Error( 'satisfaction_not_ready', __( 'The customer can answer once the job is marked complete.', 'hvacb' ) );
		}
		if ( self::result( $b ) ) {
			return new \WP_Error( 'satisfaction_done', __( 'An answer is already recorded for this booking.', 'hvacb' ) );
		}
		$u    = get_userdata( $user );
		$name = $u ? (string) $u->display_name : __( 'a team member', 'hvacb' );
		if ( $no_response ) {
			self::insert( $b, 'booking_satisfaction_no_response', 'satisfaction:' . (int) $b['id'], __( 'Customer did not respond', 'hvacb' ),
				/* translators: %s: team member name */ sprintf( __( 'Recorded by %s without a code.', 'hvacb' ), $name ) );
			return true;
		}
		$tries = self::tries( $b );
		if ( $tries >= self::MAX_TRIES ) {
			return new \WP_Error( 'satisfaction_locked', __( 'Too many wrong codes. Choose "Customer did not respond" instead.', 'hvacb' ) );
		}
		$code  = preg_replace( '/\D+/', '', $code );
		$codes = self::codes( $b );
		if ( '' !== $code && hash_equals( $codes['ok'], $code ) ) {
			$result = 'satisfied';
		} elseif ( '' !== $code && hash_equals( $codes['issue'], $code ) ) {
			$result = 'not_satisfied';
		} else {
			self::insert( $b, 'booking_satisfaction_wrong_code', 'satisfaction_try:' . (int) $b['id'] . ':' . ( $tries + 1 ), __( 'Wrong satisfaction code entered', 'hvacb' ),
				/* translators: %s: team member name */ sprintf( __( 'Entered by %s.', 'hvacb' ), $name ) );
			$left = max( 0, self::MAX_TRIES - $tries - 1 );
			/* translators: %d: tries left */
			return new \WP_Error( 'satisfaction_wrong', sprintf( _n( 'That code is not right. %d try left.', 'That code is not right. %d tries left.', $left, 'hvacb' ), $left ) );
		}
		$title = 'satisfied' === $result ? __( 'Customer was satisfied', 'hvacb' ) : __( 'Customer was not satisfied', 'hvacb' );
		/* translators: %s: team member name */
		$saved = self::insert( $b, 'booking_satisfaction_' . $result, 'satisfaction:' . (int) $b['id'], $title, sprintf( __( 'Recorded by %s. The customer gave the matching code.', 'hvacb' ), $name ) );
		if ( ! $saved ) {
			return new \WP_Error( 'satisfaction_done', __( 'An answer is already recorded for this booking.', 'hvacb' ) );
		}
		if ( 'not_satisfied' === $result ) {
			try {
				Cases::submit( $b, array(), __( 'The customer gave the technician the "not satisfied" code at the end of the job.', 'hvacb' ), true );
			} catch ( \Throwable $ignored ) {
				// The answer is already stored; the service case is best effort and can be opened by hand.
			}
		}
		return true;
	}

	/** The card on the booking page. Draws nothing when the feature is off. */
	public static function card( array $b ): void {
		if ( ! self::enabled() || 'success' !== (string) $b['status'] || ! empty( $b['is_enquiry'] ) || ! empty( $b['is_test'] ) ) {
			return;
		}
		$res = self::result( $b );
		echo '<section class="hvacb-card hvacb-bp-sat" id="hvacb-satisfaction"><h2>' . esc_html__( 'Customer feedback', 'hvacb' ) . '</h2>';
		if ( $res ) {
			$class = array( 'satisfied' => 'is-ok', 'not_satisfied' => 'is-no', 'no_response' => 'is-none' );
			echo '<p class="hvacb-bp-sat-result ' . esc_attr( $class[ $res['result'] ] ?? 'is-none' ) . '"><strong>' . esc_html( $res['title'] ) . '</strong></p>';
			echo '<p class="hvacb-cell-sub">' . esc_html( $res['message'] ) . ' ' . esc_html( get_date_from_gmt( $res['at'], 'j M Y, g:i a' ) ) . '</p>';
			$case = 'not_satisfied' === $res['result'] ? Cases::for_booking( (int) $b['id'] ) : null;
			if ( $case ) {
				echo '<p class="hvacb-cell-sub">' . esc_html( sprintf( /* translators: %s: case status */ __( 'Follow-up case: %s', 'hvacb' ), ucfirst( str_replace( '_', ' ', (string) $case['status'] ) ) ) ) . '</p>';
			}
			echo '</section>';
			return;
		}
		if ( ! self::eligible( $b ) ) {
			echo '<p class="hvacb-cell-sub">' . esc_html__( 'Once the job is marked complete, the customer is emailed two codes. Ask them for one and enter it here.', 'hvacb' ) . '</p></section>';
			return;
		}
		$id = (int) $b['id'];
		echo '<p class="hvacb-cell-sub">' . esc_html__( 'Ask the customer which code they were sent: one means satisfied, the other means not satisfied. Enter it here.', 'hvacb' ) . '</p>';
		echo '<form method="post" class="hvacb-bp-sat-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . $id . '"><input type="hidden" name="do" value="satisfaction">';
		wp_nonce_field( BookingActions::nonce( $id, 'satisfaction' ) );
		echo '<input type="text" name="code" inputmode="numeric" autocomplete="off" maxlength="6" pattern="[0-9]{6}" placeholder="000000" aria-label="' . esc_attr__( 'Customer code', 'hvacb' ) . '"> ';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Record answer', 'hvacb' ) . '</button></form>';
		echo '<form method="post" class="hvacb-bp-sat-skip" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . $id . '"><input type="hidden" name="do" value="satisfaction"><input type="hidden" name="no_response" value="1">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( BookingActions::nonce( $id, 'satisfaction' ) ) ) . '">';
		echo '<button type="submit" class="button">' . esc_html__( 'Customer did not respond', 'hvacb' ) . '</button></form></section>';
	}
}
