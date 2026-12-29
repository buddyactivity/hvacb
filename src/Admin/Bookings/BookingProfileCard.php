<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingRepository;
use HVACB\Profiles\ProfileRules;
use HVACB\Profiles\ProfileService;
use HVACB\Profiles\ProfileSettings;
use HVACB\Profiles\ProfileStore;

defined( 'ABSPATH' ) || exit;

/**
 * One card per unit on the booking, already filled in. "Looks right" confirms it in one tap;
 * everything else is behind "Edit details". Nothing here is needed to complete a job.
 */
final class BookingProfileCard {
	const HOOK = 'hvacb_profile_unit';

	public static function register(): void {
		add_action( 'admin_post_' . self::HOOK, array( __CLASS__, 'handle' ) );
	}

	private static function nonce( int $booking ): string {
		return self::HOOK . '_' . $booking;
	}

	public static function render( array $b ): void {
		$type = ProfileSettings::type();
		if ( ! $type || 'success' !== (string) $b['status'] || ! Scope::can_see( $b ) || ! empty( $b['is_enquiry'] ) ) {
			return;
		}
		$slots = ProfileService::slots( ( new BookingRepository() )->items( (int) $b['id'] ) );
		if ( ! $slots ) {
			return;
		}
		echo '<section class="hvacb-card hvacb-bp-units" id="hvacb-units"><h2>' . esc_html( $type['plural'] ) . '</h2>';
		if ( isset( $_GET['hvacb_unit_saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['hvacb_warranty_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Warranty not saved. Say what is covered and choose today or a later date.', 'hvacb' ) . '</p></div>';
		}
		if ( ! ProfileService::has_owner( $b ) ) {
			echo '<p class="hvacb-cell-sub">' . esc_html__( 'Add a customer email to keep unit details for next time.', 'hvacb' ) . '</p></section>';
			return;
		}
		$visits = ProfileStore::visits_for( (int) $b['id'] );
		$owned  = ProfileStore::owned( (string) $b['customer_email'], $type['key'] );
		$closed = in_array( (string) $b['fulfilment_status'], array( 'cancelled', 'no_show', 'rejected' ), true );
		$n      = 0;
		foreach ( $slots as $key => $slot ) {
			++$n;
			$visit  = $visits[ $key ] ?? null;
			$pid    = (int) ( $visit['profile_id'] ?? 0 );
			// Nothing chosen and exactly one saved unit that fits: show it, to be confirmed.
			if ( ! $pid && empty( $visit['is_new'] ) && 1 === count( $owned ) && ProfileRules::compatible( $type, ProfileRules::flat( $owned[0]['values'] ), ProfileSettings::mapped( $slot['product_id'], $slot['variant_id'] ) ) ) {
				$pid = (int) $owned[0]['id'];
			}
			$profile = $pid ? ProfileStore::find( $pid ) : null;
			$values  = ProfileRules::merge( $visit['values'] ?? array(), ProfileSettings::mapped( $slot['product_id'], $slot['variant_id'] ), 'service' );
			if ( $profile ) {
				$values = ProfileRules::absorb( $values, $profile['values'] );
			}
			$label   = (string) ( $profile['label'] ?? $visit['label'] ?? '' );
			$flat    = ProfileRules::flat( $values );
			$checked = ! empty( $visit['verified_by'] );
			echo '<div class="hvacb-unit-card">';
			echo '<div class="hvacb-unit-head"><strong class="hvacb-unit-name">' . esc_html( ProfileRules::name( $type, $label, $flat ) ) . '</strong>';
			if ( count( $slots ) > 1 ) {
				echo ' <span class="hvacb-cell-sub">' . esc_html( $slot['name'] . ' · ' . $n ) . '</span>';
			}
			echo $checked ? BookingDetail::badge( __( 'Checked', 'hvacb' ), 'success' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes
			echo '</div>';
			$facts = array();
			foreach ( $type['fields'] as $field => $def ) {
				if ( isset( $values[ $field ] ) ) {
					$by      = 'customer' === $values[ $field ]['by'] ? ' ' . __( '(from customer)', 'hvacb' ) : '';
					$facts[] = '<div><span>' . esc_html( $def['label'] ) . '</span><strong>' . esc_html( ProfileRules::display( $type, $field, $flat[ $field ] ) . $by ) . '</strong></div>';
				}
			}
			echo $facts ? '<div class="hvacb-unit-facts">' . implode( '', $facts ) . '</div>' : '<p class="hvacb-cell-sub">' . esc_html__( 'No details yet.', 'hvacb' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
			self::warranty_line( $visit );
			// Shown first: the technician needs to know before charging for the work.
			foreach ( $pid ? ProfileStore::warranties( $pid, current_time( 'Y-m-d' ) ) : array() as $w ) {
				if ( (int) $w['id'] !== (int) $b['id'] ) {
					/* translators: 1: what is covered, 2: date */
					echo '<p class="hvacb-bp-alert">' . esc_html( sprintf( __( 'Under warranty: %1$s, until %2$s', 'hvacb' ), $w['warranty_note'], mysql2date( get_option( 'date_format' ), $w['warranty_until'] ) ) ) . '</p>';
				}
			}
			if ( ! $pid && count( $owned ) > 1 && empty( $visit['is_new'] ) ) {
				/* translators: %s: AC, vehicle or pet */
				echo '<p class="hvacb-bp-alert">' . esc_html( sprintf( __( 'This customer has more than one %s. Choose which under "Edit details".', 'hvacb' ), $type['noun'] ) ) . '</p>';
			}
			$mapped = ProfileSettings::mapped( $slot['product_id'], $slot['variant_id'] );
			foreach ( $mapped as $field => $value ) {
				if ( isset( $flat[ $field ] ) && $flat[ $field ] !== $value ) {
					echo '<p class="hvacb-bp-alert">' . esc_html__( 'This differs from the booked service. Agree any price change with the customer before editing the order.', 'hvacb' ) . '</p>';
					break;
				}
			}
			if ( ! $closed ) {
				$box = 'hvacb-ue-' . (int) $b['id'] . '-' . $n;
				echo '<form method="post" class="hvacb-unit-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="unit" value="' . esc_attr( $key ) . '">';
				wp_nonce_field( self::nonce( (int) $b['id'] ) );
				echo '<input type="checkbox" id="' . esc_attr( $box ) . '" class="hvacb-unit-toggle screen-reader-text"><div class="hvacb-unit-actions">';
				if ( ! $checked && $flat ) {
					echo '<input type="hidden" name="shown" value="' . (int) $pid . '"><button class="button button-primary" name="do" value="confirm">' . esc_html__( 'Looks right', 'hvacb' ) . '</button>';
				}
				echo '<label class="button" for="' . esc_attr( $box ) . '"><span class="hvacb-ue-open">' . esc_html__( 'Edit details', 'hvacb' ) . '</span><span class="hvacb-ue-close">' . esc_html__( 'Close', 'hvacb' ) . '</span></label></div>';
				echo '<div class="hvacb-bp-panel hvacb-unit-panel">';
				echo '<input type="hidden" name="was" value="' . (int) $pid . '">';
				/* translators: %s: AC, vehicle or pet */
				echo '<h3>' . esc_html( sprintf( __( 'About this %s', 'hvacb' ), $type['noun'] ) ) . '</h3>';
				if ( $owned ) {
					// Two units with the same name (say two 1.5 ton splits) are told apart by brand, model, serial or the order they were added.
					$names = array();
					foreach ( $owned as $o ) {
						$names[ (int) $o['id'] ] = ProfileRules::name( $type, (string) $o['label'], ProfileRules::flat( $o['values'] ) );
					}
					$count = array_count_values( $names );
					$seq   = array();
					/* translators: %s: AC, vehicle or pet */
					echo '<div class="hvacb-unit-which"><div class="fld"><label>' . esc_html( sprintf( __( 'Which %s is this job for?', 'hvacb' ), $type['noun'] ) ) . '</label><select name="profile">';
					foreach ( $owned as $o ) {
						$nm = $names[ (int) $o['id'] ];
						if ( $count[ $nm ] > 1 ) {
							$seq[ $nm ] = ( $seq[ $nm ] ?? 0 ) + 1;
							$fl  = ProfileRules::flat( $o['values'] );
							$more = '';
							foreach ( array( 'serial', 'model', 'brand', 'registration' ) as $f ) {
								if ( '' === $more && ! empty( $fl[ $f ] ) ) {
									$more = (string) $fl[ $f ];
								}
							}
							$nm .= ' · ' . ( '' !== $more ? $more : '#' . $seq[ $nm ] );
						}
						echo '<option value="' . (int) $o['id'] . '"' . selected( $pid, (int) $o['id'], false ) . '>' . esc_html( $nm ) . '</option>';
					}
					echo '<option value="-1"' . selected( $pid, 0, false ) . '>' . esc_html__( 'A different one', 'hvacb' ) . '</option></select></div><p class="hvacb-cell-sub">' . esc_html__( 'Picking another one changes only which unit this job was for. Save, then edit its details.', 'hvacb' ) . '</p></div>';
				}
				$hint = array( 'ac' => __( 'Bedroom, Office, Shop', 'hvacb' ), 'vehicle' => __( 'Work van, Family car', 'hvacb' ), 'property' => __( 'Home, Shop', 'hvacb' ) );
				echo '<div class="hvacb-bp-row2"><div class="fld"><label>' . esc_html__( 'Nickname', 'hvacb' ) . '</label><input type="text" name="label" maxlength="60" placeholder="' . esc_attr( $hint[ $type['key'] ] ?? '' ) . '" value="' . esc_attr( $label ) . '"></div>';
				foreach ( $type['fields'] as $field => $def ) {
					$private = ! empty( $def['private'] );
					/* translators: %s: field name */
					echo '<div class="fld"><label>' . esc_html( $private ? sprintf( __( '%s (private)', 'hvacb' ), $def['label'] ) : $def['label'] ) . '</label>';
					if ( 'choice' === $def['type'] ) {
						echo '<select name="values[' . esc_attr( $field ) . ']"><option value="">-</option>';
						foreach ( $def['options'] as $k => $text ) {
							echo '<option value="' . esc_attr( $k ) . '"' . selected( $flat[ $field ] ?? '', $k, false ) . '>' . esc_html( $text ) . '</option>';
						}
						echo '</select>';
					} else {
						echo '<input type="' . ( 'date' === $def['type'] ? 'date' : 'text' ) . '" name="values[' . esc_attr( $field ) . ']" maxlength="120"' . ( $private ? ' title="' . esc_attr__( 'Staff only. Never shown to the customer.', 'hvacb' ) . '"' : '' ) . ' value="' . esc_attr( $flat[ $field ] ?? '' ) . '">';
					}
					echo '</div>';
				}
				echo '</div>';
				if ( ! Scope::is_team_member() ) {
					$note  = (string) ( $visit['warranty_note'] ?? '' );
					$until = (string) ( $visit['warranty_until'] ?? '' );
					echo '<h3>' . esc_html__( 'Warranty on this job (optional)', 'hvacb' ) . '</h3><div class="hvacb-bp-row2">';
					echo '<div class="fld"><label>' . esc_html__( 'What is covered', 'hvacb' ) . '</label><input type="text" name="warranty_note" maxlength="120" placeholder="' . esc_attr__( 'e.g. Compressor, or labour and gas refill', 'hvacb' ) . '" value="' . esc_attr( $note ) . '"></div>';
					echo '<div class="fld"><label>' . esc_html__( 'Warranty ends', 'hvacb' ) . '</label><input type="date" name="warranty_until" title="' . esc_attr__( 'Clear the date to remove the warranty.', 'hvacb' ) . '" value="' . esc_attr( $until ) . '"></div></div>';
				}
				echo '<div class="hvacb-unit-btns"><button class="button button-primary" name="do" value="save">' . esc_html__( 'Save', 'hvacb' ) . '</button><label class="button" for="' . esc_attr( $box ) . '">' . esc_html__( 'Cancel', 'hvacb' ) . '</label>';
				if ( $profile && ! Scope::is_team_member() ) {
					echo '<button class="button hvacb-unit-retire" name="do" value="retire">' . esc_html__( 'Retire this unit', 'hvacb' ) . '</button>';
				}
				echo '</div></div></form>';
			}
			if ( $profile ) {
				\HVACB\Profiles\UnitHistory::render( $pid, (int) $b['id'] );
			}
			echo '</div>';
		}
		echo '</section>';
	}

	/** What this job's warranty covers, as plain text. Owners and managers edit it inside the unit form. */
	private static function warranty_line( ?array $visit ): void {
		$note  = (string) ( $visit['warranty_note'] ?? '' );
		$until = (string) ( $visit['warranty_until'] ?? '' );
		if ( '' !== $until ) {
			/* translators: 1: what is covered, 2: date */
			echo '<p class="hvacb-cell-sub">' . esc_html( sprintf( __( 'Warranty on this job: %1$s, until %2$s', 'hvacb' ), $note, mysql2date( get_option( 'date_format' ), $until ) ) ) . '</p>';
		}
	}

	public static function handle(): void {
		$id = absint( $_POST['booking'] ?? 0 );
		check_admin_referer( self::nonce( $id ) );
		$b = ( new BookingRepository() )->find( $id );
		if ( ! $b || ! current_user_can( 'hvacb_manage_bookings' ) || ! Scope::can_see( $b ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$do      = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$key     = preg_replace( '/[^0-9:]/', '', (string) wp_unslash( $_POST['unit'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$visit   = ProfileStore::visits_for( $id )[ $key ] ?? null;
		if ( 'confirm' === $do ) {
			$profile = isset( $_POST['shown'] ) ? (int) $_POST['shown'] : 0;
		} else {
			$profile = isset( $_POST['profile'] ) ? (int) $_POST['profile'] : (int) ( $visit['profile_id'] ?? 0 );
		}
		$result  = 'hvacb_unit_saved';
		if ( 'warranty' === $do ) {
			$slot = ProfileService::slots( ( new BookingRepository() )->items( $id ) )[ $key ] ?? null;
			$data = ProfileRules::warranty( sanitize_text_field( wp_unslash( $_POST['warranty_note'] ?? '' ) ), sanitize_text_field( wp_unslash( $_POST['warranty_until'] ?? '' ) ), current_time( 'Y-m-d' ) );
			if ( $slot && null !== $data && ! Scope::is_team_member() && ProfileService::has_owner( $b ) ) {
				ProfileStore::save_visit( $id, $slot['product_id'], $slot['variant_id'], $slot['unit'], $data );
			} else {
				$result = 'hvacb_warranty_error';
			}
		} elseif ( 'retire' === $do ) {
			$p = ProfileStore::find( $profile );
			if ( $p && ! Scope::is_team_member() && 0 === strcasecmp( $p['owner_email'], (string) $b['customer_email'] ) ) {
				ProfileStore::update( $profile, array( 'status' => 'retired' ) );
			}
		} else {
			ProfileService::staff_save( $b, $key, (array) wp_unslash( $_POST['values'] ?? array() ), substr( sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) ), 0, 60 ), $profile, 'confirm' === $do ? 'confirm' : ( $profile > 0 && $profile !== (int) ( $_POST['was'] ?? 0 ) ? 'move' : 'save' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- cleaned by ProfileRules
			if ( 'save' === $do && ! Scope::is_team_member() && isset( $_POST['warranty_until'] ) && ProfileService::has_owner( $b ) ) {
				$note  = sanitize_text_field( wp_unslash( $_POST['warranty_note'] ?? '' ) );
				$until = sanitize_text_field( wp_unslash( $_POST['warranty_until'] ) );
				$had   = array( (string) ( $visit['warranty_note'] ?? '' ), (string) ( $visit['warranty_until'] ?? '' ) );
				$slot  = ProfileService::slots( ( new BookingRepository() )->items( $id ) )[ $key ] ?? null;
				if ( $slot && array( $note, $until ) !== $had && ( '' !== $note || '' !== $until || '' !== $had[1] ) ) {
					$data = '' === $until && '' !== $note && '' === $had[1] ? null : ProfileRules::warranty( $note, $until, current_time( 'Y-m-d' ) );
					if ( null !== $data ) {
						ProfileStore::save_visit( $id, $slot['product_id'], $slot['variant_id'], $slot['unit'], $data );
					} else {
						$result = 'hvacb_warranty_error';
					}
				}
			}
		}
		wp_safe_redirect( add_query_arg( $result, 1, Scope::detail_url( $id ) ) . '#hvacb-units' );
		exit;
	}
}
