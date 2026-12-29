<?php
namespace HVACB\Admin;

use HVACB\Core\BusinessConfiguration;
use HVACB\Integrations\BitCRM\BitCRMGateway;
use HVACB\Marketing\MarketingSync;
use HVACB\Notifications\AccountEmail;
use HVACB\Notifications\AccountMail;
use HVACB\Notifications\BookingEmail;
use HVACB\Notifications\BookingMail;
use HVACB\Notifications\EmailCatalogueEditor;
use HVACB\Notifications\EmailStatusRules;
use HVACB\Notifications\MessagesRules;
use HVACB\Notifications\NotificationSettings;
use HVACB\Notifications\PushConfiguration;
use HVACB\Notifications\PushCrypto;
use HVACB\Notifications\TeamAlerts;
use HVACB\Plans\PlanEmail;
use HVACB\Plans\PlanGrants;
use HVACB\Plans\PlanMail;
use HVACB\Plans\PlanService;
use HVACB\Support\LastSent;

defined( 'ABSPATH' ) || exit;

/**
 * HVACB > Messages & alerts. One place to see whether customer emails are going
 * out, to choose which ones are on and how they read, and to set quiet hours and
 * channels. Replaces the old Notifications and Email status screens.
 */
final class NotificationsPage {
	const PAGE  = 'hvacb-notifications';
	const CAP   = 'hvacb_manage_settings';
	const NONCE = 'hvacb_notifications_save';
	const TEST  = 'hvacb_email_test';

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 24 );
		add_action( 'admin_init', array( __CLASS__, 'legacy_redirect' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_hvacb_notifications_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_' . self::TEST, array( __CLASS__, 'send_test' ) );
	}

	public static function menu(): void {
		add_submenu_page( Menu::SLUG, __( 'Messages & alerts', 'hvacb' ), __( 'Messages & alerts', 'hvacb' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/** The old Email status address now lives on the Overview tab. */
	public static function legacy_redirect(): void {
		// Existing URLs for the former email template catalogue and settings remain useful.
		if ( isset( $_GET['page'], $_GET['tab'] )
			&& self::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) )
			&& in_array( sanitize_key( wp_unslash( $_GET['tab'] ) ), array( 'studio', 'customer' ), true )
			&& ( current_user_can( self::CAP ) || current_user_can( MarketingPage::CAP ) ) ) {
			$view = isset( $_GET['email_view'] ) ? sanitize_key( wp_unslash( $_GET['email_view'] ) ) : '';
			$args = array( 'page' => MarketingPage::PAGE, 'tab' => 'transactional' );
			if ( in_array( $view, array( 'enabled', 'off', 'all' ), true ) ) { $args['email_view'] = $view;
			}
			if ( 'customer' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) { $args['panel'] = 'settings';
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	public static function assets(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['page'] ) || self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		$file = HVACB_PATH . 'assets/css/messages.css';
		wp_enqueue_style( 'hvacb-messages', \HVACB\Support\Assets::url( 'assets/css/messages.css' ), array( 'hvacb-admin' ), file_exists( $file ) ? (string) filemtime( $file ) : HVACB_VERSION );
	}

	private static function url( string $tab, array $extra = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $extra ), admin_url( 'admin.php' ) );
	}

	/* ---------------------------------------------------------------- saving */

	public static function save(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		$posted  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every key is validated by the settings classes.
		$section = MessagesRules::tab( isset( $posted['section'] ) ? sanitize_key( (string) $posted['section'] ) : '' );

		if ( MessagesRules::TAB_OVERVIEW !== $section ) {
			NotificationSettings::save( MessagesRules::merge( NotificationSettings::get(), $posted, $section ) );
		}
		if ( MessagesRules::TAB_CUSTOMER === $section ) {
			// The existing native senders keep their own option names and wording.
			BookingMail::save_settings( $posted );
			BookingMail::save_texts( $posted );
			AccountMail::save( $posted );
			if ( PlanService::enabled() ) {
				PlanMail::save_settings( $posted );
				PlanMail::save_texts( $posted );
			}
		}
		if ( MessagesRules::TAB_CUSTOMER === $section ) {
			wp_safe_redirect( add_query_arg( array( 'page' => MarketingPage::PAGE, 'tab' => 'transactional', 'panel' => 'settings', 'saved' => 1 ), admin_url( 'admin.php' ) ) . '#transactional-settings' );
			exit;
		}
		wp_safe_redirect( self::url( $section, array( 'saved' => 1 ) ) );
		exit;
	}

	/** A test email to the person pressing the button, never to a customer. */
	public static function send_test(): void {
		if ( ! current_user_can( self::CAP ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::TEST ) ) {
			wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', array( 'response' => 403 ) );
		}
		$to = wp_get_current_user()->user_email;
		$ok = is_email( $to ) && wp_mail( $to, __( 'Test email from your booking system', 'hvacb' ), '<p>' . esc_html__( 'If you can read this, your website can send email.', 'hvacb' ) . '</p>', array( 'Content-Type: text/html; charset=UTF-8' ) );
		wp_safe_redirect( add_query_arg( array( 'page' => MarketingPage::PAGE, 'tab' => 'transactional', 'panel' => 'health', 'test' => $ok ? 'ok' : 'fail' ), admin_url( 'admin.php' ) ) . '#email-delivery-status' );
		exit;
	}

	/* ------------------------------------------------------------------ data */

	private static function facts(): array {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS );
		$row   = $wpdb->get_row( $wpdb->prepare(
			'SELECT COUNT(DISTINCT customer_email) AS c, COUNT(DISTINCT CASE WHEN email_verified = 1 THEN customer_email END) AS v, COUNT(DISTINCT CASE WHEN marketing_opt_in = 1 THEN customer_email END) AS o FROM ' . $wpdb->prefix . "hvacb_bookings WHERE is_test = 0 AND status = 'success' AND customer_email <> '' AND customer_email NOT LIKE %s AND created_at >= %s",
			'%@' . \HVACB\Booking\BookingRules::SENTINEL_DOMAIN, $since
		), ARRAY_A ) ?: array();
		return array(
			'mailerpress_on' => BusinessConfiguration::enabled( 'mailerpress' ), 'mailerpress_present' => class_exists( '\MailerPress\Services\ContactUpsertService' ),
			'crm_present' => BitCRMGateway::available(), 'sweep_scheduled' => (bool) wp_next_scheduled( BookingMail::SWEEP ),
			'plans_on' => PlanService::enabled(), 'plans_scheduled' => (bool) wp_next_scheduled( PlanGrants::DAILY ),
			'marketing_scheduled' => (bool) wp_next_scheduled( MarketingSync::DAILY ), 'marketing_error' => (string) get_option( MarketingSync::ERROR, '' ),
			'customers' => (int) ( $row['c'] ?? 0 ), 'verified' => (int) ( $row['v'] ?? 0 ), 'opted_in' => (int) ( $row['o'] ?? 0 ),
		);
	}

	/**
	 * Every customer email in one list: its group, field names, whether it is on
	 * and when it last went out. The Overview and the Customer messages tab both
	 * read this, so they can never disagree.
	 *
	 * @return array<string,array{title:string,hint:string,rows:array[]}>
	 */
	private static function catalogue(): array {
		$last   = LastSent::all();
		$groups = array();

		$booking_labels = array(
			'enquiry_received' => __( 'Enquiry received', 'hvacb' ), 'request_received' => __( 'Booking request received', 'hvacb' ), 'confirmed' => __( 'Booking confirmed', 'hvacb' ),
			'declined' => __( 'Request declined', 'hvacb' ), 'rescheduled' => __( 'Appointment moved', 'hvacb' ), 'cancelled' => __( 'Booking cancelled', 'hvacb' ),
			'reminder_24h' => __( 'Reminder, the day before', 'hvacb' ), 'reminder_same_day' => __( 'Reminder, the same day', 'hvacb' ), 'completed' => __( 'Thank you after the visit', 'hvacb' ),
			'points_earned' => __( 'Loyalty points earned', 'hvacb' ), 'no_show' => __( 'Missed appointment (off by default)', 'hvacb' ), 'invoice' => __( 'Invoice', 'hvacb' ),
			'payment_received' => __( 'Payment received', 'hvacb' ), 'payment_due' => __( 'Payment due', 'hvacb' ), 'payment_failed' => __( 'Payment failed', 'hvacb' ), 'refunded' => __( 'Refund issued', 'hvacb' ),
		);
		$on   = BookingMail::settings();
		$text = BookingMail::texts();
		$rows = array();
		foreach ( BookingEmail::KINDS as $kind ) {
			$rows[] = array( 'label' => $booking_labels[ $kind ] ?? ucwords( str_replace( '_', ' ', $kind ) ), 'on' => ! empty( $on[ $kind ] ), 'ts' => (int) ( $last[ 'booking:' . $kind ] ?? 0 ),
				'field' => $kind, 'text_field' => 'text_' . $kind, 'text' => (string) ( $text[ $kind ] ?? '' ) );
		}
		$groups['booking'] = array( 'title' => __( 'Bookings and payments', 'hvacb' ), 'hint' => __( 'Placeholders: {name} {reference} {when} {service} {business}', 'hvacb' ), 'rows' => $rows );

		$acct_on   = AccountMail::settings();
		$acct_text = AccountMail::texts();
		$acct_lab  = array( 'welcome' => __( 'Welcome and account bonus', 'hvacb' ), 'profile_bonus' => __( 'Profile completion bonus', 'hvacb' ) );
		$rows      = array();
		foreach ( AccountEmail::KINDS as $kind ) {
			$rows[] = array( 'label' => $acct_lab[ $kind ] ?? ucwords( str_replace( '_', ' ', $kind ) ), 'on' => ! empty( $acct_on[ $kind ] ), 'ts' => (int) ( $last[ 'account:' . $kind ] ?? 0 ),
				'field' => 'acct_' . $kind, 'text_field' => 'text_acct_' . $kind, 'text' => (string) ( $acct_text[ $kind ] ?? '' ) );
		}
		$groups['account'] = array( 'title' => __( 'Loyalty account', 'hvacb' ), 'hint' => __( 'Placeholders: {name} {points_text} {balance_text} {business}. Sent only after a real points movement.', 'hvacb' ), 'rows' => $rows );

		if ( PlanService::enabled() ) {
			$plan_lab = array(
				'activated' => __( 'Plan activated', 'hvacb' ), 'used' => __( 'Plan unit used', 'hvacb' ), 'expiring' => __( 'Plan ends soon', 'hvacb' ), 'expired' => __( 'Plan ended', 'hvacb' ),
				'visit_due' => __( 'Scheduled visit due', 'hvacb' ), 'visit_overdue' => __( 'Scheduled visit overdue', 'hvacb' ), 'visit_offer' => __( 'Appointment suggestions', 'hvacb' ),
			);
			$plan_on   = PlanMail::settings();
			$plan_text = PlanMail::texts();
			$rows      = array();
			foreach ( $plan_lab as $kind => $label ) {
				$rows[] = array( 'label' => $label, 'on' => ! empty( $plan_on[ 'email_' . $kind ] ), 'ts' => (int) ( $last[ 'plan:' . $kind ] ?? 0 ),
					'field' => 'email_' . $kind, 'text_field' => 'text_' . $kind, 'text' => (string) ( $plan_text[ $kind ] ?? '' ) );
			}
			$groups['plans'] = array( 'title' => \HVACB\Core\TerminologyRegistry::plural( 'plan' ), 'hint' => __( 'Placeholders: {name} {plan} {left} {ends} {granted} {booking} {business}', 'hvacb' ), 'rows' => $rows );
		}
		return $groups;
	}

	/** Flat list for the Overview: the catalogue plus the always-on and renewal emails. */
	private static function overview_rows( array $groups ): array {
		$last = LastSent::all();
		$all  = array();
		foreach ( $groups as $group ) {
			foreach ( $group['rows'] as $row ) {
				$all[] = array( 'label' => $row['label'], 'group' => $group['title'], 'on' => $row['on'], 'ts' => $row['ts'] );
			}
		}
		$renewal = ! empty( NotificationSettings::get()['subscription_renewal_email'] );
		$all[]   = array( 'label' => __( 'Confirm your email', 'hvacb' ), 'group' => __( 'Account security', 'hvacb' ), 'on' => true, 'ts' => (int) ( $last['identity:confirm'] ?? 0 ) );
		$all[]   = array( 'label' => __( 'Renewal coming up', 'hvacb' ), 'group' => __( 'Subscriptions', 'hvacb' ), 'on' => $renewal, 'ts' => (int) ( $last['subscription:renewal_upcoming'] ?? 0 ) );
		$all[]   = array( 'label' => __( 'Renewal overdue', 'hvacb' ), 'group' => __( 'Subscriptions', 'hvacb' ), 'on' => $renewal, 'ts' => (int) ( $last['subscription:renewal_overdue'] ?? 0 ) );
		return $all;
	}

	/* ---------------------------------------------------------------- render */

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab   = MessagesRules::tab( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '' );
		$saved = isset( $_GET['saved'] ) && '1' === (string) sanitize_text_field( wp_unslash( $_GET['saved'] ) );
		$test  = isset( $_GET['test'] ) ? sanitize_key( wp_unslash( $_GET['test'] ) ) : '';
		// phpcs:enable

		echo '<div class="wrap hvacb-admin hvacb-msgs"><div class="hvacb-page-head"><h1>' . esc_html__( 'Messages & alerts', 'hvacb' ) . '</h1></div>';
		echo '<p class="hvacb-sub">' . esc_html__( 'How your team receives operational alerts, and when routine notifications are held or grouped.', 'hvacb' ) . '</p>';

		echo '<nav class="hvm-tabs" aria-label="' . esc_attr__( 'Messages and alerts sections', 'hvacb' ) . '">';
		foreach ( MessagesRules::tabs() as $key => $label ) {
			echo '<a class="hvm-tab' . ( $key === $tab ? ' is-on' : '' ) . '" href="' . esc_url( self::url( $key ) ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( __( $label, 'hvacb' ) ) . '</a>'; // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
		}
		echo '</nav>';

		if ( $saved ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Saved.', 'hvacb' ) . '</p></div>';
		}
		if ( 'ok' === $test ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Test email sent to you. Check your inbox and spam folder.', 'hvacb' ) . '</p></div>';
		} elseif ( 'fail' === $test ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The website could not send the test email. Ask your host, or check your email plugin settings.', 'hvacb' ) . '</p></div>';
		}

		if ( MessagesRules::TAB_QUIET === $tab ) {
			self::tab_quiet();
		} elseif ( MessagesRules::TAB_CHANNELS === $tab ) {
			self::tab_channels();
		} else {
			self::tab_overview();
		}
		echo '</div>';
	}

	private static function form_open( string $section ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="hvacb_notifications_save"><input type="hidden" name="section" value="' . esc_attr( $section ) . '">';
		wp_nonce_field( self::NONCE );
	}

	private static function form_close(): void {
		echo '<p><button class="button button-primary" type="submit">' . esc_html__( 'Save changes', 'hvacb' ) . '</button></p></form>';
	}

	/** Operational alerts stay here; customer-facing email diagnostics now live in Marketing. */
	private static function tab_overview(): void {
		$settings = NotificationSettings::get();
		$mode = sanitize_key( (string) ( $settings['mode'] ?? 'balanced' ) );
		$quiet = (string) ( $settings['quiet_start'] ?? '' );
		$until = (string) ( $settings['quiet_end'] ?? '' );
		echo '<div class="hvm-grid">';
		echo '<div class="hvm-card"><h2>' . esc_html__( 'Team notifications', 'hvacb' ) . '</h2>';
		echo '<p class="hvm-muted">' . esc_html__( 'Decide how your team receives service updates, important exceptions and inbox alerts.', 'hvacb' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( self::url( MessagesRules::TAB_CHANNELS ) ) . '">' . esc_html__( 'Configure channels', 'hvacb' ) . '</a></p></div>';
		echo '<div class="hvm-card"><h2>' . esc_html__( 'Quiet hours', 'hvacb' ) . '</h2>';
		echo '<p class="hvm-muted">' . esc_html__( 'Current alert mode:', 'hvacb' ) . ' <strong>' . esc_html( ucfirst( $mode ) ) . '</strong>.</p>';
		if ( '' !== $quiet && '' !== $until && $quiet !== $until ) { echo '<p class="hvm-muted">' . esc_html( $quiet . ' – ' . $until ) . '</p>';
		}
		echo '<p><a class="button" href="' . esc_url( self::url( MessagesRules::TAB_QUIET ) ) . '">' . esc_html__( 'Review quiet hours', 'hvacb' ) . '</a></p></div>';
		echo '</div>';
		echo '<div class="hvm-card"><h2>' . esc_html__( 'Customer email communications', 'hvacb' ) . '</h2>';
		echo '<p class="hvm-muted">' . esc_html__( 'Email templates, activation, wording and delivery diagnostics are together in Grow > Marketing.', 'hvacb' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'page' => MarketingPage::PAGE, 'tab' => 'transactional' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Open transactional emails', 'hvacb' ) . '</a></p></div>';
	}

	/** Operationally read-only email health + recently generated messages, now under Marketing. */
	public static function render_email_health(): void {
		echo '<section class="hmes-preferences" id="email-delivery-status">';
		if ( ! current_user_can( self::CAP ) ) {
			echo '<p>' . esc_html__( 'Only an authorized business owner can inspect email transport diagnostics and send a test message.', 'hvacb' ) . '</p></section>';
			return;
		}
		$open = isset( $_GET['panel'] ) && 'health' === sanitize_key( wp_unslash( $_GET['panel'] ) ) ? ' open' : '';
		echo '<details' . $open . '><summary><span><strong>' . esc_html__( 'Email delivery checks & recent activity', 'hvacb' ) . '</strong><small>' . esc_html__( 'Review application-level diagnostics, previous send attempts and send a test email to yourself.', 'hvacb' ) . '</small></span><span class="hmes-group-count">' . esc_html__( 'Diagnostics', 'hvacb' ) . '</span></summary><div class="hmes-preferences-body">';
		echo '<p class="hvm-muted" style="margin-bottom:14px">' . esc_html__( 'An accepted email or successful WordPress mail call is not proof that the recipient received it.', 'hvacb' ) . '</p>';
		self::email_health_content();
		echo '</div></details></section>';
	}

	private static function email_health_content(): void {
		$checks  = EmailStatusRules::checks( self::facts() );
		$summary = MessagesRules::summary( $checks );
		$rows    = self::overview_rows( self::catalogue() );
		$off     = MessagesRules::off_count( $rows );
		$pills   = array( 'ok' => array( 'good', __( 'Working', 'hvacb' ) ), 'warn' => array( 'warn', __( 'Needs attention', 'hvacb' ) ), 'off' => array( 'muted', __( 'Off', 'hvacb' ) ) );

		$headline = 'ok' === $summary['state']
			? __( 'No application configuration warnings found', 'hvacb' )
			/* translators: %d: number of problems */
			: sprintf( _n( '%d thing needs attention', '%d things need attention', $summary['warnings'], 'hvacb' ), $summary['warnings'] );
		echo '<div class="hvm-card hvm-status is-' . esc_attr( $summary['state'] ) . '"><div><h2>' . esc_html( $headline ) . '</h2>';
		/* translators: %d: number of switched-off emails */
		echo '<p class="hvm-muted">' . esc_html( sprintf( _n( '%d customer email is switched off.', '%d customer emails are switched off.', $off, 'hvacb' ), $off ) ) . ' <a href="' . esc_url( add_query_arg( array( 'page' => MarketingPage::PAGE, 'tab' => 'transactional', 'panel' => 'settings' ), admin_url( 'admin.php' ) ) . '#transactional-settings' ) . '">' . esc_html__( 'Review them', 'hvacb' ) . '</a></p></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::TEST ) . '">';
		wp_nonce_field( self::TEST );
		echo '<button class="button">' . esc_html__( 'Send a test email to me', 'hvacb' ) . '</button></form></div>';

		echo '<div class="hvm-grid">';
		echo '<div class="hvm-card"><h2>' . esc_html__( 'Health checks', 'hvacb' ) . '</h2><ul class="hvm-list">';
		foreach ( $checks as $check ) {
			$pill = $pills[ $check['state'] ] ?? $pills['off'];
			echo '<li><div><strong>' . esc_html( $check['label'] ) . '</strong><br><span class="hvm-muted">' . esc_html( $check['note'] ) . '</span></div><span class="hvm-pill hvm-pill-' . esc_attr( $pill[0] ) . '">' . esc_html( $pill[1] ) . '</span></li>';
		}
		echo '</ul></div>';

		$recent = MessagesRules::recent( $rows, 8 );
		echo '<div class="hvm-card"><h2>' . esc_html__( 'Recently sent', 'hvacb' ) . '</h2>';
		if ( ! $recent ) {
			echo '<p class="hvm-muted">' . esc_html__( 'No customer email has been sent yet. They appear here as bookings and payments happen.', 'hvacb' ) . '</p>';
		} else {
			echo '<ul class="hvm-list">';
			foreach ( $recent as $row ) {
				echo '<li><div><strong>' . esc_html( $row['label'] ) . '</strong><br><span class="hvm-muted">' . esc_html( $row['group'] ) . '</span></div><span class="hvm-when">' . esc_html( EmailStatusRules::ago( (int) $row['ts'], time() ) ) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</div></div>';
	}

	/** Shared native transactional settings; rendered under Grow > Marketing without copying option storage. */
	public static function render_customer_controls(): void {
		echo '<section class="hmes-preferences" id="transactional-settings">';
		if ( ! current_user_can( self::CAP ) ) {
			echo '<p>' . esc_html__( 'Only a business owner with notification settings access may change transactional email preferences.', 'hvacb' ) . '</p></section>';
			return;
		}
		$open = isset( $_GET['panel'] ) && 'settings' === sanitize_key( wp_unslash( $_GET['panel'] ) ) ? ' open' : '';
		echo '<details' . $open . '><summary><span><strong>' . esc_html__( 'Configure transactional messages', 'hvacb' ) . '</strong><small>' . esc_html__( 'Choose which customer emails are active and customize their wording.', 'hvacb' ) . '</small></span><span class="hmes-group-count">' . esc_html__( 'Preferences', 'hvacb' ) . '</span></summary><div class="hmes-preferences-body">';
		self::tab_customer();
		echo '</div></details></section>';
	}

	private static function tab_customer(): void {
		$groups = self::catalogue();
		$s      = NotificationSettings::get();

		self::form_open( MessagesRules::TAB_CUSTOMER );
		echo '<p class="hvm-muted hvm-intro">' . esc_html__( 'Tick the emails you want customers to receive. Leave the wording blank to use the standard text. Identity verification emails are always on.', 'hvacb' ) . '</p>';
		foreach ( $groups as $group ) {
			echo '<div class="hvm-card"><h2>' . esc_html( $group['title'] ) . '</h2><p class="hvm-muted">' . esc_html( $group['hint'] ) . '</p>';
			echo '<table class="hvm-table"><thead><tr><th>' . esc_html__( 'Email', 'hvacb' ) . '</th><th>' . esc_html__( 'Last sent', 'hvacb' ) . '</th></tr></thead><tbody>';
			foreach ( $group['rows'] as $row ) {
				echo '<tr><td><label><input type="checkbox" name="' . esc_attr( $row['field'] ) . '" value="1" ' . checked( $row['on'], true, false ) . '> ' . esc_html( $row['label'] ) . '</label>';
				echo '<details class="hvm-wording"><summary>' . esc_html__( 'Change the wording', 'hvacb' ) . '</summary><textarea name="' . esc_attr( $row['text_field'] ) . '" rows="3" class="large-text" placeholder="' . esc_attr__( 'Blank uses the standard wording.', 'hvacb' ) . '">' . esc_textarea( $row['text'] ) . '</textarea></details>';
				// Existing enabled switch and the separate MailerPress visual editor both remain visible.
				// Resolve by stable native event key, never by development-site campaign ID.
				$field = (string) $row['field'];
				$key = str_starts_with( $field, 'email_' ) ? 'plan.' . substr( $field, 6 )
					: ( str_starts_with( $field, 'acct_' ) ? 'account.' . substr( $field, 5 )
						: 'booking.' . $field );
				if ( current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' ) ) {
					$link = EmailCatalogueEditor::link_for( $key );
					if ( ! empty( $link['editable'] ) && ! empty( $link['editor_url'] ) ) {
						echo '<p class="hvm-muted"><a href="' . esc_url( $link['editor_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Edit email design', 'hvacb' ) . '</a></p>';
					}
				}
				echo '</td>';
				echo '<td class="hvm-when">' . esc_html( EmailStatusRules::ago( $row['ts'], time() ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}

		echo '<div class="hvm-card"><h2>' . esc_html__( 'Subscription renewals', 'hvacb' ) . '</h2>';
		echo '<p class="hvm-muted">' . esc_html__( 'The store creates the renewal invoices. These reminders go only for unpaid manual renewals, once before the due date and once if overdue. Leave this off if the store already sends its own reminders.', 'hvacb' ) . '</p>';
		echo '<p><label><input type="checkbox" name="subscription_renewal_email" value="1" ' . checked( ! empty( $s['subscription_renewal_email'] ), true, false ) . '> ' . esc_html__( 'Email customers about upcoming and overdue renewals', 'hvacb' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Remind them', 'hvacb' ) . ' <input type="number" class="small-text" name="subscription_reminder_days" min="1" max="14" value="' . (int) $s['subscription_reminder_days'] . '"> ' . esc_html__( 'days before the due date', 'hvacb' ) . '</label></p></div>';
		self::form_close();
	}

	private static function tab_quiet(): void {
		$s = NotificationSettings::get();
		self::form_open( MessagesRules::TAB_QUIET );
		echo '<div class="hvm-card"><h2>' . esc_html__( 'How often should people be alerted?', 'hvacb' ) . '</h2>';
		$choices = array(
			'balanced' => array( __( 'Balanced (recommended)', 'hvacb' ), __( 'Important changes first. Routine booking, payment and rewards updates are grouped.', 'hvacb' ) ),
			'quiet'    => array( __( 'Quiet', 'hvacb' ), __( 'Fewer interruptions. Routine updates wait in the inbox or a summary.', 'hvacb' ) ),
			'detailed' => array( __( 'Detailed', 'hvacb' ), __( 'More status updates, still grouped so one booking is not ten alerts.', 'hvacb' ) ),
		);
		foreach ( $choices as $key => $parts ) {
			echo '<p class="hvm-choice"><label><input type="radio" name="mode" value="' . esc_attr( $key ) . '" ' . checked( $s['mode'], $key, false ) . '> <strong>' . esc_html( $parts[0] ) . '</strong></label><br><span class="hvm-muted">' . esc_html( $parts[1] ) . '</span></p>';
		}
		echo '<p class="hvm-muted">' . esc_html__( 'Cancellations, account safety and real payment problems are never silenced by this setting.', 'hvacb' ) . '</p></div>';

		echo '<div class="hvm-card"><h2>' . esc_html__( 'Quiet hours and summary', 'hvacb' ) . '</h2>';
		echo '<p><label>' . esc_html__( 'Hold routine alerts from', 'hvacb' ) . ' <input type="time" name="quiet_start" value="' . esc_attr( $s['quiet_start'] ) . '"></label> &nbsp; <label>' . esc_html__( 'until', 'hvacb' ) . ' <input type="time" name="quiet_end" value="' . esc_attr( $s['quiet_end'] ) . '"></label></p>';
		echo '<p class="hvm-muted">' . esc_html__( 'Business time. Same start and end turns quiet hours off.', 'hvacb' ) . '</p>';
		echo '<p><label><input type="checkbox" name="team_digest" value="1" ' . checked( ! empty( $s['team_digest'] ), true, false ) . '> ' . esc_html__( 'Group non-urgent team activity into a daily summary', 'hvacb' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Send the summary at', 'hvacb' ) . ' <input type="number" class="small-text" name="digest_hour" min="0" max="23" value="' . (int) $s['digest_hour'] . '"> ' . esc_html__( 'o\'clock (0 to 23)', 'hvacb' ) . '</label></p>';
		echo '<p class="hvm-note">' . esc_html__( 'These settings decide what is grouped and held in the Inbox, and what may reach a phone. A phone only gets alerts once its owner has set it up (see Channels).', 'hvacb' ) . '</p></div>';
		self::form_close();
	}

	private static function tab_channels(): void {
		$s     = NotificationSettings::get();
		$push  = PushConfiguration::status();
		$ready = ! empty( $push['ready'] );

		echo '<div class="hvm-card"><h2>' . esc_html__( 'Where messages go', 'hvacb' ) . '</h2><ul class="hvm-list">';
		$reasons = array(
			'off'    => array( __( 'Switched off. Tick "Allow phone alerts" below to turn them on.', 'hvacb' ), 'muted', __( 'Off', 'hvacb' ) ),
			'https'  => array( __( 'Phones only accept alerts from a secure site. This site is not using https.', 'hvacb' ), 'warn', __( 'Needs https', 'hvacb' ) ),
			'server' => array( __( 'This server is missing something alerts need (OpenSSL, or a site admin email address).', 'hvacb' ), 'warn', __( 'Server problem', 'hvacb' ) ),
			'keys'   => array( __( 'Creating this site\'s alert key. Reload this page.', 'hvacb' ), 'warn', __( 'Setting up', 'hvacb' ) ),
		);
		if ( $ready && ! PushCrypto::self_test() ) {
			$phone = array( __( 'Alerts are on, but this server failed its encryption check, so nothing can be sent. Ask your host about PHP OpenSSL.', 'hvacb' ), 'warn', __( 'Server problem', 'hvacb' ) );
		} elseif ( $ready ) {
			$phone = array( __( 'Working. The site\'s alert key is created automatically. Each person turns alerts on from their own phone; a banner guides them.', 'hvacb' ), 'good', __( 'Ready', 'hvacb' ) );
		} else {
			$phone = $reasons[ (string) ( $push['reason'] ?? 'off' ) ] ?? $reasons['off'];
		}
		$channels = array(
			array( __( 'Email', 'hvacb' ), __( 'Booking, payment and account emails go out through your website\'s email. Use the test button on Overview to check it.', 'hvacb' ), 'good', __( 'On', 'hvacb' ) ),
			array( __( 'Inbox', 'hvacb' ), __( 'Your team\'s list of jobs that need attention. Always on.', 'hvacb' ), 'good', __( 'On', 'hvacb' ) ),
			array( __( 'Phone alerts', 'hvacb' ), $phone[0], $phone[1], $phone[2] ),
		);
		foreach ( $channels as $c ) {
			echo '<li><div><strong>' . esc_html( $c[0] ) . '</strong><br><span class="hvm-muted">' . esc_html( $c[1] ) . '</span></div><span class="hvm-pill hvm-pill-' . esc_attr( $c[2] ) . '">' . esc_html( $c[3] ) . '</span></li>';
		}
		echo '</ul></div>';

		if ( $ready ) {
			$team = TeamAlerts::team_overview();
			$on   = count( array_filter( $team, static function ( $p ) { return $p['phones'] > 0; } ) );
			echo '<div class="hvm-card"><h2>' . esc_html__( 'Team phones', 'hvacb' ) . '</h2>';
			/* translators: 1: people with alerts on, 2: people on the team */
			echo '<p class="hvm-muted">' . esc_html( sprintf( __( '%1$d of %2$d people have alerts on a phone. Everyone sees a short set-up prompt in the Inbox; each person has to tap Allow on their own phone.', 'hvacb' ), $on, count( $team ) ) ) . '</p>';
			echo '<ul class="hvm-list">';
			foreach ( $team as $person ) {
				$label = $person['phones'] > 0
					? sprintf( _n( '%d phone', '%d phones', $person['phones'], 'hvacb' ), $person['phones'] )
					: __( 'Not set up', 'hvacb' );
				echo '<li><div><strong>' . esc_html( $person['name'] ) . '</strong><br><span class="hvm-muted">' . esc_html( $person['role'] ) . '</span></div><span class="hvm-pill hvm-pill-' . ( $person['phones'] > 0 ? 'good' : 'muted' ) . '">' . esc_html( $label ) . '</span></li>';
			}
			echo '</ul></div>';
		}

		self::form_open( MessagesRules::TAB_CHANNELS );
		echo '<div class="hvm-card"><h2>' . esc_html__( 'Switches', 'hvacb' ) . '</h2>';
		$flags = array(
			'push_enabled'                    => __( 'Allow phone alerts', 'hvacb' ),
			'customer_rewards'                => __( 'Include loyalty activity in customer alerts', 'hvacb' ),
			'pause_engagement_for_open_cases' => __( 'Pause optional marketing while a customer complaint is open', 'hvacb' ),
		);
		foreach ( $flags as $key => $label ) {
			echo '<p><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1" ' . checked( ! empty( $s[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<p class="hvm-muted">' . esc_html__( 'Marketing always needs the customer\'s own consent, whatever is ticked here.', 'hvacb' ) . '</p></div>';
		self::form_close();
	}
}
