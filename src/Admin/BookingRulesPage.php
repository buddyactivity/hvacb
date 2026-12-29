<?php
namespace HVACB\Admin;

use HVACB\Booking\BookingService;
use HVACB\Booking\QuotePolicy;
use HVACB\Booking\WhatsAppShare;
use HVACB\Automation\WorkflowPolicies;
use HVACB\Core\AccessControl;
use HVACB\Team\Assignment;
use HVACB\Team\AssignmentRules;

defined( 'ABSPATH' ) || exit;

/** HVACB > Booking rules: how bookings are taken, assigned, confirmed and quoted. */
final class BookingRulesPage {
	const PAGE   = 'hvacb-booking-rules';
	const CAP    = 'hvacb_manage_settings';
	const NONCE  = 'hvacb_booking_rules_save';
	const OPTION = 'hvacb_booking';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 20 );
		add_action( 'admin_post_hvacb_booking_rules', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function add_menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Booking rules', 'hvacb' ), __( 'Booking rules', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function assets(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		$cv = (string) @filemtime( HVACB_PATH . 'assets/css/booking-rules.css' );
		$jv = (string) @filemtime( HVACB_PATH . 'assets/js/booking-rules.js' );
		$kv = (string) @filemtime( HVACB_PATH . 'assets/js/booking-rules-closeout.js' );
		wp_enqueue_style( 'hvacb-booking-rules', \HVACB\Support\Assets::url( 'assets/css/booking-rules.css' ), array(), $cv ?: HVACB_VERSION );
		wp_enqueue_script( 'hvacb-booking-rules', \HVACB\Support\Assets::url( 'assets/js/booking-rules.js' ), array(), $jv ?: HVACB_VERSION, true );
		// Live summary for "When a job is finished"; must load after the main script.
		wp_enqueue_script( 'hvacb-booking-rules-closeout', \HVACB\Support\Assets::url( 'assets/js/booking-rules-closeout.js' ), array( 'hvacb-booking-rules' ), $kv ?: HVACB_VERSION, true );
	}

	/** key => label, help. */
	private static function switches(): array {
		return array(
			'appointments_enabled' => array( __( 'Offer appointments', 'hvacb' ), __( 'Customers pick a date and time. Turn off to take requests without a time.', 'hvacb' ) ),
			'require_postcode'     => array( __( 'Ask for a postcode at the customer\'s address', 'hvacb' ), __( 'Required when the visit is at the customer\'s place.', 'hvacb' ) ),
			'enquiry_estimates'    => array( __( 'Estimate-priced services start as an enquiry', 'hvacb' ), __( 'On: prepare a quotation and obtain customer approval before creating an order. Off: an order is created at the indicative catalogue price.', 'hvacb' ) ),
			'show_duration'        => array( __( 'Show how long a service takes', 'hvacb' ), __( 'Customers see "60 min" next to a service. Turning this off only hides it from customers; the time still blocks your team\'s calendar. Salons, pet care, driving schools, law, auto and HVAC start with this on.', 'hvacb' ) ),
			'enquiry_team'         => array( __( 'Bookings your team takes for a customer start as an enquiry', 'hvacb' ), __( 'Useful when your team agrees the price after the call.', 'hvacb' ) ),
			'satisfaction_enabled' => array( __( 'Ask customers for a satisfaction code at the end of a job', 'hvacb' ), __( 'The service-completed email gives the customer two codes: one for satisfied, one for not satisfied. The technician asks for a code and enters it on the booking page. A not-satisfied answer opens a service case. Staff cannot see the codes. Off by default.', 'hvacb' ) ),
			'photos_enabled'       => array( __( 'Keep before and after photos on each booking', 'hvacb' ), __( 'Your team can add private photos to a booking from the booking page. Photos are shrunk when added, kept out of public reach, and only shown to people who can see that booking. Off by default.', 'hvacb' ) ),
		);
	}

	public static function save(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), 403 );
		}
		$cur = get_option( self::OPTION, array() );
		$cur = is_array( $cur ) ? $cur : array();
		foreach ( array_keys( self::switches() ) as $k ) {
			$cur[ $k ] = empty( $_POST[ $k ] ) ? 0 : 1;
		}
		// "Customer chooses" is the one mode where the booking form must name a team member.
		$mode = AssignmentRules::normalize( isset( $_POST['assignment_mode'] ) ? sanitize_key( wp_unslash( $_POST['assignment_mode'] ) ) : '', Assignment::mode() );
		Assignment::save_mode( $mode );
		Assignment::save_keep_usual( ! empty( $_POST['keep_usual'] ) );
		$cur['require_staff'] = AssignmentRules::CUSTOMER === $mode ? 1 : 0;
		// When a job is finished: payment, parts delivery and closing the order.
		$cur = CloseoutSettings::apply( $cur, wp_unslash( $_POST ) );
		update_option( self::OPTION, WorkflowPolicies::merge_from_post( $cur, wp_unslash( $_POST ) ), false );
		QuotePolicy::save_from_post( wp_unslash( $_POST ) );
		if ( ! empty( $_POST['unit_present'] ) ) {
			\HVACB\Profiles\ProfileSettings::update( array(
				'enabled' => ! empty( $_POST['unit_profiles'] ) ? 1 : 0,
				'remind' => ! empty( $_POST['unit_remind'] ) ? 1 : 0,
				'lead_days' => max( 1, min( 90, absint( $_POST['unit_lead'] ?? 14 ) ) ),
			) );
		}
		\HVACB\Integrations\BitCRM\CRMPostSync::save_initial_stages( wp_unslash( $_POST ) );
		$crm = get_option( \HVACB\Integrations\BitCRM\BitCRMService::OPTION, array() );
		$mapping_needed = ! empty( $_POST['crm_pipeline_enabled'] ) && ( ! is_array( $crm ) || empty( $crm['crm_pipeline_enabled'] ) );
		self::save_account_owner();
		WhatsAppShare::save_from_post( wp_unslash( $_POST ) );
		$args = array( 'page' => self::PAGE, 'saved' => 1 );
		if ( $mapping_needed ) { $args['crm_mapping_needed'] = 1;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The account owner: the person accountable for customers in Bit CRM (the business owner or a manager).
	 * Stored with the other CRM settings. Only a real login can be chosen, and they are listed as an owner
	 * choice in Bit CRM (no CRM permission is granted by that).
	 */
	private static function save_account_owner(): void {
		if ( ! isset( $_POST['account_owner'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in save()
			return;
		}
		$owner = absint( wp_unslash( $_POST['account_owner'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$crm   = get_option( \HVACB\Integrations\BitCRM\BitCRMService::OPTION, array() );
		$crm   = is_array( $crm ) ? $crm : array();
		$crm['fallback_owner'] = ( $owner && get_userdata( $owner ) ) ? $owner : 0;
		update_option( \HVACB\Integrations\BitCRM\BitCRMService::OPTION, $crm, false );
		if ( $crm['fallback_owner'] ) {
			try {
				\HVACB\Integrations\BitCRM\BitCRMOwnerGateway::make_assignable( (int) $crm['fallback_owner'] );
			} catch ( \Throwable $e ) {
				error_log( '[HVACB] Could not list the account owner in Bit CRM: ' . $e->getMessage() );
			}
		}
	}

	/* ---------- small renderers ---------- */

	/** Radio group shown as selectable tiles. $opts: value => [title, help]. */
	private static function tiles( string $name, string $label, array $opts, string $current, string $default, string $class = '' ): void {
		echo '<div class="hvbr-field" data-label="' . esc_attr( $label ) . '"><div class="hvbr-field-label" id="hvbr-l-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</div>';
		echo '<div class="hvbr-tiles ' . esc_attr( $class ) . '" role="radiogroup" aria-labelledby="hvbr-l-' . esc_attr( $name ) . '" data-name="' . esc_attr( $name ) . '" data-default="' . esc_attr( $default ) . '">';
		foreach ( $opts as $value => $m ) {
			echo '<label class="hvbr-tile"><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '"' . checked( $current, (string) $value, false ) . '>'
				. '<span class="hvbr-tile-body"><span class="hvbr-tile-title">' . esc_html( $m[0] );
			if ( (string) $value === $default ) {
				echo ' <em class="hvbr-tag">' . esc_html__( 'Default', 'hvacb' ) . '</em>';
			}
			echo '</span><span class="hvbr-tile-help">' . esc_html( $m[1] ) . '</span></span></label>';
		}
		echo '</div></div>';
	}

	private static function stepper( string $name, string $label, int $value, int $min, int $max, string $unit, string $help, int $default, string $show_when = '' ): void {
		echo '<div class="hvbr-field hvbr-stepper-field" data-label="' . esc_attr( $label ) . '"' . ( $show_when ? ' data-show-when="' . esc_attr( $show_when ) . '"' : '' ) . '>';
		echo '<label class="hvbr-field-label" for="hvbr-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>';
		echo '<div class="hvbr-stepper"><button type="button" class="hvbr-step" data-dir="-1" aria-label="' . esc_attr__( 'Decrease', 'hvacb' ) . '">&minus;</button>'
			. '<input type="number" id="hvbr-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" min="' . (int) $min . '" max="' . (int) $max . '" step="1" value="' . (int) $value . '" data-default="' . (int) $default . '">'
			. '<button type="button" class="hvbr-step" data-dir="1" aria-label="' . esc_attr__( 'Increase', 'hvacb' ) . '">+</button>'
			. '<span class="hvbr-unit">' . esc_html( $unit ) . '</span></div>';
		if ( $help ) {
			echo '<p class="hvbr-help">' . esc_html( $help ) . '</p>';
		}
		echo '</div>';
	}

	private static function toggle( string $name, string $title, string $help, bool $on, int $default = 0, string $extra = '' ): void {
		echo '<label class="hvbr-switch-row"' . $extra . '><span class="hvbr-switch"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $on, true, false ) . ' data-default="' . (int) $default . '"><span class="hvbr-slider" aria-hidden="true"></span></span>'
			. '<span class="hvbr-switch-text"><span class="hvbr-switch-title">' . esc_html( $title ) . '</span>' . ( $help ? '<span class="hvbr-help">' . esc_html( $help ) . '</span>' : '' ) . '</span></label>';
	}

	/** Open a collapsible section card. */
	private static function open( string $id, string $title, string $summary, string $number ): void {
		echo '<section class="hvbr-card is-open" id="hvbr-' . esc_attr( $id ) . '" data-section="' . esc_attr( $id ) . '" data-title="' . esc_attr( $title ) . '">';
		echo '<header class="hvbr-card-head"><button type="button" class="hvbr-card-toggle" aria-expanded="true" aria-controls="hvbr-body-' . esc_attr( $id ) . '">'
			. '<span class="hvbr-num">' . esc_html( $number ) . '</span><span class="hvbr-card-titles"><span class="hvbr-card-title">' . esc_html( $title ) . '</span>'
			. '<span class="hvbr-card-summary" data-summary>' . esc_html( $summary ) . '</span></span><span class="hvbr-chev" aria-hidden="true"></span></button>'
			. '<span class="hvbr-dirty" hidden>' . esc_html__( 'Unsaved', 'hvacb' ) . '</span>'
			. '<button type="button" class="hvbr-reset" data-reset>' . esc_html__( 'Reset to defaults', 'hvacb' ) . '</button></header>';
		echo '<div class="hvbr-card-body" id="hvbr-body-' . esc_attr( $id ) . '">';
	}

	private static function close(): void {
		echo '</div></section>';
	}

	/* ---------- sections ---------- */

	private static function assignment_section( string $n ): void {
		$mode = Assignment::mode();
		$one  = strtolower( Assignment::word() );
		// The same choice applies to bookings your team enters for a customer (walk-ins). A walk-in customer is never
		// asked to pick a person; the team member entering it decides.
		$opts = array(
			AssignmentRules::AUTO     => array( __( 'Automatic', 'hvacb' ), sprintf( /* translators: %s: team word */ __( 'Each booking goes to the least busy %s who can do the service and is free. Customers are never asked.', 'hvacb' ), $one ) ),
			AssignmentRules::CUSTOMER => array( __( 'Customer chooses', 'hvacb' ), sprintf( __( 'Customers pick their %s while booking online, or take the first one free. Walk-ins entered by your team are never asked.', 'hvacb' ), $one ) ),
			AssignmentRules::OWNER    => array( __( 'I assign each booking', 'hvacb' ), sprintf( __( 'New bookings wait in a To assign list until you pick a %s. You can also leave a booking unassigned.', 'hvacb' ), $one ) ),
			AssignmentRules::SHARED   => array( __( 'Shared queue', 'hvacb' ), sprintf( __( 'Bookings are not given to anyone. Your whole team sees them in one list and takes the ones they handle. Fits shops and counters.', 'hvacb' ), $one ) ),
		);
		self::open( 'assignment', __( 'Who does the work', 'hvacb' ), '', $n );
		echo '<p class="hvbr-lead">' . esc_html( sprintf( /* translators: %s: team word */ __( 'Decide how a new booking gets its %s. This applies to online bookings and to bookings your team enters for a customer. Each person\'s phone and the services they take on are set under Team.', 'hvacb' ), $one ) ) . '</p>';
		self::tiles( 'assignment_mode', __( 'Assignment', 'hvacb' ), $opts, $mode, AssignmentRules::AUTO, 'hvbr-tiles--4' );
		// Returning customers stay with the team member who first looked after them. It only reorders who is tried
		// first, so it works with Automatic and with Customer chooses when the customer leaves the choice open.
		self::toggle(
			'keep_usual',
			sprintf( /* translators: %s: team word */ __( 'Keep returning customers with their usual %s', 'hvacb' ), $one ),
			sprintf( /* translators: %s: team word */ __( 'A returning customer (confirmed by email) goes to the %s who looked after them first, when they can do the service and are free. Otherwise the rule above applies for that visit. In Customers, that person owns the customer.', 'hvacb' ), $one ),
			Assignment::keep_usual(),
			0,
			' data-show-when="assignment_mode=auto|assignment_mode=customer"'
		);
		self::close();
	}

	private static function acceptance_section( string $n, array $p ): void {
		$labels = array(
			'automatic' => array( __( 'Automatic', 'hvacb' ), __( 'Confirm immediately.', 'hvacb' ) ),
			'one_tap'   => array( __( 'One-tap', 'hvacb' ), __( 'Owner or Manager decides from a secure email.', 'hvacb' ) ),
			'timed'     => array( __( 'Timed', 'hvacb' ), __( 'Confirm if no decision and still eligible.', 'hvacb' ) ),
			'manual'    => array( __( 'Manual', 'hvacb' ), __( 'Approve in All Bookings.', 'hvacb' ) ),
		);
		self::open( 'acceptance', __( 'Accepting new bookings', 'hvacb' ), '', $n );
		echo '<p class="hvbr-lead">' . esc_html__( 'Choose how NEW customer bookings are accepted. Existing bookings keep their current status. Bookings your authorized team creates are accepted straight away.', 'hvacb' ) . '</p>';
		self::tiles( 'booking_immediate', __( 'Immediate bookings', 'hvacb' ), $labels, (string) $p['booking_immediate'], 'automatic', 'hvbr-tiles--4' );
		self::tiles( 'booking_scheduled', __( 'Scheduled appointments', 'hvacb' ), $labels, (string) $p['booking_scheduled'], 'manual', 'hvbr-tiles--4' );
		echo '<div class="hvbr-sub" data-show-when="booking_immediate=timed|booking_scheduled=timed"><h3>' . esc_html__( 'Timed acceptance safeguards', 'hvacb' ) . '</h3><div class="hvbr-row">';
		self::stepper( 'booking_delay_hours', __( 'Accept after', 'hvacb' ), (int) $p['booking_delay_hours'], 1, 168, __( 'hours', 'hvacb' ), '', 2 );
		echo '</div><p class="hvbr-help">' . esc_html__( 'Timed actions use WordPress cron and may run late if the server has no reliable scheduled task runner. They never accept cancelled, already decided, expired or unassigned appointments, or appointments that now start sooner than the minimum notice set under Team, Booking timing. The timed policy does not record money or service completion.', 'hvacb' ) . '</p></div>';
		echo '<p class="hvbr-help" data-show-when="booking_immediate=one_tap|booking_scheduled=one_tap">' . esc_html__( 'One-tap emails go to authorized Owner/Manager accounts. Links expire after 48 hours and require a second tap on the confirmation page; if mail fails, the backend actions still work.', 'hvacb' ) . '</p>';
		self::close();
	}

	private static function service_section( string $n, array $p ): void {
		$labels = array(
			'automatic' => array( __( 'Automatic', 'hvacb' ), __( 'Expected progress is recorded at the scheduled time.', 'hvacb' ) ),
			'one_tap'   => array( __( 'One-tap', 'hvacb' ), __( 'Team member or manager confirms the actual work.', 'hvacb' ) ),
			'timed'     => array( __( 'Time-based', 'hvacb' ), __( 'Presumed progress is recorded after a delay.', 'hvacb' ) ),
			'manual'    => array( __( 'Manual', 'hvacb' ), __( 'Confirm from the booking page.', 'hvacb' ) ),
		);
		self::open( 'service', __( 'Starting and finishing the job', 'hvacb' ), '', $n );
		echo '<p class="hvbr-lead">' . esc_html__( 'No service is treated as actually started or completed merely because its scheduled time passes. Automatic and timed modes record expected or presumed progress for review; one-tap and manual confirmation record the real action.', 'hvacb' ) . '</p>';
		self::tiles( 'service_start', __( 'Service start', 'hvacb' ), $labels, (string) $p['service_start'], 'manual', 'hvbr-tiles--4' );
		self::stepper( 'service_start_delay_minutes', __( 'Time-based start delay', 'hvacb' ), (int) $p['service_start_delay_minutes'], 0, 1440, __( 'minutes', 'hvacb' ), '', 15, 'service_start=timed' );
		self::tiles( 'service_complete', __( 'Service completion', 'hvacb' ), $labels, (string) $p['service_complete'], 'manual', 'hvbr-tiles--4' );
		self::stepper( 'service_complete_delay_minutes', __( 'Time-based completion delay', 'hvacb' ), (int) $p['service_complete_delay_minutes'], 0, 1440, __( 'minutes', 'hvacb' ), '', 60, 'service_complete=timed' );
		echo '<p class="hvbr-help">' . esc_html__( 'For unscheduled immediate jobs there is no clock-based evidence, so the team uses manual or one-tap confirmation. Confirmed completion may trigger customer email or rewards; presumed completion does not.', 'hvacb' ) . '</p>';
		self::close();
	}

	private static function closeout_section( string $n ): void {
		self::open( 'closeout', __( 'When a job is finished', 'hvacb' ), '', $n );
		CloseoutSettings::render();
		self::close();
	}

	private static function quotation_section( string $n ): void {
		$q = QuotePolicy::settings();
		self::open( 'quotations', __( 'Quotations', 'hvacb' ), '', $n );
		echo '<p class="hvbr-lead">' . esc_html__( 'Your team can prepare booking-specific quotes without editing catalogue prices. By default a manager or owner reviews and sends every quotation. Optional staff autonomy applies only to their assigned booking, within these price limits.', 'hvacb' ) . '</p>';
		self::toggle( 'quote_staff_can_send', __( 'Allow assigned staff to send straightforward quotations directly', 'hvacb' ), __( 'Staff may send only when the service list and quantities are unchanged, no custom labour or parts are added, and all line prices stay within the limits below. Other quotations need a manager or owner.', 'hvacb' ), ! empty( $q['staff_can_send'] ), 0 );
		echo '<div class="hvbr-row" data-show-when="quote_staff_can_send=1">';
		self::stepper( 'quote_staff_max_discount_pct', __( 'Maximum staff discount on a catalogue item', 'hvacb' ), (int) $q['staff_max_discount_pct'], 0, 100, '%', '', 10 );
		self::stepper( 'quote_staff_max_markup_pct', __( 'Maximum staff price increase on a catalogue item', 'hvacb' ), (int) $q['staff_max_markup_pct'], 0, 100, '%', '', 25 );
		echo '</div>';
		echo '<div class="hvbr-band" data-show-when="quote_staff_can_send=1" aria-hidden="true"><span class="hvbr-band-lo" data-band-lo></span><span class="hvbr-band-ok" data-band-ok></span><span class="hvbr-band-hi" data-band-hi></span></div>';
		echo '<p class="hvbr-help" data-show-when="quote_staff_can_send=1" data-band-text></p>';
		echo '<p class="hvbr-help">' . esc_html__( 'A manager or owner can review and send any validated quote. Every sent revision and customer approval is recorded. These limits never bypass payment, tax, customer authorization or security checks.', 'hvacb' ) . '</p>';
		self::close();
	}

	private static function crm_section( string $n ): void {
		$stages = \HVACB\Integrations\BitCRM\CRMPostSync::stage_options();
		$s      = get_option( \HVACB\Integrations\BitCRM\BitCRMService::OPTION, array() );
		$s      = is_array( $s ) ? $s : array();
		self::open( 'crm', __( 'CRM', 'hvacb' ), '', $n );
		echo '<p class="hvbr-lead">' . esc_html__( 'Your customer pipeline shows each customer and each booking as a deal. By default, its first stage is set on creation and manual pipeline moves are preserved. Optionally map verified booking and collection milestones to existing native pipeline stages. The deal\'s owner follows the team member assigned to the booking.', 'hvacb' ) . '</p>';

		// Account owner: the person accountable for customers. Owns every customer in Bit CRM, and any booking with no team member.
		$owner = (int) \HVACB\Integrations\BitCRM\BitCRMService::settings()['fallback_owner'];
		$roles = array_values( array_unique( array_merge( array( 'administrator' ), array_keys( AccessControl::assignable_roles() ) ) ) );
		$users = get_users( array( 'role__in' => $roles, 'orderby' => 'display_name', 'number' => 200 ) );
		echo '<div class="hvbr-field" data-label="' . esc_attr__( 'Account owner', 'hvacb' ) . '"><label class="hvbr-field-label" for="hvbr-account-owner">' . esc_html__( 'Account owner', 'hvacb' ) . '</label>';
		echo '<select id="hvbr-account-owner" class="hvbr-input" name="account_owner" data-default="0"><option value="0">' . esc_html__( 'No account owner', 'hvacb' ) . '</option>';
		foreach ( $users as $u ) {
			echo '<option value="' . (int) $u->ID . '"' . selected( $owner, (int) $u->ID, false ) . '>' . esc_html( $u->display_name . ' (' . $u->user_email . ')' ) . '</option>';
		}
		echo '</select><p class="hvbr-help">' . esc_html__( 'The person accountable for your customers, such as the business owner or a manager. They own every customer record, and any booking with no team member assigned. If you keep returning customers with their usual team member (under Who does the work), customers are owned by that team member instead.', 'hvacb' ) . '</p></div>';

		foreach ( array( 'stage_immediate' => __( 'Immediate booking deals', 'hvacb' ), 'stage_scheduled' => __( 'Scheduled appointment deals', 'hvacb' ) ) as $key => $label ) {
			$value = sanitize_key( (string) ( $s[ $key ] ?? 'initial_contact' ) );
			echo '<div class="hvbr-field" data-label="' . esc_attr( $label ) . '"><div class="hvbr-field-label" id="hvbr-l-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</div>';
			echo '<div class="hvbr-pills" role="radiogroup" aria-labelledby="hvbr-l-' . esc_attr( $key ) . '" data-name="' . esc_attr( $key ) . '" data-default="initial_contact">';
			foreach ( $stages as $code => $text ) {
				echo '<label class="hvbr-pill"><input type="radio" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $code ) . '"' . checked( $value, (string) $code, false ) . '><span>' . esc_html( (string) $text ) . '</span></label>';
			}
			echo '</div></div>';
		}
		echo '<div class="hvbr-sub"><h3>' . esc_html__( 'Keep your customer pipeline in sync with the actual job', 'hvacb' ) . '</h3>';
		echo '<p class="hvbr-help">' . esc_html__( 'Optional: connect milestones to stages from your existing customer pipeline. Unmapped events do nothing. A deal manually moved to an unrelated stage remains untouched. Payment is always read from the store, never inferred from a pipeline stage.', 'hvacb' ) . '</p>';
		self::toggle( 'crm_pipeline_enabled', __( 'Update deal stages when job or payment status changes', 'hvacb' ), __( 'Only stages selected below are automated. No new pipeline is created. At least one valid stage mapping is required before this switch can stay enabled.', 'hvacb' ), ! empty( $s['crm_pipeline_enabled'] ), 0 );
		echo '<div data-show-when="crm_pipeline_enabled=1" class="hvbr-stage-grid">';
		$mapping = array(
			'stage_confirmed' => __( 'Booking accepted', 'hvacb' ),
			'stage_started' => __( 'Service started', 'hvacb' ),
			'stage_payment_due' => __( 'Service completed · balance remaining', 'hvacb' ),
			'stage_closed' => __( 'Service completed · fully paid', 'hvacb' ),
			'stage_cancelled' => __( 'Booking cancelled', 'hvacb' ),
		);
		foreach ( $mapping as $key => $label ) {
			$chosen = sanitize_key( (string) ( $s[ $key ] ?? '' ) );
			echo '<div class="hvbr-field"><label class="hvbr-field-label" for="hvbr-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>';
			echo '<select class="hvbr-input" id="hvbr-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" data-default=""><option value="">' . esc_html__( 'Do not change the stage', 'hvacb' ) . '</option>';
			foreach ( $stages as $code => $name ) { echo '<option value="' . esc_attr( $code ) . '"' . selected( $chosen, $code, false ) . '>' . esc_html( $name ) . '</option>';
			}
			echo '</select></div>';
		}
		echo '</div></div>';
		self::close();
	}

	private static function whatsapp_section( string $n ): void {
		$s     = WhatsAppShare::settings();
		$front = WhatsAppShare::storefront_number();
		$tpl   = '' !== trim( (string) $s['template'] ) ? (string) $s['template'] : WhatsAppShare::default_template();
		$ok    = WhatsAppShare::enabled();
		self::open( 'whatsapp', __( 'Booking details on WhatsApp', 'hvacb' ), '', $n );
		echo '<p class="hvbr-lead">' . esc_html__( 'After a booking is made, the customer is asked to send the full booking details to your WhatsApp number. The message is filled in for them; they only press Send. The site cannot see whether they pressed Send, so keep the booking email and the dashboard as your record.', 'hvacb' ) . '</p>';
		self::toggle( 'whatsapp_on', __( 'Ask customers to send their booking on WhatsApp', 'hvacb' ), '', ! empty( $s['enabled'] ), 0 );
		echo '<div class="hvbr-wa" data-show-when="whatsapp_on=1"><div class="hvbr-wa-form">';
		// One WhatsApp number for the whole business: it is kept in the Business profile, not here. The hidden field keeps the old
		// separate number cleared on save and lets the page script know a number exists.
		echo '<div class="hvbr-field" data-label="' . esc_attr__( 'WhatsApp number', 'hvacb' ) . '"><div class="hvbr-field-label">' . esc_html__( 'WhatsApp number', 'hvacb' ) . '</div>'
			. '<input type="hidden" name="whatsapp_number" value="" data-default="" data-front="' . esc_attr( $front ) . '">'
			. '<p class="hvbr-help">' . ( '' !== (string) $front
				? esc_html( sprintf( /* translators: %s: number */ __( 'Customers are asked to message +%s, the WhatsApp number in your Business profile.', 'hvacb' ), $front ) )
				: esc_html__( 'No WhatsApp number is set yet.', 'hvacb' ) )
				. ' <a href="' . esc_url( admin_url( 'admin.php?page=' . BusinessProfilePage::PAGE ) ) . '">' . esc_html__( 'Change it in Business profile', 'hvacb' ) . '</a></p></div>';
		echo '<div class="hvbr-field" data-label="' . esc_attr__( 'Message', 'hvacb' ) . '"><label class="hvbr-field-label" for="hvbr-wa-tpl">' . esc_html__( 'Message', 'hvacb' ) . '</label>'
			. '<textarea id="hvbr-wa-tpl" name="whatsapp_template" rows="9" maxlength="1500" class="hvbr-input hvbr-mono" data-default="' . esc_attr( WhatsAppShare::default_template() ) . '">' . esc_textarea( $tpl ) . '</textarea>';
		echo '<div class="hvbr-chips" aria-label="' . esc_attr__( 'Insert a field', 'hvacb' ) . '">';
		foreach ( WhatsAppShare::TOKENS as $t ) {
			echo '<button type="button" class="hvbr-chip" data-token="{' . esc_attr( $t ) . '}">{' . esc_html( $t ) . '}</button>';
		}
		echo '</div><p class="hvbr-help">' . esc_html__( 'A line with nothing to fill in is left out automatically.', 'hvacb' ) . '</p></div>';
		echo '</div><div class="hvbr-wa-preview"><div class="hvbr-wa-title">' . esc_html__( 'What the customer sees', 'hvacb' ) . '</div><div class="hvbr-bubble" data-wa-preview></div></div></div>';
		if ( ! empty( $s['enabled'] ) && ! $ok ) {
			echo '<div class="hvbr-warn">' . esc_html__( 'This is switched on but no valid WhatsApp number is set, so customers will not see the step. Add a WhatsApp number in your Business profile.', 'hvacb' ) . '</div>';
		} elseif ( $ok ) {
			echo '<p class="hvbr-help">' . esc_html( sprintf( /* translators: %s: number */ __( 'Messages will go to +%s.', 'hvacb' ), WhatsAppShare::number() ) ) . '</p>';
		}
		self::close();
	}

	private static function other_section( string $n, array $on ): void {
		self::open( 'other', __( 'Other booking rules', 'hvacb' ), '', $n );
		$on['satisfaction_enabled'] = \HVACB\Reputation\Satisfaction::enabled();
		$on['photos_enabled']       = \HVACB\Admin\Bookings\BookingPhotos::enabled();
		$defaults = array( 'appointments_enabled' => 1, 'require_postcode' => 0, 'enquiry_estimates' => 0, 'enquiry_team' => 0 );
		$defaults['show_duration'] = (int) \HVACB\Booking\ServiceTime::default_for( \HVACB\Core\BusinessContext::type() );
		foreach ( self::switches() as $k => $m ) {
			self::toggle( $k, $m[0], $m[1], ! empty( $on[ $k ] ), $defaults[ $k ] ?? 0 );
		}
		$unit = \HVACB\Profiles\ProfileTypes::for_industry( \HVACB\Core\BusinessContext::type() );
		if ( $unit ) {
			$ps = \HVACB\Profiles\ProfileSettings::get();
			echo '<input type="hidden" name="unit_present" value="1">';
			/* translators: %s: AC, vehicle or pet */
			self::toggle( 'unit_profiles', sprintf( __( 'Remember each customer\'s %s', 'hvacb' ), $unit['noun'] ), sprintf( __( 'Customers choose one of their saved %1$s when they book and see them under My account. Which services ask for one is set in the Booking catalogue; how a plan uses them is set on each plan.', 'hvacb' ), $unit['plural'] ), (bool) $ps['enabled'], 1 );
			self::toggle( 'unit_remind', __( 'Email customers before a date on their record', 'hvacb' ), __( 'For example, when a maker\'s warranty ends.', 'hvacb' ), (bool) $ps['remind'], 0 );
			self::stepper( 'unit_lead', __( 'Send it', 'hvacb' ), (int) $ps['lead_days'], 1, 90, __( 'days before', 'hvacb' ), '', 14 );
		}
		self::close();
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s   = BookingService::settings();
		$raw = get_option( self::OPTION, array() );
		$on  = array( 'appointments_enabled' => ! is_array( $raw ) || ! isset( $raw['appointments_enabled'] ) || ! empty( $raw['appointments_enabled'] ) ) + $s;
		$p   = WorkflowPolicies::get();
		$one = strtolower( Assignment::word() );
		$team = count( Assignment::active_ids() );
		$notifications_url = add_query_arg( 'page', NotificationsPage::PAGE, admin_url( 'admin.php' ) );

		$presets = array(
			array( 'id' => 'hands', 'name' => __( 'Hands-off', 'hvacb' ), 'desc' => __( 'Everything confirms itself. Best when you trust your team and want zero admin.', 'hvacb' ),
				'v' => array( 'assignment_mode' => 'auto', 'booking_immediate' => 'automatic', 'booking_scheduled' => 'automatic', 'service_start' => 'automatic', 'service_complete' => 'automatic', 'quote_staff_can_send' => 1 ) ),
			array( 'id' => 'balanced', 'name' => __( 'Balanced', 'hvacb' ), 'desc' => __( 'Instant for walk-in jobs, one tap for appointments and for confirming the work.', 'hvacb' ),
				'v' => array( 'assignment_mode' => 'auto', 'booking_immediate' => 'automatic', 'booking_scheduled' => 'one_tap', 'service_start' => 'one_tap', 'service_complete' => 'one_tap', 'quote_staff_can_send' => 0 ) ),
			array( 'id' => 'owner', 'name' => __( 'Owner-controlled', 'hvacb' ), 'desc' => __( 'You assign and approve everything yourself.', 'hvacb' ),
				'v' => array( 'assignment_mode' => 'owner', 'booking_immediate' => 'manual', 'booking_scheduled' => 'manual', 'service_start' => 'manual', 'service_complete' => 'manual', 'quote_staff_can_send' => 0 ) ),
		);
		$cfg = array(
			'teamWord' => $one,
			'presets'  => $presets,
			'business' => WhatsAppShare::business_name(),
			'sample'   => array(
				'business' => WhatsAppShare::business_name(), 'name' => 'Priya Sharma', 'reference' => 'BK-1042', 'services' => 'AC service',
				'when' => __( 'Sat 14 Jun, 10:00', 'hvacb' ), 'staff' => ucfirst( $one ) . ' A', 'where' => __( 'Customer\'s address', 'hvacb' ), 'total' => '₹1,500', 'payment' => __( 'Pay on the day', 'hvacb' ),
			),
			'i18n'     => array(
				'unsaved1' => __( '1 unsaved change', 'hvacb' ), 'unsavedN' => __( '%d unsaved changes', 'hvacb' ),
				'noMatch' => __( 'No setting matches your search.', 'hvacb' ), 'validNum' => __( 'Looks valid.', 'hvacb' ),
				'badNum' => __( 'A number needs 8 to 15 digits including the country code.', 'hvacb' ), 'useFront' => __( 'Leave empty to use the WhatsApp number from your storefront contact details.', 'hvacb' ),
				'changesNothing' => __( 'Already matches your current settings.', 'hvacb' ), 'bandText' => __( 'Staff can send quotes priced from %1$d%% below to %2$d%% above the catalogue price. Anything outside needs a manager.', 'hvacb' ),
				'on' => __( 'On', 'hvacb' ), 'off' => __( 'Off', 'hvacb' ), 'custom' => __( 'Custom', 'hvacb' ),
			),
		);

		echo '<div class="wrap hvacb-admin hvbr" data-hvbr=\'' . esc_attr( wp_json_encode( $cfg ) ) . '\'>';
		echo '<div class="hvacb-page-head hvbr-head"><div><h1>' . esc_html__( 'Booking rules', 'hvacb' ) . '</h1>'
			. '<p class="hvbr-sub-line">' . esc_html__( 'Design the booking journey, job handoff, collection rules and CRM pipeline. Changes apply to future actions.', 'hvacb' ) . '</p></div>'
			. '<div class="hvbr-facts"><span class="hvbr-fact">' . esc_html( sprintf( /* translators: 1: count, 2: team word */ _n( '%1$d active %2$s', '%1$d active %2$ss', $team, 'hvacb' ), $team, $one ) ) . '</span></div></div>';
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( isset( $_GET['crm_mapping_needed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-warning is-dismissible"><p>' .
				esc_html__( 'CRM stage automation was kept off because no valid pipeline stages were selected. Choose at least one milestone stage, then enable the switch.', 'hvacb' ) .
				'</p></div>';
		}

		// Preset strip.
		echo '<div class="hvbr-presets" role="group" aria-label="' . esc_attr__( 'Quick start', 'hvacb' ) . '"><div class="hvbr-presets-title">' . esc_html__( 'Quick start', 'hvacb' ) . '<span>' . esc_html__( 'Pick a starting point, review what changes, then fine-tune below.', 'hvacb' ) . '</span></div><div class="hvbr-preset-list">';
		foreach ( $presets as $i => $pr ) {
			echo '<button type="button" class="hvbr-preset" data-preset="' . (int) $i . '"><strong>' . esc_html( $pr['name'] ) . '</strong><span>' . esc_html( $pr['desc'] ) . '</span></button>';
		}
		echo '</div><div class="hvbr-preview" data-preview hidden><div class="hvbr-preview-title" data-preview-title></div><ul data-preview-rows></ul>'
			. '<div class="hvbr-preview-actions"><button type="button" class="button button-primary" data-preview-apply>' . esc_html__( 'Apply to the form', 'hvacb' ) . '</button> <button type="button" class="button" data-preview-cancel>' . esc_html__( 'Cancel', 'hvacb' ) . '</button><span class="hvbr-help">' . esc_html__( 'Nothing is saved until you press Save.', 'hvacb' ) . '</span></div></div></div>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hvbr-form" novalidate><input type="hidden" name="action" value="hvacb_booking_rules">';
		wp_nonce_field( self::NONCE );

		// Section tab bar + search.
		$tabs = array(
			'assignment' => __( 'Who does the work', 'hvacb' ), 'acceptance' => __( 'Accepting', 'hvacb' ), 'service' => __( 'Job progress', 'hvacb' ), 'closeout' => __( 'Finish & collect', 'hvacb' ),
			'quotations' => __( 'Quotations', 'hvacb' ), 'crm' => __( 'CRM', 'hvacb' ), 'whatsapp' => __( 'WhatsApp', 'hvacb' ), 'other' => __( 'Other rules', 'hvacb' ),
		);
		echo '<nav class="hvbr-tabs" aria-label="' . esc_attr__( 'Sections', 'hvacb' ) . '"><div class="hvbr-tablist">';
		foreach ( $tabs as $id => $label ) {
			echo '<a class="hvbr-tab" href="#hvbr-' . esc_attr( $id ) . '" data-tab="' . esc_attr( $id ) . '">' . esc_html( $label ) . '<i class="hvbr-tab-dot" hidden></i></a>';
		}
		echo '</div><div class="hvbr-tools"><input type="search" class="hvbr-search" placeholder="' . esc_attr__( 'Search settings', 'hvacb' ) . '" aria-label="' . esc_attr__( 'Search settings', 'hvacb' ) . '">'
			. '<button type="button" class="button" data-expand="1">' . esc_html__( 'Expand all', 'hvacb' ) . '</button> <button type="button" class="button" data-expand="0">' . esc_html__( 'Collapse all', 'hvacb' ) . '</button></div></nav>';

		echo '<div class="hvbr-layout"><div class="hvbr-main">';
		self::assignment_section( '1' );
		self::acceptance_section( '2', $p );
		self::service_section( '3', $p );
		self::closeout_section( '4' );
		self::quotation_section( '5' );
		self::crm_section( '6' );
		self::whatsapp_section( '7' );
		self::other_section( '8', $on );
		echo '<p class="hvbr-empty" hidden></p>';

		echo '<div class="hvbr-links">' . ( current_user_can( \HVACB\Admin\PaymentsPage::CAP ) ? '<a class="hvbr-link" href="' . esc_url( admin_url( 'admin.php?page=hvacb-payments' ) ) . '"><strong>' . esc_html__( 'Payment settings', 'hvacb' ) . '</strong><span>' . esc_html__( 'Payment methods and unpaid reservation expiry. Payment receipt is recorded on orders.', 'hvacb' ) . '</span></a>' : '' )
			. '<a class="hvbr-link" href="' . esc_url( admin_url( 'admin.php?page=hvacb' ) ) . '"><strong>' . esc_html__( 'All bookings', 'hvacb' ) . '</strong><span>' . esc_html__( 'Service start and completion actions are on each booking.', 'hvacb' ) . '</span></a>'
			. '<a class="hvbr-link" href="' . esc_url( $notifications_url ) . '"><strong>' . esc_html__( 'Customer and team notifications', 'hvacb' ) . '</strong><span>' . esc_html__( 'Booking, payment, account, subscription and service-plan messages. Booking rules control operational behaviour only.', 'hvacb' ) . '</span></a></div>';
		echo '</div>';

		// Aside: what happens to a booking.
		echo '<aside class="hvbr-aside"><div class="hvbr-panel"><h2>' . esc_html__( 'What happens to a booking', 'hvacb' ) . '</h2><div class="hvbr-seg" role="tablist">'
			. '<button type="button" class="is-on" data-scn="immediate">' . esc_html__( 'Immediate', 'hvacb' ) . '</button><button type="button" data-scn="scheduled">' . esc_html__( 'Appointment', 'hvacb' ) . '</button><button type="button" data-scn="team">' . esc_html__( 'Team-entered', 'hvacb' ) . '</button></div>'
			. '<ol class="hvbr-flow" data-flow></ol></div>';
		echo '<div class="hvbr-panel"><h2>' . esc_html__( 'Checks', 'hvacb' ) . '</h2><ul class="hvbr-checks" data-checks></ul></div></aside></div>';

		// Sticky save bar.
		echo '<div class="hvbr-savebar" data-savebar><span class="hvbr-savebar-text" data-savebar-text>' . esc_html__( 'All changes saved', 'hvacb' ) . '</span>'
			. '<button type="button" class="button" data-discard disabled>' . esc_html__( 'Discard', 'hvacb' ) . '</button> '
			. '<button type="submit" class="button button-primary" data-save>' . esc_html__( 'Save booking rules', 'hvacb' ) . '</button></div>';
		echo '</form></div>';
	}
}
