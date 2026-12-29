<?php
namespace HVACB\Admin\Bookings;

use HVACB\Booking\BookingRepository;
use HVACB\Booking\QuoteDrafts;
use HVACB\Booking\QuoteFlow;
use HVACB\Booking\QuotePolicy;
use HVACB\Booking\QuoteOrders;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/**
 * Booking-linked quotation workspace. Draft work uses the shared item picker,
 * while approval and native-order conversion stay in their existing workflows.
 */
final class QuoteAdmin {
	const HOOK = 'hvacb_quote_draft';

	public static function register(): void {
		add_action( 'admin_post_' . self::HOOK, array( __CLASS__, 'handle' ) );
	}

	private static function action( int $id, string $verb ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::HOOK ) . '">';
		echo '<input type="hidden" name="booking" value="' . $id . '">';
		echo '<input type="hidden" name="do" value="' . esc_attr( $verb ) . '">';
		wp_nonce_field( 'hvacb_quote_' . $id );
	}

	private static function button( int $id, string $verb, string $caption ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
		self::action( $id, $verb );
		echo '<button type="submit" class="button">' . esc_html( $caption ) . '</button></form>';
	}

	/** Record a conversation on the quote itself, not during booking checkout. */
	private static function verbal_form( int $id, array $quote ): void {
		if ( ! current_user_can( 'hvacb_manage_settings' )
			|| ! in_array( (string) $quote['status'], array( 'draft', 'sent' ), true ) ) { return;
		}
		$multi = \HVACB\Booking\QuoteOptions::enabled( $quote );
		$options = \HVACB\Booking\QuoteOptions::all( $quote );
		echo '<details style="margin:12px 0"><summary><strong>' .
			esc_html__( 'Customer agreed verbally? Record approval', 'hvacb' ) . '</strong></summary>';
		echo '<p class="description">' . esc_html__( 'Record this only after confirming the complete scope and price with the customer. This is a manager-attested conversation, not a customer signature.', 'hvacb' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::action( $id, 'approve_verbal' );
		echo '<input type="hidden" name="quote_version" value="' . (int) $quote['version'] . '">';
		if ( $multi ) {
			echo '<p><label><strong>' . esc_html__( 'Agreed quotation', 'hvacb' ) . '</strong><br><select name="verbal_option_key" required>';
			echo '<option value="">' . esc_html__( 'Select agreed option', 'hvacb' ) . '</option>';
			foreach ( $options as $key => $option ) {
				echo '<option value="' . esc_attr( $key ) . '">' .
					esc_html( (string) $option['title'] . ' — ' . Currency::format( (int) ( $option['pricing']['total_minor'] ?? 0 ), (string) $quote['currency'] ) ) .
					'</option>';
			}
			echo '</select></label></p>';
		} else {
			echo '<input type="hidden" name="verbal_option_key" value="basic">';
			echo '<p><strong>' . esc_html__( 'Agreed total:', 'hvacb' ) . '</strong> ' .
				esc_html( Currency::format( (int) ( $options['basic']['pricing']['total_minor'] ?? 0 ), (string) $quote['currency'] ) ) . '</p>';
		}
		echo '<p><label><strong>' . esc_html__( 'Conversation', 'hvacb' ) .
			'</strong><br><select name="verbal_channel"><option value="phone">' .
			esc_html__( 'Phone call', 'hvacb' ) . '</option><option value="in_person">' .
			esc_html__( 'In person', 'hvacb' ) . '</option></select></label></p>';
		echo '<p><label>' . esc_html__( 'Notes (optional)', 'hvacb' ) .
			'<br><textarea name="verbal_note" rows="2" maxlength="1700" style="width:100%"></textarea></label></p>';
		echo '<p><label><input type="checkbox" name="verbal_attest" value="1" required> ' .
			esc_html__( 'I confirm the customer agreed to the chosen scope and total during this conversation.', 'hvacb' ) .
			'</label></p>';
		echo '<p><button class="button button-primary" type="submit">' .
			esc_html__( 'Record verbal approval', 'hvacb' ) . '</button></p></form></details>';
	}

	public static function render( array $booking ): void {
		$id = (int) $booking['id'];
		$quote = QuoteDrafts::for_booking( $id );
		echo '<section class="hvacb-card" id="hvacb-quotation"><h2>' . esc_html__( 'Quotation & job scope', 'hvacb' ) . '</h2>';
		if ( ! $quote ) {
			echo '<p>' . esc_html__( 'The customer requested an estimate. Create a private quotation draft to record inspection findings and price this specific booking. The catalogue will not be modified.', 'hvacb' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::action( $id, 'start' );
			echo '<button class="button button-primary">' . esc_html__( 'Start quotation', 'hvacb' ) . '</button></form></section>';
			return;
		}
		$multi = \HVACB\Booking\QuoteOptions::enabled( $quote );
		$available = \HVACB\Booking\QuoteOptions::all( $quote );
		$edit_key = isset( $_GET['quote_option'] ) ? sanitize_key( wp_unslash( $_GET['quote_option'] ) ) : 'basic';
		if ( ! isset( $available[$edit_key] ) ) { $edit_key = 'basic';
		}
		$editing = $available[$edit_key];
		$lines = (array) $editing['lines'];
		echo '<p><strong>' . esc_html__( 'Quotation', 'hvacb' ) . ' v' . (int) $quote['version'] . '</strong> · ' . esc_html__( 'Booking-specific prices. This is not yet an order.', 'hvacb' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Build a job-specific scope using catalogue services and one-off labour or parts. Staff price limits and manager review rules apply when sending. Approval can be recorded through the secure customer link or as a manager-attested verbal agreement.', 'hvacb' ) . '</p>';
		// Quote lifecycle is operationally visible after conversion as well.
		global $wpdb;
		$history = $wpdb->get_results( $wpdb->prepare(
			"SELECT version,event_type,actor_user_id,signed_name,created_at FROM {$wpdb->prefix}hvacb_quote_events WHERE quote_id=%d ORDER BY id DESC LIMIT 12",
			(int) $quote['id']
		), ARRAY_A ) ?: array();
		if ( $history ) {
			echo '<details><summary>' . esc_html__( 'Quotation history', 'hvacb' ) . '</summary><ul>';
			foreach ( $history as $event ) {
				echo '<li>' . esc_html( get_date_from_gmt( (string) $event['created_at'], 'M j, Y g:i a' ) ) .
					' · v' . (int) $event['version'] . ' · ' . esc_html( ucwords( str_replace( '_', ' ', (string) $event['event_type'] ) ) ) .
					( '' !== (string) $event['signed_name'] ? ' · ' . esc_html( (string) $event['signed_name'] ) : '' ) . '</li>';
			}
			echo '</ul></details>';
		}
		if ( 'draft' !== (string) $quote['status'] ) {
			$status = (string) $quote['status'];
			echo '<p><strong>' . esc_html( ucwords( str_replace( '_', ' ', $status ) ) ) . '</strong>';
			if ( 'approved' === $status && QuoteFlow::has_verbal_approval( $quote ) ) {
				echo ' · ' . esc_html__( 'Verbal customer agreement recorded by staff', 'hvacb' );
			} elseif ( '' !== (string) ( $quote['signed_name'] ?? '' ) ) {
				echo ' · ' . esc_html( (string) $quote['signed_name'] );
			}
			echo '</p>';
			if ( 'approved' === $status && QuoteFlow::has_verbal_approval( $quote )
				&& '' !== (string) ( $quote['decision_note'] ?? '' ) ) {
				echo '<p class="description">' . esc_html( (string) $quote['decision_note'] ) . '</p>';
			}
			$selected = \HVACB\Booking\QuoteOptions::choice( $quote );
			$pricing = $selected ? (array) $selected['pricing'] : QuoteDrafts::pricing( $quote );
			if ( $selected && 'approved' === $status ) { echo '<p><strong>' . esc_html__( 'Approved option:', 'hvacb' ) . '</strong> ' . esc_html( (string) $selected['title'] ) . '</p>';
			}
			echo '<p>' . esc_html__( 'Quotation total:', 'hvacb' ) . ' ' . esc_html( Currency::format( (int) ( $pricing['total_minor'] ?? 0 ), (string) $quote['currency'] ) ) . '</p>';
			if ( 'sent' === $status ) {
				echo '<p>' . esc_html__( 'Awaiting customer response. Resending invalidates the previous link.', 'hvacb' ) . '</p>';
				if ( true === QuotePolicy::can_send( $booking, $quote, get_current_user_id() ) ) {
					self::button( $id, 'send', __( 'Resend quotation', 'hvacb' ) );
				}
			}
			if ( 'sent' === $status ) { self::verbal_form( $id, $quote );
			}
			if ( current_user_can( 'hvacb_manage_settings' ) ) {
				if ( in_array( $status, array( 'sent', 'declined', 'changes_requested', 'approved' ), true ) ) {
					self::button( $id, 'reopen', __( 'Prepare revised quotation', 'hvacb' ) );
				}
				if ( 'approved' === $status ) {
					echo '<p>' . esc_html__( 'Customer approval recorded. The native order will use this approved quote revision.', 'hvacb' ) . '</p>';
					self::button( $id, 'convert', __( 'Create approved order', 'hvacb' ) );
				}
			}
			echo '</section>';
			return;
		}
		if ( $multi ) {
			$are_copies = \HVACB\Booking\QuoteOptions::has_duplicated_choices( $quote );
			if ( $are_copies ) {
				echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Some options are copies, not recommendations.', 'hvacb' ) . '</strong> ' . esc_html__( 'Change the work, final price or customer-facing terms of each option. Identical alternatives cannot be sent to the customer.', 'hvacb' ) . '</p></div>';
			}
			echo '<h3>' . esc_html__( 'Optional alternative quotations', 'hvacb' ) . '</h3><div style="display:flex;flex-wrap:wrap;gap:12px;margin:12px 0">';
			foreach ( $available as $key => $option ) {
				$link = add_query_arg( 'quote_option', $key, Scope::detail_url( $id ) ) . '#hvacb-quotation';
				echo '<a class="button ' . ( $edit_key === $key ? 'button-primary' : '' ) . '" href="' . esc_url( $link ) . '">' .
					esc_html( (string) $option['title'] ) . ' · ' . esc_html( Currency::format( (int) ( $option['pricing']['total_minor'] ?? 0 ), (string) $quote['currency'] ) ) .
					' — ' . esc_html__( 'Edit', 'hvacb' ) . '</a>';
			}
			echo '</div><p class="description">' . esc_html__( 'You define the difference between each option; no repairs or services are recommended automatically. The customer selects one, not three separate orders.', 'hvacb' ) . '</p>';
		}
		echo '<details style="margin:12px 0"><summary>' .
			esc_html__( 'Advanced: alternative proposals', 'hvacb' ) . '</summary>';
		echo '<p class="description">' .
			esc_html__( 'Optional. Most service bookings need one quotation. Offer alternatives only when needed.', 'hvacb' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-bottom:12px">';
		self::action( $id, 'toggle_options' );
		echo '<input type="hidden" name="quote_version" value="' . (int) $quote['version'] . '">';
		echo '<input type="hidden" name="enable_options" value="' . ( $multi ? '0' : '1' ) . '">';
		echo '<button class="button" type="submit">' . esc_html( $multi ? __( 'Use one quotation instead', 'hvacb' ) : __( 'Make 3 alternatives from this quote', 'hvacb' ) ) . '</button></form>';
		echo '</details>';
		$pricing = (array) $editing['pricing'];
		$billing = json_decode( (string) ( $quote['billing_json'] ?? '' ), true );
		$billing = is_array( $billing ) ? $billing : array();
		$decimals = Currency::decimals( (string) $quote['currency'] );
		$scale = (int) pow( 10, $decimals );
		echo '<div class="hvacb-quote-current-work"><h3>' . esc_html__( 'Current quoted items', 'hvacb' ) . '</h3>';
		echo '<ul class="hvacb-quote-current-work__list">';
		foreach ( $lines as $line ) {
			$total = (int) ( $line['quantity'] ?? 0 ) * (int) ( $line['unit_minor'] ?? 0 );
			echo '<li><span><strong>' . esc_html( (string) ( $line['name'] ?? '' ) ) . '</strong><small>' .
				esc_html( sprintf( __( 'Quantity: %d', 'hvacb' ), (int) ( $line['quantity'] ?? 0 ) ) ) .
				'</small></span><strong>' . esc_html( Currency::format( $total, (string) $quote['currency'] ) ) . '</strong></li>';
		}
		echo '</ul><p class="description">' . esc_html__( 'Current draft quotation total (including applicable tax):', 'hvacb' ) . ' <strong>' .
			esc_html( Currency::format( (int) ( $pricing['total_minor'] ?? $quote['subtotal_minor'] ), (string) $quote['currency'] ) ) . '</strong></p></div>';
		self::work_add_forms( $id, $quote, $edit_key, $lines );
		echo '<details class="hvacb-work-add hvacb-quote-edit-existing" ' . ( (int) $quote['version'] <= 1 ? 'open' : '' ) . '>';
		echo '<summary><strong>' . esc_html__( 'Edit existing quantities, prices, terms & tax details', 'hvacb' ) . '</strong></summary>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::action( $id, 'save' );
		echo '<input type="hidden" name="quote_option_key" value="' . esc_attr( $edit_key ) . '">';
		if ( $multi ) {
			echo '<p><label><strong>' . esc_html__( 'Option name', 'hvacb' ) . '</strong><br><input type="text" maxlength="100" required name="quote_option_title" value="' . esc_attr( (string) $editing['title'] ) . '" style="min-width:240px"></label></p>';
		}
		echo '<input type="hidden" name="quote_version" value="' . (int) $quote['version'] . '">';
		echo '<h3 class="hvacb-quote-edit-heading">' . esc_html__( 'Edit existing quoted items', 'hvacb' ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product / service', 'hvacb' ) . '</th><th>' . esc_html__( 'Qty', 'hvacb' ) . '</th><th>' . esc_html__( 'Unit price (this booking)', 'hvacb' ) . '</th><th>' . esc_html__( 'Remove', 'hvacb' ) . '</th></tr></thead><tbody>';
		foreach ( $lines as $i => $line ) {
			$base = 'lines[' . (int) $i . ']';
			$unit = number_format( (int) $line['unit_minor'] / $scale, $decimals, '.', '' );
			echo '<tr><td>' . esc_html( (string) $line['name'] ) . '<input type="hidden" name="' . esc_attr( $base . '[variation_id]' ) . '" value="' . (int) $line['variation_id'] . '">';
			if ( 'custom' === (string) ( $line['kind'] ?? '' ) ) {
				echo '<input type="hidden" name="' . esc_attr( $base . '[kind]' ) . '" value="custom">';
				echo '<input type="hidden" name="' . esc_attr( $base . '[name]' ) . '" value="' . esc_attr( (string) $line['name'] ) . '">';
				echo '<input type="hidden" name="' . esc_attr( $base . '[custom_type]' ) . '" value="' . esc_attr( (string) ( $line['custom_type'] ?? 'part' ) ) . '">';
			} else {
				echo '<p class="description">' . esc_html__( 'Catalogue:', 'hvacb' ) . ' ' . esc_html( Currency::format( (int) $line['catalogue_minor'], (string) $quote['currency'] ) ) . '</p>';
			}
			echo '</td>';
			echo '<td><input type="number" name="' . esc_attr( $base . '[quantity]' ) . '" min="1" max="999" value="' . (int) $line['quantity'] . '" style="width:74px" required></td>';
			echo '<td><input type="number" name="' . esc_attr( $base . '[unit_price]' ) . '" min="0" step="' . esc_attr( 0 === $decimals ? '1' : '0.' . str_repeat( '0', $decimals - 1 ) . '1' ) . '" value="' . esc_attr( $unit ) . '" style="width:125px" required></td>';
			echo '<td><input type="checkbox" name="' . esc_attr( $base . '[remove]' ) . '" value="1"></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Changes here are only applied when you save this quotation revision. Add new items using the separate controls above.', 'hvacb' ) . '</p>';
		echo '<details><summary>' . esc_html__( 'Billing address for tax preview', 'hvacb' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'Tax follows store rules. Enter the customer billing address before sending a binding quotation.', 'hvacb' ) . '</p>';
		foreach ( array( 'line1' => 'Street', 'line2' => 'Address line 2', 'city' => 'City', 'state' => 'State', 'postcode' => 'ZIP / postal code', 'country' => 'Country code (US, IN, etc.)' ) as $key => $label ) {
			echo '<p><label>' . esc_html( $label ) . ' <input name="billing[' . esc_attr( $key ) . ']" type="text" value="' . esc_attr( (string) ( $billing[ $key ] ?? '' ) ) . '" maxlength="190"></label></p>';
		}
		echo '</details>';
		echo '<p><label><strong>' . esc_html__( 'Customer-visible scope, exclusions and terms', 'hvacb' ) . '</strong><br>';
		echo '<textarea name="quote_public_notes" rows="3" maxlength="2000" style="width:100%">' . esc_textarea( (string) ( $editing['public_notes'] ?? '' ) ) . '</textarea></label></p>';
		echo '<p><strong>' . esc_html__( 'Pricing preview:', 'hvacb' ) . '</strong> ';
		echo esc_html( Currency::format( (int) ( $pricing['total_minor'] ?? $quote['subtotal_minor'] ), (string) $quote['currency'] ) );
		echo ' · ' . esc_html( 'calculated' === (string) ( $pricing['tax_status'] ?? '' ) ? __( 'Tax calculated', 'hvacb' ) : __( 'Tax pending / not applicable', 'hvacb' ) ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Estimated pre-tax subtotal:', 'hvacb' ) . '</strong> ' . esc_html( Currency::format( (int) ( $pricing['subtotal_minor'] ?? $quote['subtotal_minor'] ), (string) $quote['currency'] ) ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Tax and payment are not finalized in a draft. Save revisions before showing a customer a quotation. The final approved order will use live store pricing and tax calculations.', 'hvacb' ) . '</p>';
		echo '<p class="hvacb-quote-save"><button class="button button-primary" type="submit" name="submit_quote" value="save">' . esc_html__( 'Save quotation changes', 'hvacb' ) . '</button>';
		echo '<span class="description">' . esc_html__( 'A saved draft is not sent to the customer and does not create an order.', 'hvacb' ) . '</span></p>';
		echo '</form></details>';
		self::verbal_form( $id, $quote );
		$assessment = QuotePolicy::assessment( $booking, $quote );
		if ( ! $assessment['staff_eligible'] ) {
			echo '<p><strong>' . esc_html__( 'Manager review is required for this quotation:', 'hvacb' ) . '</strong></p><ul>';
			foreach ( $assessment['reasons'] as $reason ) { echo '<li>' . esc_html( $reason ) . '</li>';
			}
			echo '</ul>';
		}
		if ( 'address_required' === (string) ( $pricing['tax_status'] ?? '' ) ) {
			echo '<p class="description">' . esc_html__( 'Save complete billing details and tax preview before sending.', 'hvacb' ) . '</p>';
		} elseif ( \HVACB\Booking\QuoteOptions::has_duplicated_choices( $quote ) ) {
			echo '<p class="description">' . esc_html__( 'Finish differentiating the quotation choices before sending. Identical alternatives are not allowed.', 'hvacb' ) . '</p>';
		} elseif ( true === QuotePolicy::can_send( $booking, $quote, get_current_user_id() ) ) {
			self::button( $id, 'send', __( 'Review and send quotation', 'hvacb' ) );
		} else {
			echo '<p class="description">' . esc_html__( 'Save the draft. A manager or owner must review and send it.', 'hvacb' ) . '</p>';
		}

		echo '</section>';
	}


	/**
	 * Independent Add forms, sharing the same UI as fixed-price orders.
	 * They never submit unsaved quote edits and cannot nest within Save Quote.
	 */
	private static function work_add_forms( int $id, array $quote, string $option_key, array $lines ): void {
		$selected = array();
		foreach ( $lines as $line ) {
			if ( 'custom' !== (string) ( $line['kind'] ?? '' ) && (int) ( $line['variation_id'] ?? 0 ) > 0 ) {
				$selected[] = (int) $line['variation_id'];
			}
		}
		echo '<div class="hvacb-quote-work-actions">';
		echo '<p class="description">' . esc_html__( 'Adding an item uses the last saved quotation and creates a new draft revision. Save any changes in the editor below before adding new work.', 'hvacb' ) . '</p>';
		echo '<details class="hvacb-work-add hvacb-work-add--quote"><summary><strong>' .
			esc_html__( '+ Add product, service or part', 'hvacb' ) . '</strong></summary>';
		echo '<p class="description">' . esc_html__( 'Adds a product to the draft quotation, not to an order.', 'hvacb' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::action( $id, 'add_item' );
		echo '<input type="hidden" name="quote_version" value="' . (int) $quote['version'] . '">';
		echo '<input type="hidden" name="quote_option_key" value="' . esc_attr( $option_key ) . '">';
		WorkItemFields::catalogue( (string) $quote['currency'], $selected, 'add_variation_id', 'add_quantity', 'add_price', true );
		echo '<p><button class="button button-primary" type="submit">' .
			esc_html__( 'Add item to quotation', 'hvacb' ) . '</button></p></form></details>';
		echo '<details class="hvacb-work-add hvacb-work-add--quote"><summary><strong>' .
			esc_html__( '+ Add one-off labour or custom part', 'hvacb' ) . '</strong></summary>';
		echo '<p class="description">' . esc_html__( 'This is a booking-only charge. It becomes a native order item after quote approval.', 'hvacb' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::action( $id, 'add_custom' );
		echo '<input type="hidden" name="quote_version" value="' . (int) $quote['version'] . '">';
		echo '<input type="hidden" name="quote_option_key" value="' . esc_attr( $option_key ) . '">';
		WorkItemFields::custom( (string) $quote['currency'], 'custom_type', 'custom_name', 'custom_qty', 'custom_price', true );
		echo '<p><button class="button button-primary" type="submit">' .
			esc_html__( 'Add custom item to quotation', 'hvacb' ) . '</button></p></form></details></div>';
	}

	/** Reuse the SAVED option snapshot, not browser-supplied unsaved lines. */
	private static function saved_entries( array $lines, int $decimals ): array {
		$scale = (int) pow( 10, $decimals );
		$entries = array();
		foreach ( $lines as $line ) {
			$minor = (int) ( $line['unit_minor'] ?? 0 );
			$price = (string) intdiv( $minor, $scale );
			if ( $decimals ) { $price .= '.' . str_pad( (string) ( $minor % $scale ), $decimals, '0', STR_PAD_LEFT );
			}
			$entries[] = array(
				'kind' => (string) ( $line['kind'] ?? 'catalogue' ),
				'name' => (string) ( $line['name'] ?? '' ),
				'custom_type' => (string) ( $line['custom_type'] ?? 'part' ),
				'variation_id' => (int) ( $line['variation_id'] ?? 0 ),
				'quantity' => (int) ( $line['quantity'] ?? 0 ),
				'unit_price' => $price,
			);
		}
		return $entries;
	}

	public static function handle(): void {
		$id = isset( $_POST['booking'] ) ? absint( $_POST['booking'] ) : 0;
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! $id || ! wp_verify_nonce( $nonce, 'hvacb_quote_' . $id ) || ! current_user_can( 'hvacb_manage_bookings' ) ) {
			wp_die( esc_html__( 'You cannot edit this quotation.', 'hvacb' ), 403 );
		}
		$booking = ( new BookingRepository() )->find( $id );
		if ( ! $booking || ! Scope::can_see( $booking ) ) {
			wp_die( esc_html__( 'Booking not found.', 'hvacb' ), 404 );
		}
		$verb = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'start' === $verb ) {
			$result = QuoteDrafts::start( $booking, get_current_user_id() );
		} elseif ( 'save' === $verb ) {
			$version = isset( $_POST['quote_version'] ) ? absint( $_POST['quote_version'] ) : 0;
			$entries = isset( $_POST['lines'] ) && is_array( $_POST['lines'] ) ? map_deep( wp_unslash( $_POST['lines'] ), 'sanitize_text_field' ) : array();
			$existing_quote = QuoteDrafts::for_booking( $id );
			$notes = $existing_quote ? (string) $existing_quote['notes'] : '';
			$result = QuoteDrafts::save( $booking, $entries, $version, $notes, get_current_user_id(), 0,
				isset( $_POST['billing'] ) && is_array( $_POST['billing'] ) ? map_deep( wp_unslash( $_POST['billing'] ), 'sanitize_text_field' ) : array(),
				isset( $_POST['quote_public_notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['quote_public_notes'] ) ) : '',
				isset( $_POST['quote_option_key'] ) ? sanitize_key( wp_unslash( $_POST['quote_option_key'] ) ) : 'basic',
				isset( $_POST['quote_option_title'] ) ? sanitize_text_field( wp_unslash( $_POST['quote_option_title'] ) ) : '' );
		} elseif ( in_array( $verb, array( 'add_item', 'add_custom' ), true ) ) {
			$version = isset( $_POST['quote_version'] ) ? absint( $_POST['quote_version'] ) : 0;
			$quote = QuoteDrafts::for_booking( $id );
			$key = isset( $_POST['quote_option_key'] ) ? sanitize_key( wp_unslash( $_POST['quote_option_key'] ) ) : 'basic';
			$available = $quote ? \HVACB\Booking\QuoteOptions::all( $quote ) : array();
			if ( ! $quote || 'draft' !== (string) $quote['status'] || ! isset( $available[$key] ) ) {
				$result = new \WP_Error( 'quote_option_unavailable', __( 'Reload the draft before adding new work.', 'hvacb' ) );
			} elseif ( $version !== (int) $quote['version'] ) {
				$result = new \WP_Error( 'quote_changed', __( 'The quotation was edited. Reload before adding new work.', 'hvacb' ) );
			} else {
				$option = $available[$key];
				$decimals = Currency::decimals( (string) $quote['currency'] );
				$entries = self::saved_entries( (array) $option['lines'], $decimals );
				$add = 'add_item' === $verb ? absint( $_POST['add_variation_id'] ?? 0 ) : 0;
				if ( 'add_item' === $verb && ! $add ) {
					$result = new \WP_Error( 'quote_add_missing', __( 'Select a product or service to add.', 'hvacb' ) );
				} else {
					if ( 'add_custom' === $verb ) {
						$entries[] = array(
							'kind' => 'custom',
							'name' => isset( $_POST['custom_name'] ) ? sanitize_text_field( wp_unslash( $_POST['custom_name'] ) ) : '',
							'custom_type' => isset( $_POST['custom_type'] ) ? sanitize_key( wp_unslash( $_POST['custom_type'] ) ) : 'labour',
							'quantity' => absint( $_POST['custom_qty'] ?? 0 ),
							'unit_price' => isset( $_POST['custom_price'] ) ? sanitize_text_field( wp_unslash( $_POST['custom_price'] ) ) : '',
						);
					}
					$billing = json_decode( (string) ( $quote['billing_json'] ?? '' ), true );
					$result = QuoteDrafts::save( $booking, $entries, $version, (string) ( $quote['notes'] ?? '' ),
						get_current_user_id(), $add, is_array( $billing ) ? $billing : array(),
						(string) ( $option['public_notes'] ?? '' ), $key, (string) $option['title'],
						'add_item' === $verb ? absint( $_POST['add_quantity'] ?? 0 ) : 1,
						'add_item' === $verb && isset( $_POST['add_price'] ) ? sanitize_text_field( wp_unslash( $_POST['add_price'] ) ) : '' );
				}
			}
		} elseif ( 'toggle_options' === $verb ) {
			$version = isset( $_POST['quote_version'] ) ? absint( $_POST['quote_version'] ) : 0;
			$enable = '1' === (string) ( $_POST['enable_options'] ?? '' );
			$result = \HVACB\Booking\QuoteOptions::toggle( $booking, get_current_user_id(), $version, $enable );
		} elseif ( 'approve_verbal' === $verb ) {
			$result = QuoteFlow::record_verbal_approval(
				$booking,
				get_current_user_id(),
				absint( $_POST['quote_version'] ?? 0 ),
				isset( $_POST['verbal_option_key'] ) ? sanitize_key( wp_unslash( $_POST['verbal_option_key'] ) ) : '',
				isset( $_POST['verbal_channel'] ) ? sanitize_key( wp_unslash( $_POST['verbal_channel'] ) ) : '',
				isset( $_POST['verbal_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['verbal_note'] ) ) : '',
				'1' === (string) ( $_POST['verbal_attest'] ?? '' )
			);
		} elseif ( 'send' === $verb ) {
			$result = QuoteFlow::send( $booking, get_current_user_id() );
		} elseif ( 'reopen' === $verb ) {
			$result = QuoteFlow::reopen( $booking, get_current_user_id() );
		} elseif ( 'convert' === $verb ) {
			$result = QuoteOrders::convert( $booking, get_current_user_id() );
		} else {
			$result = new \WP_Error( 'quote_action_invalid', __( 'Unknown quotation action.', 'hvacb' ) );
		}
		$back = Scope::detail_url( $id );
		if ( in_array( $verb, array( 'save', 'add_item', 'add_custom' ), true ) ) {
			$back = add_query_arg( 'quote_option',
				isset( $_POST['quote_option_key'] ) ? sanitize_key( wp_unslash( $_POST['quote_option_key'] ) ) : 'basic', $back );
		}
		$url = $back . '#hvacb-quotation';
		$url = is_wp_error( $result )
			? add_query_arg( 'hvacb_error', rawurlencode( $result->get_error_message() ), $back ) . '#hvacb-quotation'
			: add_query_arg( 'hvacb_done', 'quote_' . $verb, $back ) . '#hvacb-quotation';
		wp_safe_redirect( $url );
		exit;
	}
}
