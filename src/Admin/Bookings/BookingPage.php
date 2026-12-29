<?php
namespace HVACB\Admin\Bookings;

use HVACB\Admin\TeamProfile;
use HVACB\Booking\BookingRepository;
use HVACB\Booking\BookingStatus;
use HVACB\Booking\LifecycleRules;
use HVACB\Booking\QuoteDrafts;
use HVACB\Commerce\CompletionPayment;
use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/**
 * The single booking screen. Sticky header with the main action; a Next step strip; a wide column (job, services
 * and parts, payment, the optional satisfaction, photo and next-service cards, notes, activity) beside a narrow
 * column (customer, technician, earlier bookings, and for managers location, customer record and policies).
 * The work, quotation, loyalty and note cards still come from their own classes.
 */
final class BookingPage {

	public static function render( int $id ): void {
		$repo = new BookingRepository();
		$b    = $repo->find( $id );
		if ( ! $b || ! Scope::can_see( $b ) ) {
			echo '<h1>' . esc_html__( 'Booking not found', 'hvacb' ) . '</h1><p><a href="' . esc_url( Scope::list_url() ) . '">&larr; ' . esc_html__( 'Back to all bookings', 'hvacb' ) . '</a></p>';
			return;
		}
		$lines = $repo->items( $id );
		$link  = $repo->order_link( $id );
		$quote = QuoteDrafts::for_booking( (int) $b['id'] );

		$css = HVACB_PATH . 'assets/css/booking-page.css';
		echo '<link rel="stylesheet" href="' . esc_url( HVACB_URL . 'assets/css/booking-page.css?ver=' . ( file_exists( $css ) ? filemtime( $css ) : HVACB_VERSION ) ) . '">';
		echo '<div class="hvacb-bp">';
		echo '<p class="hvacb-bp-crumb"><a href="' . esc_url( Scope::list_url() ) . '">' . esc_html__( 'Bookings', 'hvacb' ) . '</a></p>';

		self::header( $b, $lines );
		BookingDetail::notices();
		if ( 'reported' === (string) $b['payment_evidence_status'] ) {
			BookingDetail::payment_review_callout( $b );
		}
		BookingDetail::payment_expected_callout( $b );
		BookingDetail::plan_hint( $b );
		BookingJob::render( $b, $lines );
		BookingNextStep::render( $b, $quote, $link );
		BookingProfileCard::render( $b ); // which AC, vehicle or pet; first on a phone because the technician confirms it on site

		echo '<div class="hvacb-bp-grid"><div class="hvacb-bp-main">';
		self::work( $b, $lines, $link, $quote );
		if ( isset( $_GET['hvacb_work_added'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only message
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Order change recorded. Review the updated items, taxes and outstanding balance below.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['hvacb_recheck_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only message
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Order connection verified. You can review permitted edits again; no product or payment was added during recheck.', 'hvacb' ) . '</p></div>';
		}
		echo '<div id="hvacb-payment" class="hvacb-bp-section">';
		BookingPanels::payment_panel( $b, $link );
		echo '</div>';
		BookingLoyaltyCard::render( $b );
		\HVACB\Reputation\Satisfaction::card( $b );
		BookingPhotos::card( $b );
		BookingReturnCard::render( $b );
		BookingNotes::render( $b );
		echo '<div id="hvacb-records" class="hvacb-bp-section" aria-label="' . esc_attr__( 'Booking activity and related records', 'hvacb' ) . '">';
		BookingDetail::history_card( $b );
		BookingDetail::reputation_hint( $b );
		echo '</div>';
		echo '</div><aside class="hvacb-bp-rail" id="hvacb-service" aria-label="' . esc_attr__( 'Customer and service details', 'hvacb' ) . '">';
		BookingPanels::customer_card( $b );
		self::technician_card( $b, $lines );
		BookingStrip::earlier( $b );
		BookingPanels::manager_cards( $b, $link );
		echo '</aside></div></div>';
		self::script();
	}

	private static function jump_links(): void {
		$items = array(
			'#hvacb-job'      => __( 'Job', 'hvacb' ),
			'#hvacb-work'     => __( 'Services', 'hvacb' ),
			'#hvacb-payment'  => __( 'Payment', 'hvacb' ),
			'#hvacb-notes'    => __( 'Notes', 'hvacb' ),
			'#hvacb-records'  => __( 'Activity', 'hvacb' ),
		);
		echo '<nav class="hvacb-bp-jump" aria-label="' . esc_attr__( 'Booking sections', 'hvacb' ) . '">';
		foreach ( $items as $anchor => $label ) {
			echo '<a href="' . esc_attr( $anchor ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/** "Split AC deep service +2 · Tue 3 Nov, 10:00-12:00 · Booked online by the customer on 1 Nov". */
	private static function sub_line( array $b, array $lines ): string {
		$parts   = array();
		$parts[] = esc_html( (string) $b['booking_id'] );
		$parts[] = BookingStrip::booked_by( $b );
		return implode( ' &middot; ', $parts );
	}

	private static function header( array $b, array $lines ): void {
		list( $life, $life_tone ) = BookingStatus::lifecycle( $b );
		list( $pay, $pay_tone )   = BookingStatus::payment( $b );
		$word = Assignment::word();
		echo '<div class="hvacb-bp-head"><div class="hvacb-bp-title"><div class="hvacb-bp-line"><h1>' . esc_html( (string) $b['customer_name'] ) . '</h1>';
		echo '<span class="hvacb-bp-ref">' . esc_html( (string) $b['booking_id'] ) . '</span>';
		echo BookingDetail::badge( $life, $life_tone ) . BookingDetail::badge( $pay, $pay_tone ); // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes
		if ( self::assignable( $b ) ) {
			echo ! empty( $b['staff_id'] ) && 'suggested' !== (string) ( $b['staff_source'] ?? '' )
				? BookingDetail::badge( sprintf( /* translators: %s: team member name */ __( 'Assigned to %s', 'hvacb' ), Assignment::name( (int) $b['staff_id'] ) ), 'info' ) // phpcs:ignore WordPress.Security.EscapeOutput
				: BookingDetail::badge( sprintf( /* translators: %s: staff word */ __( 'Needs a %s', 'hvacb' ), strtolower( $word ) ), 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</div><p class="hvacb-bp-sub">' . self::sub_line( $b, $lines ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in sub_line()

		$ctx       = array( 'today' => current_time( 'Y-m-d' ), 'local_now' => current_time( 'Y-m-d H:i' ), 'now' => '' );
		$available = LifecycleRules::available( $b, $ctx );
		$primary   = '';
		foreach ( array( 'confirm', 'begin', 'complete' ) as $verb ) {
			if ( in_array( $verb, $available, true ) ) {
				$primary = $verb;
				break;
			}
		}
		$labels = array( 'confirm' => __( 'Confirm booking', 'hvacb' ), 'begin' => __( 'Start service', 'hvacb' ), 'complete' => __( 'Mark complete', 'hvacb' ) );
		echo '<div class="hvacb-bp-actions">';
		if ( $primary ) {
			self::action_form( $b, $primary, $labels[ $primary ], 'button button-primary' );
		}
		if ( in_array( 'reschedule', $available, true ) ) {
			echo '<button type="button" class="button" data-bp-resched>' . esc_html__( 'Reschedule', 'hvacb' ) . '</button>';
		}
		if ( 'in_progress' === (string) ( $b['fulfilment_status'] ?? '' ) && class_exists( '\\HVACB\\Automation\\WorkflowService' )
			&& \HVACB\Automation\WorkflowService::extensions( (int) $b['id'] ) < \HVACB\Automation\WorkflowService::MAX_EXTENSIONS
			&& in_array( (string) \HVACB\Automation\WorkflowPolicies::get()['service_complete'], array( 'one_tap', 'timed' ), true ) ) {
			self::more_time_form( $b );
		}
		$more = array_diff( $available, array( $primary, 'reschedule' ) );
		if ( $more ) {
			echo '<details class="hvacb-bp-menu"><summary class="button">' . esc_html__( 'More', 'hvacb' ) . ' &#9662;</summary><div class="hvacb-bp-menu-list">';
			foreach ( $more as $do ) {
				self::action_form( $b, $do, BookingStatus::action_label( $do ), BookingStatus::is_destructive( $do ) ? 'hvacb-bp-danger' : '' );
			}
			echo '</div></details>';
		}
		echo '</div></div>';
	}

	/** "Need more time": shown while a job is in progress and the prompt has not used up its two extra requests. */
	private static function more_time_form( array $b ): void {
		echo '<form method="post" class="hvacb-bp-moretime" style="display:inline-flex;gap:6px;align-items:center" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="extend">';
		wp_nonce_field( BookingActions::nonce( (int) $b['id'], 'extend' ) );
		echo '<select name="minutes" aria-label="' . esc_attr__( 'Ask again after', 'hvacb' ) . '">';
		foreach ( array( 15, 30, 60 ) as $m ) {
			echo '<option value="' . (int) $m . '">' . esc_html( sprintf( /* translators: %d: minutes */ __( 'Need %d more minutes', 'hvacb' ), $m ) ) . '</option>';
		}
		echo '</select><button type="submit" class="button">' . esc_html__( 'Remind me later', 'hvacb' ) . '</button></form>';
	}

	private static function action_form( array $b, string $do, string $label, string $class ): void {
		$danger  = BookingStatus::is_destructive( $do );
		$confirm = $danger ? ' onsubmit="return confirm(\'' . esc_js( __( 'Are you sure? This cannot be undone.', 'hvacb' ) ) . '\');"' : '';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $confirm . '>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
		echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		wp_nonce_field( BookingActions::nonce( (int) $b['id'], $do ) );
		if ( 'complete' === $do && '' === CompletionPayment::skip_reason( $b ) ) {
			// Owner's choice under Booking rules > When a job is finished. Show the balance so the person knows what will be recorded.
			$mode = CompletionPayment::mode();
			if ( 'ask' === $mode ) {
				echo '<label class="hvacb-bp-collect" style="display:inline-flex;gap:6px;align-items:center;margin-right:10px"><input type="checkbox" name="payment_collected" value="1"> '
					. esc_html( sprintf( /* translators: %s: amount */ __( 'Balance of %s was collected', 'hvacb' ), CompletionPayment::label( $b ) ) ) . '</label>';
				$want = \HVACB\Payments\PaymentChoice::expected( $b )['method'] ?: 'offline_payment';
				echo '<select name="payment_method" aria-label="' . esc_attr__( 'How it was paid', 'hvacb' ) . '" style="margin-right:10px">';
				foreach ( \HVACB\Admin\PaymentsToCheckPage::METHODS as $key => $name ) { echo '<option value="' . esc_attr( $key ) . '"' . selected( $want, $key, false ) . '>' . esc_html( $name ) . '</option>'; }
				echo '</select>';
			} elseif ( 'auto' === $mode ) {
				echo '<span class="hvacb-bp-collect">'
					. esc_html( sprintf( /* translators: %s: amount */ __( 'Also records %s as collected', 'hvacb' ), CompletionPayment::label( $b ) ) ) . '</span>';
			}
		}
		printf( '<button type="submit" class="%s">%s</button></form>', esc_attr( $class ), esc_html( $label ) );
	}

	/** Open, non-enquiry bookings in a business that assigns work. */
	private static function assignable( array $b ): bool {
		return AssignmentRules::NONE !== Assignment::mode() && 'success' === (string) $b['status'] && empty( $b['is_enquiry'] );
	}

	/** Services and parts, then the quotation (enquiries) or the order's add-item panel, in one section. */
	private static function work( array $b, array $lines, $link, $quote ): void {
		echo '<section id="hvacb-work" class="hvacb-bp-section" aria-label="' . esc_attr__( 'Services and parts', 'hvacb' ) . '">';
		$edit = array( 'panel' => '', 'note' => '' );
		// A converted quote is immutable history; only the native order is amended.
		if ( empty( $b['is_enquiry'] ) && $link && ! empty( $link['order_id'] ) && ( ! $quote || 'ordered' === (string) $quote['status'] ) ) {
			$edit = ExistingOrderEditor::workspace( $b );
		}
		if ( ! empty( $b['is_enquiry'] ) && $quote ) {
			echo '<details class="hvacb-source-request hvacb-bp-fold"><summary>' . esc_html__( 'Original booking request · indicative catalogue prices', 'hvacb' ) . '</summary>';
			BookingPanels::items_card( $b, $lines );
			echo '</details>';
		} else {
			BookingPanels::items_card( $b, $lines, $edit );
		}
		if ( ! empty( $b['is_enquiry'] ) || $quote ) {
			QuoteAdmin::render( $b );
		}
		echo '</section>';
	}

	/** Who is doing the job, and the way to give it to someone else. */
	private static function technician_card( array $b, array $lines ): void {
		$mode = Assignment::mode();
		if ( AssignmentRules::NONE === $mode || ! empty( $b['is_enquiry'] ) ) {
			return;
		}
		$word    = Assignment::word();
		$staff   = (int) ( $b['staff_id'] ?? 0 );
		$source  = (string) ( $b['staff_source'] ?? '' );
		$named   = $staff > 0 && 'suggested' !== $source;
		$open    = 'success' === (string) $b['status'] && ! in_array( (string) $b['fulfilment_status'], array( 'completed', 'no_show' ), true );
		$manager = $open && 0 === (int) Scope::staff_id() && current_user_can( 'hvacb_manage_bookings' );
		$how     = array( 'auto' => __( 'Assigned automatically', 'hvacb' ), 'customer' => __( 'Chosen by the customer', 'hvacb' ), 'owner' => __( 'Assigned by your team', 'hvacb' ), 'staff' => __( 'Booked by staff', 'hvacb' ), 'suggested' => __( 'Suggested, not confirmed', 'hvacb' ) );
		echo '<section class="hvacb-card hvacb-bp-tech" id="hvacb-technician"><div class="hvacb-bp-cardhead"><h2>' . esc_html( ucfirst( $word ) ) . '</h2></div>';
		if ( ! $named && $open ) {
			echo '<p class="hvacb-bp-alert">' . esc_html( sprintf( /* translators: %s: staff word */ __( 'Nobody is assigned yet. Pick a %s so the job is not missed.', 'hvacb' ), strtolower( $word ) ) ) . '</p>';
		}
		if ( $staff > 0 ) {
			$phone = class_exists( TeamProfile::class ) ? (string) TeamProfile::phone( $staff ) : '';
			echo '<div class="hvacb-bp-person"><span class="hvacb-bp-av">' . esc_html( BookingPanels::initials( Assignment::name( $staff ) ) ) . '</span><div><strong>' . esc_html( Assignment::name( $staff ) ) . '</strong>';
			$bits = array();
			if ( ! empty( $how[ $source ] ) ) {
				$bits[] = esc_html( $how[ $source ] );
			}
			if ( $phone ) {
				$bits[] = '<a href="tel:' . esc_attr( $phone ) . '">' . esc_html( $phone ) . '</a>';
			}
			echo '<span>' . implode( ' &middot; ', $bits ) . '</span></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- each part escaped above
		} elseif ( ! $open ) {
			echo '<p class="hvacb-cell-sub">' . esc_html__( 'No one was assigned to this booking.', 'hvacb' ) . '</p>';
		}
		if ( $manager ) {
			$pids     = array_values( array_filter( array_map( 'intval', array_column( $lines, 'product_id' ) ) ) );
			$eligible = Assignment::eligible_ids( $pids );
			$load     = Assignment::load();
			echo '<details class="hvacb-bp-pick"' . ( $named ? '' : ' open' ) . '><summary class="button">' . esc_html( $staff > 0 ? __( 'Change', 'hvacb' ) : __( 'Assign', 'hvacb' ) ) . '</summary>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( BookingActions::HOOK ) . '"><input type="hidden" name="booking" value="' . (int) $b['id'] . '"><input type="hidden" name="do" value="assign">';
			wp_nonce_field( BookingActions::nonce( (int) $b['id'], 'assign' ) );
			echo '<div class="hvacb-bp-options">';
			foreach ( Assignment::active_ids() as $sid ) {
				$ok   = in_array( $sid, $eligible, true );
				$busy = $ok && $sid !== $staff && Assignment::is_busy( $sid, $b );
				$note = ! $ok ? __( 'Does not take this service', 'hvacb' ) : ( $busy ? __( 'Busy at this time', 'hvacb' ) : sprintf( /* translators: %d: number of open jobs */ _n( '%d open job', '%d open jobs', (int) ( $load[ $sid ] ?? 0 ), 'hvacb' ), (int) ( $load[ $sid ] ?? 0 ) ) );
				printf( '<label class="%s"><input type="radio" name="staff_id" value="%d"%s%s> <span>%s</span><em>%s</em></label>',
					$ok && ! $busy ? '' : 'is-off', (int) $sid, checked( $sid, $staff, false ), $ok && ! $busy ? '' : ' disabled', esc_html( Assignment::name( $sid ) ), esc_html( $note ) );
			}
			if ( $staff > 0 ) {
				printf( '<label><input type="radio" name="staff_id" value="0"> <span>%s</span><em></em></label>', esc_html__( 'Remove assignment', 'hvacb' ) );
			}
			echo '</div><p><button type="submit" class="button button-primary">' . esc_html__( 'Save assignment', 'hvacb' ) . '</button></p></form></details>';
		}
		echo '</section>';
	}

	/** Phone: fold the action bar to one line. Everywhere: Reschedule, Add item and its tabs, the More menu, Copy address. */
	private static function script(): void {
		echo '<script>(function(){var d=document;'
			. 'if(window.matchMedia&&window.matchMedia("(max-width:782px), (min-width:783px) and (max-width:1100px) and (pointer:coarse)").matches){var a=d.querySelector(".hvacb-bp-actions");if(a&&a.children.length){var t=d.createElement("button");t.type="button";t.className="hvacb-bp-actions-toggle";var set=function(m){a.classList.toggle("is-min",m);d.body.classList.toggle("hvacb-actions-min",m);t.setAttribute("aria-expanded",m?"false":"true");t.textContent=m?"Show service actions ▴":"Hide service actions ▾";try{sessionStorage.setItem("hvacbActMin",m?"1":"0")}catch(e){}};t.addEventListener("click",function(){set(!a.classList.contains("is-min"))});a.insertBefore(t,a.firstChild);var s=null;try{s=sessionStorage.getItem("hvacbActMin")}catch(e){}set(s==="1")}}'
			. 'var rb=d.querySelector("[data-bp-resched]"),rd=d.getElementById("hvacb-resched");if(rb&&rd){rd.classList.add("is-driven");rb.addEventListener("click",function(){rd.open=true;rd.scrollIntoView({behavior:"smooth",block:"center"})})}'
			. 'var ab=d.querySelector("[data-bp-add]"),ap=d.getElementById("hvacb-add-panel");if(ab&&ap){var tg=function(o){ap.hidden=!o;ab.setAttribute("aria-expanded",o?"true":"false")};ab.addEventListener("click",function(){tg(ap.hidden)});var cl=ap.querySelector("[data-bp-add-close]");if(cl)cl.addEventListener("click",function(){tg(false)});'
			. 'var tabs=ap.querySelectorAll(".hvacb-bp-addtabs [data-pane]"),panes=ap.querySelectorAll(".hvacb-bp-pane"),mode=ap.querySelector("[data-bp-mode]"),sub=ap.querySelector("[data-bp-submit]");'
			. 'var show=function(k){tabs.forEach(function(x){x.setAttribute("aria-selected",x.getAttribute("data-pane")===k?"true":"false");if(x.getAttribute("data-pane")===k&&sub)sub.textContent=x.getAttribute("data-label")});panes.forEach(function(p){var on=p.getAttribute("data-pane")===k;p.hidden=!on;p.querySelectorAll("input,select,textarea").forEach(function(f){f.disabled=!on})});if(mode)mode.value=k};'
			. 'tabs.forEach(function(x){x.addEventListener("click",function(){show(x.getAttribute("data-pane"))})});if(mode)show(mode.value)}'
			. 'var hs=d.getElementById("hvacb-history");if(hs){var oh=function(){if(location.hash==="#hvacb-records"||location.hash==="#hvacb-history"){hs.open=true}};oh();window.addEventListener("hashchange",oh);d.querySelectorAll("a[href=\\"#hvacb-records\\"]").forEach(function(l){l.addEventListener("click",function(){hs.open=true})})}'
			. 'd.addEventListener("click",function(e){d.querySelectorAll(".hvacb-bp-menu[open]").forEach(function(m){if(!m.contains(e.target))m.open=false});var b=e.target.closest&&e.target.closest("[data-bp-copy]");if(!b)return;var t=b.getAttribute("data-bp-copy"),o=b.textContent;function ok(){b.textContent="Copied";setTimeout(function(){b.textContent=o},1500)}if(navigator.clipboard){navigator.clipboard.writeText(t).then(ok)}else{var x=d.createElement("textarea");x.value=t;d.body.appendChild(x);x.select();try{d.execCommand("copy");ok()}catch(err){}d.body.removeChild(x)}});'
			. '})();</script>';
	}
}
