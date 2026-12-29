<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingRepository;
use HVACB\Marketing\MarketingPrograms;
use HVACB\Marketing\ServiceReturn;

defined( 'ABSPATH' ) || exit;

/**
 * "Next service" card on a completed booking. Shows when each service on the visit is due again (from the
 * "Remind again after" time set per service in the Booking catalogue) and lets an owner or manager move that
 * date or turn the reminder off for this visit.
 *
 * When the visit is completed but none of its services has a reminder time yet, the card still appears and
 * says so, with a link to the catalogue, so the option is never silently missing.
 */
final class BookingReturnCard {
	/** Completed, real visit (not an enquiry or test). Same rule ServiceReturn::rows() uses. */
	private static function is_completed_visit( array $b ): bool {
		return 'success' === (string) ( $b['status'] ?? '' ) && empty( $b['is_enquiry'] ) && empty( $b['is_test'] ) && 'completed' === (string) ( $b['fulfilment_status'] ?? '' ) && '' !== ServiceReturn::done_on( $b );
	}

	/** Card shown when no service on this completed visit has a reminder time. */
	private static function render_unset( array $b ): void {
		if ( ! self::is_completed_visit( $b ) ) {
			return;
		}
		$names = array();
		foreach ( ( new BookingRepository() )->items( (int) $b['id'] ) as $i ) {
			$n = trim( (string) ( $i['product_name'] ?? '' ) );
			if ( '' !== $n ) {
				$names[ $n ] = $n;
			}
		}
		echo '<section class="hvacb-card hvacb-bp-return" id="hvacb-next-service"><h2>' . esc_html__( 'Next service', 'hvacb' ) . '</h2>';
		echo '<div class="hvacb-bp-return-row is-none"><div>';
		if ( $names ) {
			echo '<strong>' . esc_html( implode( ', ', array_values( $names ) ) ) . '</strong>';
		}
		echo '<span class="hvacb-cell-sub">' . esc_html__( 'No reminder time is set for this service, so no "service due" reminder will be sent for this visit.', 'hvacb' );
		if ( ! Scope::is_team_member() && current_user_can( 'hvacb_manage_bookings' ) ) {
			$cat = admin_url( 'admin.php?page=hvacb-catalogue' );
			echo ' <a href="' . esc_url( $cat ) . '">' . esc_html__( 'Set "Remind again after" in the Booking catalogue', 'hvacb' ) . '</a>';
		}
		echo '</span></div></div></section>';
	}

	public static function render( array $b ): void {
		$rows = ServiceReturn::rows( $b );
		if ( ! $rows ) {
			self::render_unset( $b );
			return;
		}
		$id     = (int) $b['id'];
		$can    = ! Scope::is_team_member() && current_user_can( 'hvacb_manage_bookings' );
		$active = 'active' === ( MarketingPrograms::status( 'repeat_bookings' )['state'] ?? '' );
		$mk_url = admin_url( 'admin.php?page=' . \HVACB\Admin\MarketingPage::PAGE . '&tab=programs' );
		echo '<section class="hvacb-card hvacb-bp-return" id="hvacb-next-service"><h2>' . esc_html__( 'Next service', 'hvacb' ) . '</h2>';
		if ( $active ) {
			echo '<p class="hvacb-cell-sub">' . esc_html__( 'The repeat-service reminder email is on. It follows the dates below.', 'hvacb' ) . '</p>';
		} else {
			echo '<p class="hvacb-cell-sub">' . esc_html__( 'The repeat-service reminder email is not switched on, so nothing is sent yet.', 'hvacb' );
			if ( current_user_can( 'hvacb_manage_campaigns' ) ) {
				echo ' <a href="' . esc_url( $mk_url ) . '">' . esc_html__( 'Open Marketing', 'hvacb' ) . '</a>';
			}
			echo '</p>';
		}
		foreach ( $rows as $r ) {
			echo '<div class="hvacb-bp-return-row is-' . esc_attr( $r['state'] ) . '"><div><strong>' . esc_html( $r['name'] . ( empty( $r['unit'] ) ? '' : ' (' . $r['unit'] . ')' ) ) . '</strong>';
			if ( in_array( $r['state'], array( 'upcoming', 'due', 'overdue', 'waiting' ), true ) ) {
				echo ' <span class="hvacb-bp-return-date">' . esc_html( mysql2date( 'j M Y', $r['due'] ) ) . '</span>';
			}
			echo '<span class="hvacb-cell-sub">' . esc_html( $r['note'] );
			if ( 'date' === $r['override'] && 'later' !== $r['state'] ) {
				echo ' ' . esc_html( sprintf( /* translators: %s: date */ __( 'Date changed by hand (standard: %s).', 'hvacb' ), mysql2date( 'j M Y', $r['standard'] ) ) );
			} elseif ( '' === $r['override'] && 'later' !== $r['state'] && 'booked' !== $r['state'] ) {
				echo ' ' . esc_html( sprintf( /* translators: %d: days */ _n( 'Standard cycle: %d day.', 'Standard cycle: %d days.', (int) $r['days'], 'hvacb' ), (int) $r['days'] ) );
			}
			echo '</span></div>';
			if ( $can && 'later' !== $r['state'] ) {
				$head = '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . $id . '"><input type="hidden" name="do" value="return_set"><input type="hidden" name="product" value="' . (int) $r['product_id'] . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( BookingActions::nonce( $id, 'return_set' ) ) ) . '">';
				$post = '<form method="post" class="hvacb-bp-return-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">' . $head;
				if ( 'off' !== $r['override'] ) {
					echo $post . '<input type="date" name="date" value="' . esc_attr( $r['due'] ) . '" min="' . esc_attr( current_time( 'Y-m-d' ) ) . '" aria-label="' . esc_attr__( 'Due date', 'hvacb' ) . '"> <button type="submit" name="mode" value="date" class="button">' . esc_html__( 'Change date', 'hvacb' ) . '</button> <button type="submit" name="mode" value="off" class="button">' . esc_html__( 'Turn off', 'hvacb' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput
					if ( '' !== $r['override'] ) {
						echo ' <button type="submit" name="mode" value="reset" class="button-link">' . esc_html__( 'Use standard', 'hvacb' ) . '</button>';
					}
					echo '</form>';
				} else {
					echo $post . '<button type="submit" name="mode" value="reset" class="button">' . esc_html__( 'Turn back on', 'hvacb' ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
			}
			echo '</div>';
		}
		echo '</section>';
	}
}
