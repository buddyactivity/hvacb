<?php
/**
 * Source-aware bridge from HVACB's message catalogue to editable MailerPress campaigns.
 *
 * Does NOT activate marketing workflows or swap native email senders. Unsupported
 * messages get design-only drafts until an event-specific adapter is verified.
 */
namespace HVACB\Notifications;

use HVACB\Marketing\MarketingPrograms;
use HVACB\Marketing\CampaignFoundation;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

final class EmailCatalogueEditor {
	const DRAFTS = 'hvacb_email_catalogue_edit_drafts_v1';
	const EDIT_ACTION = 'hvacb_email_catalogue_open_editor';
	const MAX_BATCH = 32;

	public static function register(): void {
		add_action( 'admin_post_' . self::EDIT_ACTION, array( __CLASS__, 'handle_edit' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 10 );
	}

	private static function permitted(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' )
			&& current_user_can( 'hvacb_manage_campaigns' );
	}

	public static function definitions(): array {
		// Avoid re-running six marketing status queries for every catalogue row.
		static $cache = null;
		if ( is_array( $cache ) ) { return $cache;
		}
		$rows = array();
		foreach ( EmailCatalogue::entries() as $key => $entry ) {
			$rows[$key] = $entry + array( 'design_family' => 'transactional' );
			$rows[$key]['design_family'] = 'transactional';
			$rows[$key]['selected'] = ! empty( $entry['enabled'] ) && ! empty( $entry['available'] );
		}
		foreach ( MarketingPrograms::definitions() as $key => $definition ) {
			$status = MarketingPrograms::status( $key );
			$full = 'marketing.' . $key;
			$rows[$full] = array(
				'key' => $full,
				'group' => 'Promotional programs',
				'label' => (string) ( $definition['name'] ?? $key ),
				'purpose' => (string) ( $definition['description'] ?? '' ),
				'source' => (string) ( $definition['source'] ?? '' ),
				'feature' => 'marketing',
				'design_family' => 'promotional',
				'available' => true,
				'enabled' => ! empty( $status['requested'] ),
				'selected' => ! empty( $status['requested'] ),
				'required' => false,
				'preview' => false,
				'campaign_id' => (int) ( $status['campaign_id'] ?? 0 ),
				'workflow_state' => (string) ( $status['state'] ?? '' ),
				'prerequisites' => (array) ( $definition['needs'] ?? array() ),
			);
		}
		$cache = $rows;
		return $cache;
	}

	private static function extra_drafts(): array {
		$items = get_option( self::DRAFTS, array() );
		return is_array( $items ) ? $items : array();
	}

	private static function campaign_id( string $key, array $entry ): int {
		if ( $key === EmailRequestDesign::KEY ) {
			return (int) ( EmailRequestDesign::state()['draft_campaign_id'] ?? 0 );
		}
		if ( $key === EmailDesignBinding::KEY ) {
			return (int) ( EmailDesignBinding::state()['draft_campaign_id'] ?? 0 );
		}
		if ( $entry['design_family'] === 'promotional' && ! empty( $entry['campaign_id'] ) ) {
			return (int) $entry['campaign_id'];
		}
		return (int) ( self::extra_drafts()[$key]['campaign_id'] ?? 0 );
	}

	private static function campaign_state( int $id ): array {
		if ( $id < 1 ) { return array();
		}
		global $wpdb;
		$table = $wpdb->prefix . 'mailerpress_campaigns';
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT campaign_id, campaign_type, status, name, automation_id FROM {$table} WHERE campaign_id=%d LIMIT 1", $id
		), ARRAY_A );
		return is_array( $row ) ? $row : array();
	}

	public static function editor_url( int $id ): string {
		if ( $id < 1 ) { return '';
		}
		// WordPress uses an encoded slash inside the MailerPress admin page slug.
		return admin_url( 'admin.php?page=mailerpress%2Fnew&edit=' . absint( $id ) );
	}

	public static function link_for( string $key ): array {
		$all = self::definitions();
		$entry = $all[$key] ?? null;
		if ( ! $entry ) { return array( 'available' => false, 'error' => 'unknown_key' );
		}
		$protected = ! empty( $entry['required'] ) || $key === 'identity.verification';
		$id = self::campaign_id( $key, $entry );
		$campaign = self::campaign_state( $id );
		$linked = $id > 0 && ! empty( $campaign );
		$can_create = ! $protected && ! empty( $entry['selected'] ) && ! empty( $entry['available'] );
		$live_adapter = in_array( $key, array( EmailRequestDesign::KEY, EmailDesignBinding::KEY, EmailEnquiryDesign::KEY ), true )
			|| EmailNativeNonFinancialDesign::supports( $key );
		$auto = $live_adapter && ( $key === EmailEnquiryDesign::KEY
			? EmailEnquiryDesign::enabled_for_auto_publish()
			: ( EmailNativeNonFinancialDesign::supports( $key )
				? EmailNativeNonFinancialDesign::auto_enabled( $key ) : EmailDesignAutoApproval::enabled_for( $key ) ) );
		if ( $protected ) {
			$delivery = 'Protected verification sender: no email design override.';
		} elseif ( $live_adapter && EmailBookingFinancialContract::supports( $key ) ) {
			$delivery = $auto
				? 'Validated visual introduction publishes automatically. Canonical native invoice/payment details remain intact.'
				: 'Financial draft is visual introduction only. Native amounts/tax/line items/links are preserved and site publication is OFF.';
		} elseif ( $live_adapter && EmailLoyaltyDesignContract::supports( $key ) ) {
			$delivery = $auto
				? 'Validated visual introduction publishes automatically; the original posted points, ledger balance and optional digest remain intact.'
				: 'Loyalty draft is introduction only. Original posted points, ledger balance and digest remain intact; site publication policy is OFF.';
		} elseif ( $live_adapter && EmailPlanDesignContract::supports( $key ) ) {
			$delivery = $auto
				? 'Validated plan visual introduction publishes automatically; real granted/remaining units, due dates and signed visit links stay native.'
				: 'Plan email is ON in native settings, but visual design remains draft-only. The original entitlement, remaining units, expiry, visit links and booking controls remain authoritative.';
		} elseif ( $live_adapter ) {
			$delivery = $auto
				? 'Save triggers validated automatic publication after the quiet period, without manual approval.'
				: ( $key === EmailEnquiryDesign::KEY || EmailNativeNonFinancialDesign::supports( $key )
					? 'Existing site-local draft. Automatic validated publication is supported but not enabled in the current site policy.'
					: 'Editable draft: owner review required until auto-approval support is validated.' );
		} else {
			$delivery = (string) $entry['design_family'] === 'promotional'
				? 'Draft design only. Marketing consent, suppression, workflow connection and activation remain separate.'
				: 'Draft design only. Native email is unchanged until an event-specific dynamic data contract and adapter are verified.';
		}
		return array(
			'key' => $key,
			'label' => (string) $entry['label'],
			'design_family' => (string) $entry['design_family'],
			'selected' => ! empty( $entry['selected'] ),
			'protected' => $protected,
			'campaign_id' => $linked ? $id : 0,
			'editor_url' => $linked && ! $protected ? self::editor_url( $id ) : '',
			'can_prepare' => $can_create && ! $linked,
			'editable' => $linked && ! $protected && self::permitted(),
			'auto_approval_enabled' => $auto,
			'live_design_adapter' => $live_adapter,
			'delivery_note' => $delivery,
			'workflow_state' => (string) ( $entry['workflow_state'] ?? '' ),
		);
	}

	/** Return a link to a nonce-protected POST action when there is no campaign yet. */
	public static function prepare_url( string $key ): string {
		return wp_nonce_url( add_query_arg( array(
			'action' => self::EDIT_ACTION, 'email_key' => $key,
		), admin_url( 'admin-post.php' ) ), self::EDIT_ACTION . ':' . $key );
	}

	private static function starter_block( string $type, array $attrs, array $data, array $children = array() ): array {
		return array( 'type' => $type, 'attributes' => $attrs, 'data' => $data,
			'children' => $children, 'clientId' => wp_generate_uuid4() );
	}

	/**
	 * For as-yet-unintegrated senders, use an explicitly DRAFT-ONLY editor shell.
	 * Never insert fictional customer/payment facts into a template marked ready.
	 */
	private static function starter_tree( string $key, string $label ): array {
		$name = (string) ( Brand::get()['name'] ?? 'Business' );
		$intro = self::starter_block( 'text',
			array( 'font-size' => '22px', 'font-weight' => '700',
				'color' => '#c7a675', 'font-family' => 'Georgia, serif',
				'padding-bottom' => '12px' ),
			array( 'content' => $name ) );
		$title = self::starter_block( 'text',
			array( 'font-size' => '25px', 'font-weight' => '600', 'color' => '#112837',
				'font-family' => 'Georgia, serif', 'padding-bottom' => '15px' ),
			array( 'content' => $label ) );
		$message = self::starter_block( 'text',
			array( 'font-size' => '15px', 'color' => '#475569',
				'font-family' => 'Arial, sans-serif', 'line-height' => '1.7' ),
			array( 'content' => 'Design preparation only. Ask the AI assistant for the exact event-specific data contract before writing personalized copy. This draft is not connected to customer delivery.' ) );
		$col = self::starter_block( 'column', array( 'vertical-align' => 'top' ),
			array(), array( $intro, $title, $message ) );
		$section = self::starter_block( 'section',
			array( 'background-color' => '#ffffff', 'padding-top' => '32px',
				'padding-bottom' => '32px', 'padding-left' => '32px', 'padding-right' => '32px' ),
			array( 'columnCount' => 1, 'size' => 'full' ), array( $col ) );
		return self::starter_block( 'page',
			array( 'width' => '600px', 'background-color' => '#f5f1eb', 'lock' => true ),
			array(), array( $section ) );
	}

	public static function prepare( string $key ): array {
		if ( ! self::permitted() ) { return array( 'success' => false, 'error' => 'administrator_mailerpress_permission_required' );
		}
		$entry = self::definitions()[$key] ?? null;
		if ( ! $entry || ! empty( $entry['required'] ) || empty( $entry['selected'] )
			|| empty( $entry['available'] ) ) {
			return array( 'success' => false, 'error' => 'unselected_unavailable_or_protected' );
		}
		$link = self::link_for( $key );
		if ( $link['campaign_id'] ) {
			return array( 'success' => true, 'already_exists' => true, 'editor_url' => $link['editor_url'],
				'campaign_id' => $link['campaign_id'], 'key' => $key, 'no_email_sent' => true );
		}
		if ( $key === EmailRequestDesign::KEY ) {
			$result = EmailRequestDesignAdmin::create_draft();
			$id = (int) ( $result['campaign_id'] ?? 0 );
			return ! empty( $result['success'] ) && $id
				? array( 'success' => true, 'campaign_id' => $id, 'editor_url' => self::editor_url( $id ), 'key' => $key, 'no_email_sent' => true )
				: array( 'success' => false, 'error' => (string) ( $result['error'] ?? 'create_failed' ) );
		}
		if ( $key === EmailDesignBinding::KEY ) {
			$result = EmailDesignAdmin::create_draft();
			$id = (int) ( $result['campaign_id'] ?? 0 );
			return ! empty( $result['success'] ) && $id
				? array( 'success' => true, 'campaign_id' => $id, 'editor_url' => self::editor_url( $id ), 'key' => $key, 'no_email_sent' => true )
				: array( 'success' => false, 'error' => (string) ( $result['error'] ?? 'create_failed' ) );
		}
		if ( ! class_exists( '\MailerPress\Api\Campaigns' ) ) {
			return array( 'success' => false, 'error' => 'mailerpress_missing' );
		}
		$request = new \WP_REST_Request( 'POST', '/mailerpress/v1/campaigns' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'title', 'HVACB • ' . $key . ' • isolated design draft' );
		// A marketing design-only draft is a newsletter, not a transactional receipt or an active automation.
		$request->set_param( 'campaign_type', $entry['design_family'] === 'promotional' ? 'newsletter' : 'transactional' );
		$request->set_param( 'meta', array(
			'json' => self::starter_tree( $key, (string) $entry['label'] ),
			'emailConfig' => array(
				'campaignSubject' => (string) $entry['label'] . ' — design draft',
				'email_type' => 'html',
			),
		) );
		$response = rest_do_request( $request );
		if ( is_wp_error( $response ) ) {
			return array( 'success' => false, 'error' => $response->get_error_code() );
		}
		if ( $response->is_error() ) {
			return array( 'success' => false, 'error' => 'provider_create_failed' );
		}
		$id = absint( $response->get_data() );
		if ( $id < 1 ) { return array( 'success' => false, 'error' => 'no_draft_id' );
		}
		$drafts = self::extra_drafts();
		$drafts[$key] = array( 'campaign_id' => $id, 'created_at' => current_time( 'mysql', true ),
			'state' => 'design_only_no_delivery_adapter', 'created_by' => get_current_user_id() );
		if ( ! update_option( self::DRAFTS, $drafts, false ) && self::extra_drafts() !== $drafts ) {
			return array( 'success' => false, 'error' => 'draft_created_but_not_linked', 'campaign_id' => $id );
		}
		return array(
			'success' => true, 'campaign_id' => $id, 'editor_url' => self::editor_url( $id ),
			'key' => $key, 'design_only' => true, 'no_email_sent' => true,
			'delivery_note' => 'Not published or connected to any workflow; event-specific field adapter is pending.',
		);
	}

	public static function handle_edit(): void {
		if ( ! self::permitted() ) { wp_die( 'Administrator and email permissions required.', '', array( 'response' => 403 ) );
		}
		$key = isset( $_GET['email_key'] ) ? sanitize_text_field( wp_unslash( $_GET['email_key'] ) ) : '';
		check_admin_referer( self::EDIT_ACTION . ':' . $key );
		$result = self::prepare( $key );
		if ( ! empty( $result['success'] ) && ! empty( $result['editor_url'] ) ) {
			wp_safe_redirect( $result['editor_url'] );
		} else {
			wp_safe_redirect( add_query_arg( array(
				'page' => 'hvacb-marketing', 'tab' => 'transactional', 'email_view' => 'all',
				'email_edit_notice' => sanitize_key( (string) ( $result['error'] ?? 'not_available' ) ),
			), admin_url( 'admin.php' ) ) . '#hmes-library-heading' );
		}
		exit;
	}

	/**
	 * Actual provenance instructions, not an unsupported promise that arbitrary
	 * placeholders will resolve in customer mail. Specific kinds are deliberately
	 * grouped only when their live sender shares that exact path.
	 */
	private static function source_instructions( string $key ): array {
		if ( $key === 'identity.verification' ) {
			return array(
				'event' => 'Identity verification challenge',
				'facts' => 'Identity sender owns one-time codes and verified recipient identity. Never expose or store codes in an AI design.',
				'read' => array( 'src/Identity/EmailIdentity.php', 'src/Notifications/EmailCatalogue.php' ),
				'editable_copy' => false, 'verified_dynamic_tokens' => array(),
				'send_policy' => 'Protected; do not create or auto-approve an email-designer version.',
			);
		}
		if ( str_starts_with( $key, 'booking.' ) ) {
			$kind = substr( $key, strlen( 'booking.' ) );
			$sources = array(
				'enquiry_received' => 'New booking row with is_enquiry=true. A request for pricing, not a confirmed price or order.',
				'request_received' => 'New booking row with confirmation_status=requested. Never assert a confirmed appointment or payment.',
				'confirmed' => 'Confirmed booking event and confirmation_status=confirmed. When and staff are never to be assumed when absent.',
				'declined' => 'Declined booking event. Only its current declined status is authoritative.',
				'rescheduled' => 'Rescheduled booking event; fresh starts_at_utc rendered in the WordPress site timezone.',
				'cancelled' => 'Cancelled booking event; do not present the previous scheduled visit as valid.',
				'reminder_24h' => 'Native hourly BookingMail::sweep() and BookingEmail::reminder_due(): 20–24 hours before the recorded start, for confirmed, not-started bookings made before the window; use verified site-local time, never assume tomorrow.',
				'reminder_same_day' => 'Native hourly BookingMail::sweep() and BookingEmail::reminder_due(): 1–3 hours before the recorded start, for confirmed, not-started bookings made before the window; use verified site-local time, never assume today.',
				'completed' => 'Completion event; use actual fulfilment_status rather than payment or proposed dates.',
				'points_earned' => 'Actual positive posted points only. PointsDigestBridge is enabled on some sites: its canonical combined breakdown overrides at priority 999999; visual intro must run after it, preserve ledger balance and never send twice.',
				'no_show' => 'No-show event; no assumptions about customer intent.',
				'invoice' => 'InvoiceRules SEND/HOLD/SKIP and verified recipient. Source-verified invoice details and itemization remain inside canonical native email; MailerPress is visual introduction only.',
				'payment_received' => 'Native hvacb_order_settled event, not booking creation. Cumulative paid_minor does not necessarily equal this single transaction or prove full settlement.',
				'payment_due' => 'Native payment_due sweep and BookingEmail::payment_due: amount=max(total_minor-paid_minor,0), excludes reported payment evidence; canonical native details preserved.',
				'payment_failed' => 'Native hvacb_payment_failed callback; one failed attempt does not prove a full booking failure. Do not invent charges, amounts or a payment link.',
				'refunded' => 'Native hvacb_order_refunded event with event-specific refunded_minor and updated refund state; never infer a full refund or bank arrival time.',
			);
			return array(
				'event' => (string) ( $sources[$kind] ?? 'Native booking event, kind must be verified before custom design.' ),
				'facts' => 'BookingMail::vars builds name from customer_name; public reference from booking_id; services from BookingRepository::items product_name/quantity; schedule from starts_at_utc via wp_date; staff only when not suggested; amounts and currency only from recorded booking/order data. Native event decides which fields are present.',
				'read' => array( 'src/Notifications/BookingMail.php::register/send/vars',
					'src/Notifications/BookingEmail.php::kind_for_new/build',
					'src/Booking/BookingRepository.php::find/items',
					'src/Notifications/EmailAuthoringContext.php::values',
					'src/Notifications/EmailDesignBinding.php',
					'src/Notifications/EmailRequestDesign.php',
					'src/Notifications/EmailEnquiryDesign.php',
					'src/Notifications/EmailNativeNonFinancialDesign.php',
                    'src/Notifications/EmailBookingReminderContract.php',
                    'src/Notifications/EmailBookingFinancialContract.php',
                    'src/Notifications/InvoiceRules.php',
                    'src/Notifications/EmailLoyaltyDesignContract.php',
                    'src/Notifications/EmailAccountRewardsDesign.php' ),
				'verified_dynamic_tokens' => $key === EmailDesignBinding::KEY
					? array_keys( EmailAuthoringContext::fields() )
					: ( EmailNativeNonFinancialDesign::supports( $key )
						? array_keys( EmailNativeNonFinancialDesign::fields( $key ) )
						: ( in_array( $key, array( EmailRequestDesign::KEY, EmailEnquiryDesign::KEY ), true )
							? array_keys( EmailRequestDesign::fields() ) : array() ) ),
				'send_policy' => 'BookingMail owns the selected on/off switch, valid recipient, is_test/sentinel guard, deduplication and native delivery. Design does not create a new send.',
			);
		}
		if ( str_starts_with( $key, 'account.' ) ) {
			return array(
				'event' => 'Recorded welcome or profile-completion loyalty points posted to a real WordPress user account.',
				'facts' => 'AccountMail::send reads wp_users display_name/user_email, actual posted points, myCred ledger balance and configured rewards page. Its user-meta claim prevents duplicate sends.',
				'read' => array( 'src/Notifications/AccountMail.php::send',
                    'src/Notifications/AccountEmail.php::build',
                    'src/Notifications/EmailAccountRewardsDesign.php',
                    'src/Notifications/EmailLoyaltyDesignContract.php',
                    'src/Loyalty/Services.php' ),
				'verified_dynamic_tokens' => EmailNativeNonFinancialDesign::supports( $key )
                    ? array_keys( EmailNativeNonFinancialDesign::fields( $key ) ) : array(),
                'send_policy' => 'AccountMail remains the only sender. Welcome and profile bonus preserve user-meta duplicate claims, actual positive posted points, ledger balance and original rewards link. Validated visual intro runs after native HTML assembly; no separate MailerPress send.',
			);
		}
		if ( str_starts_with( $key, 'loyalty.' ) ) {
			return array(
				'event' => 'A loyalty notice from the rewards engine: points about to expire, a voucher about to expire, or a scratch card waiting.',
				'facts' => 'ExpiryReminders reads the real points ledger balance, inactivity date and issued voucher list, and claims each warning once. RewardCardEmail runs when a scratch card row is really issued; the prize is never named. The native message keeps every number, date and the rewards link.',
				'read' => array( 'src/Notifications/ExpiryReminders.php::run/send',
					'src/Notifications/ExpiryEmail.php::build',
					'src/Notifications/RewardCardEmail.php::send',
					'src/Notifications/EmailRewardNoticeDesignContract.php',
					'src/Notifications/EmailRewardNoticeDesignAdapter.php' ),
				'verified_dynamic_tokens' => EmailRewardNoticeDesignContract::supports( $key )
					? array_keys( EmailRewardNoticeDesignContract::fields( $key ) ) : array(),
				'send_policy' => 'ExpiryReminders and RewardCardEmail remain the only senders, with their once-only claims and recipient guards. MailerPress supplies a validated visual introduction; the native message stays intact below it. The on/off setting is the rewards warning-days setting.',
			);
		}
		if ( str_starts_with( $key, 'plan.' ) ) {
			return array(
				'event' => 'One of seven native PlanMail events: actual entitlement grant/use/expiry or VisitService due/overdue/VisitOffers signed slot offer.',
                'facts' => 'PlanMail::send loads EntitlementStore::find and PlanService::view: real customer name, plan rules name, granted units, live ledger balance, expiry and optional booking. VisitService provides true due/window dates; VisitOffers provides real signed URLs and hold duration. All numerical/date/link facts remain in the original native record.',
                'read' => array( 'src/Plans/PlanMail.php::send/send_notices',
                    'src/Plans/EntitlementStore.php::find',
                    'src/Plans/PlanService.php::view',
                    'src/Plans/PlanEmail.php::build',
                    'src/Plans/VisitService.php::run_daily',
                    'src/Plans/VisitOffers.php::send_offer',
                    'src/Notifications/EmailPlanDesignContract.php',
                    'src/Notifications/EmailPlanDesignAdapter.php' ),
                'verified_dynamic_tokens' => EmailPlanDesignContract::supports( $key )
                    ? array_keys( EmailPlanDesignContract::fields( $key ) ) : array(),
                'send_policy' => 'Native PlanMail stays the only sender with all existing plan enable switches, real recipient, entitlement and visit ledger. MailerPress supplies a validated visual introduction only, preserving native subject, balances, expiry, and signed visit offer links; policy remains client-local.',
			);
		}
		if ( str_starts_with( $key, 'marketing.' ) ) {
			return array(
				'event' => 'Owner-selected marketing program, not a transactional booking event.',
				'facts' => 'MarketingPrograms::definitions gives program purpose, customer audience and prerequisites; CampaignFoundation supplies approved brand design; AudienceEngine and MarketingSync supply consent-aware marketing eligibility. The AI must verify offered rewards, service products and any personalization against actual connected MailerPress fields.',
				'read' => array( 'src/Marketing/MarketingPrograms.php::definitions/brief/status',
					'src/Marketing/CampaignFoundation.php::brand/design_system',
					'src/Marketing/AudienceEngine.php',
					'src/Marketing/MarketingActivation.php',
					'src/Marketing/CampaignBuilder.php' ),
				'verified_dynamic_tokens' => array(),
				'send_policy' => 'Draft design alone cannot send. Marketing requires actual opt-in, suppression, sender configuration, linked campaign/workflow and separate activation readiness.',
			);
		}
		return array( 'event' => 'Unknown', 'read' => array(), 'facts' => '',
			'verified_dynamic_tokens' => array(), 'send_policy' => 'Do not design or send.' );
	}

	/**
	 * One read-only AI briefing for all selected messages. No customer data.
	 * Unsupported types give exact native source file but zero invented merge tags.
	 */
	public static function design_brief(): array {
		$brand = \HVACB\Marketing\CampaignBuilder::brand();
		$selected = array();
		$not_ready = 0;
		foreach ( self::definitions() as $key => $entry ) {
			if ( empty( $entry['selected'] ) ) { continue;
			}
			$link = self::link_for( $key );
			$contract = $entry['design_family'] === 'transactional'
				? EmailDefinitionDiscovery::context( $key ) : null;
			$is_supported = ! empty( $link['live_design_adapter'] );
			if ( ! $is_supported ) { ++$not_ready;
			}
			$group = (string) ( $entry['group'] ?? '' );
			$native_source = str_starts_with( $key, 'booking.' )
				? 'src/Notifications/BookingMail.php::vars and BookingEmail.php::build'
				: ( str_starts_with( $key, 'account.' ) ? 'src/Notifications/AccountMail.php::send and AccountEmail.php::build'
				: ( str_starts_with( $key, 'plan.' ) ? 'src/Plans/PlanMail.php::send and PlanEmail.php::build'
				: 'src/Marketing/MarketingPrograms.php::definitions/brief, CampaignFoundation and MailerPress consent/workflow' ) );
			$selected[] = array(
				'key' => $key, 'title' => (string) ( $entry['label'] ?? $key ),
				'group' => $group, 'family' => (string) $entry['design_family'],
				'purpose' => (string) ( $entry['purpose'] ?? $entry['label'] ?? '' ),
				'authoritative_source' => $native_source,
				'field_source_instructions' => self::source_instructions( $key ),
				'approved_fields' => $is_supported ? (array) ( $contract['fields'] ?? array() ) : array(),
				'field_contract_verified' => $is_supported,
				'editing' => $link,
				'preconditions' => $entry['design_family'] === 'promotional'
					? array( 'subscribed_contact', 'suppression', 'audience_rules', 'MailerPress_workflow', 'owner_program_selected', 'preflight' )
					: array( 'native_event', 'native_setting_enabled', 'correct_booking_or_account_data', 'one_delivery_claim' ),
				'publication_policy' => $is_supported
					? ( $link['auto_approval_enabled'] ? 'automatic_validated_immutable_snapshot'
						: ( ( $key === EmailEnquiryDesign::KEY || EmailNativeNonFinancialDesign::supports( $key ) )
							? 'automatic_supported_site_policy_disabled' : 'exact_snapshot_requires_supported_approval' ) )
					: 'blocked_until_verified_event_specific_fields_and_native_adapter',
			);
		}
		return array(
			'success' => true, 'schema_version' => 1,
			'selected_total' => count( $selected ),
			'not_yet_custom_integrated' => $not_ready,
			'site' => home_url( '/' ),
			'brand' => array_intersect_key( $brand, array_flip( array( 'name', 'logo', 'phone', 'address', 'website', 'color' ) ) ),
			'logo_note' => empty( $brand['logo'] ) ? 'The business logo is not configured. Use text brand; do not fabricate one.' : 'Use this configured business logo.',
			'design_guidance' => array(
				'Use the Storefront brand, color, typography and only actual site-owned media assets.',
				'Read this key’s explicit contract and source files before promising dynamic information.',
				'Only use exact approved_fields tokens. Empty means no custom field contract yet.',
				'Never substitute fictional sample facts into an outgoing email.',
				'Save the native email designer tree AND compiled HTML consistently.',
				'Do not turn on a sending workflow as a side effect of designing.',
				'Only audited linked native adapters may auto-publish; protected and financial sends keep native rules.',
				'Marketing requires subscription consent, suppression and linked workflow readiness.',
			),
			'selected' => $selected, 'no_customer_records_read' => true,
		);
	}

	/**
	 * Read-only cross-check of every native catalogue transaction's actual
	 * MailerPress source blocks, compiled HTML and no-send status. Does not
	 * approve, send, modify, or read individual customer/booking records.
	 */
	public static function luxury_draft_audit(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'mailerpress_campaigns';
		$rows = array();
		$failed = array();
		$ready = 0;
		$protected = 0;
		foreach ( EmailCatalogue::entries() as $key => $entry ) {
			$link = self::link_for( $key );
			if ( ! empty( $entry['required'] ) ) {
				++$protected;
				if ( ! empty( $link['editor_url'] ) || ! empty( $link['campaign_id'] ) ) {
					$failed[] = $key . ':protected_email_editable';
				}
				continue;
			}
			if ( empty( $entry['available'] ) || empty( $entry['enabled'] ) ) { continue;
			}
			$id = (int) ( $link['campaign_id'] ?? 0 );
			$issues = array();
			if ( $id < 1 ) {
				$issues[] = 'missing_mailerpress_draft';
			} else {
				$campaign = $wpdb->get_row( $wpdb->prepare(
					"SELECT campaign_id,campaign_type,status,automation_id,subject,content_html FROM {$table} WHERE campaign_id=%d LIMIT 1", $id
				), ARRAY_A );
				if ( ! is_array( $campaign ) || 'transactional' !== ( $campaign['campaign_type'] ?? '' )
					|| 'draft' !== ( $campaign['status'] ?? '' )
					|| (int) ( $campaign['automation_id'] ?? 0 ) !== 0 ) {
					$issues[] = 'not_isolated_transactional_draft';
				} else {
					$editor = json_decode( (string) ( $campaign['content_html'] ?? '' ), true );
					$html = get_option( 'mailerpress_batch_' . $id . '_html', '' );
					if ( ! is_array( $editor ) || ! $editor || ! is_string( $html )
						|| ! str_contains( $html, '<body' ) || ! str_contains( $html, '</body>' ) ) {
						$issues[] = 'missing_visual_blocks_or_compiled_html';
					} else {
						$visual = array( 'image' => array(), 'text' => array(), 'button' => array() );
						$walk = static function ( array $b ) use ( &$walk, &$visual ): void {
							$type = (string) ( $b['type'] ?? '' );
							if ( 'image' === $type ) { $visual['image'][] = array(
								'src' => (string) ( $b['attributes']['src'] ?? '' ),
								'alt' => (string) ( $b['attributes']['alt'] ?? '' ) );
							}
							if ( 'text' === $type || 'button' === $type ) {
								$visual[$type][] = (string) ( $b['data']['content'] ?? '' );
							}
							foreach ( (array) ( $b['children'] ?? array() ) as $child ) {
								if ( is_array( $child ) ) { $walk( $child );
								}
							}
						};
						$walk( $editor );
						$compiled_images = array();
						if ( preg_match_all( '/<img\b[^>]*>/is', $html, $tags ) ) {
							$compiled_images = $tags[0];
						}
						if ( count( $compiled_images ) !== count( $visual['image'] ) || count( $compiled_images ) < 2 ) {
							$issues[] = 'image_block_or_compiled_image_missing';
						}
						foreach ( $visual['image'] as $i => $im ) {
							if ( '' === $im['src'] || '' === $im['alt'] || ! str_starts_with( $im['src'], home_url( '/wp-content/uploads/' ) )
								|| ! attachment_url_to_postid( $im['src'] )
								|| ! isset( $compiled_images[$i] )
								|| ! str_contains( $compiled_images[$i], esc_attr( $im['src'] ) )
								|| ! str_contains( $compiled_images[$i], esc_attr( $im['alt'] ) ) ) {
								$issues[] = 'unverified_or_mismatched_media';
								break;
							}
						}
						foreach ( array_merge( $visual['text'], $visual['button'] ) as $copy ) {
							if ( '' !== trim( $copy ) && ! str_contains( html_entity_decode( $html, ENT_QUOTES | ENT_HTML5 ), $copy ) ) {
								$issues[] = 'editor_text_not_in_html';
								break;
							}
						}
						if ( ! str_contains( $html, 'href="' . home_url( '/' ) . '"' ) ) {
							$issues[] = 'site_website_button_missing';
						}
						if ( empty( $link['live_design_adapter'] ) && ( str_contains( $html, '[[HVACB:' )
							|| str_contains( (string) ( $campaign['subject'] ?? '' ), 'design draft' ) ) ) {
							$issues[] = 'unsupported_dynamic_fields_or_starter_subject';
						}
					}
				}
			}
			$rows[] = array( 'key' => $key, 'campaign_id' => $id,
				'ready' => ! $issues, 'issues' => array_values( array_unique( $issues ) ),
				'live_custom_adapter' => ! empty( $link['live_design_adapter'] ) );
			if ( $issues ) { foreach ( $issues as $issue ) { $failed[] = $key . ':' . $issue;
			} } else { ++$ready;
			}
		}
		return array(
			'success' => ! $failed, 'ready' => $ready, 'total' => count( $rows ),
			'protected_excluded' => $protected, 'failures' => $failed,
			'rows' => $rows, 'no_email_sent' => true, 'no_customer_records_read' => true,
			'no_data_changed' => true,
		);
	}

	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}
		$base = array(
			'category' => 'hvacb-email-design',
			'permission_callback' => static function (): bool { return self::permitted(); },
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
					'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		);
		wp_register_ability( 'hvacb-release-qa/email-luxury-draft-audit', array(
			'label' => 'Audit all designed transactional MailerPress emails without sending',
			'description' => 'Read-only full enabled transactional library check: blocks, compiled text, images/alt, subject, draft isolation, no unsupported tokens.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array { return self::luxury_draft_audit(); },
			'permission_callback' => static function (): bool { return self::permitted(); },
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => $base['meta'],
		) );
		wp_register_ability( 'hvacb-release-qa/email-editor-catalogue-smoke', array(
			'label' => 'Check actual owner-visible message catalogue editor links without writes',
			'description' => 'Read-only render and inspect preview buttons, existing Draft 2/3 links, selected promotional group, protected identity restrictions and AI brief.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array {
				$brief = self::design_brief();
				$request = self::link_for( EmailRequestDesign::KEY );
				$confirmed = self::link_for( EmailDesignBinding::KEY );
				$identity = self::link_for( 'identity.verification' );
				$marketing = self::link_for( 'marketing.repeat_bookings' );
				ob_start();
				try {
					EmailStudio::render();
					$markup = (string) ob_get_clean();
				} catch ( \Throwable $e ) {
					ob_end_clean();
					return array( 'success' => false, 'failed_checks' => array( 'render_failed' ),
						'error' => substr( $e->getMessage(), 0, 150 ) );
				}
				$checks = array(
					'message_catalogue_visible' => str_contains( $markup, 'Message catalogue' ),
					'request_site_local_link_or_prepare' => (int) $request['campaign_id'] > 0
						? str_contains( $markup, 'edit=' . (int) $request['campaign_id'] ) : ! empty( $request['can_prepare'] ),
					'confirmed_site_local_link_or_prepare' => (int) $confirmed['campaign_id'] > 0
						? str_contains( $markup, 'edit=' . (int) $confirmed['campaign_id'] ) : ! empty( $confirmed['can_prepare'] ),
					'mailerpress_edit_or_prepare_visible' => str_contains( $markup, 'Edit design' )
						|| str_contains( $markup, 'Prepare' ),
					'prepare_missing_link_action_visible' => str_contains( $markup, 'Prepare &amp; edit' ),
					'promotional_program_group_visible' => str_contains( $markup, 'Promotional programs' ),
					'current_selected_marketing_present' => ! empty( $marketing['selected'] ),
					'protected_verification_not_editable' => ! empty( $identity['protected'] )
						&& empty( $identity['editor_url'] ) && empty( $identity['can_prepare'] ),
					'native_sample_previews_preserved' => str_contains( $markup, 'Preview sample' ),
					'ai_design_brief_grounded' => ! empty( $brief['success'] )
						&& count( (array) ( $brief['selected'] ?? array() ) ) >= 2
						&& ! empty( $brief['brand']['name'] ),
					'no_customer_records_read_or_sent' => true,
				);
				$failed = array_keys( array_filter( $checks, static fn( bool $x ): bool => ! $x ) );
				return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
					'failed_checks' => $failed, 'checks' => $checks, 'markup_bytes' => strlen( $markup ),
					'no_data_changed' => true, 'no_email_sent' => true );
			},
			'permission_callback' => static function (): bool { return self::permitted(); },
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => array_merge( $base['meta'], array( 'annotations' => array(
				'readonly' => true, 'destructive' => false, 'idempotent' => true ) ) ),
		) );
		wp_register_ability( 'hvacb-email-design/list-enabled-design-brief', array_merge( $base, array(
			'label' => 'Get all selected transactional and promotional email design instructions',
			'description' => 'Large read-only overview of all enabled emails. For designing one email use get-design-package with its key instead; it is smaller and complete.',
			'execute_callback' => static function ( array $input = array() ): array { return self::design_brief(); },
		) ) );
		wp_register_ability( 'hvacb-email-design/get-editor-link', array_merge( $base, array(
			'label' => 'Resolve the MailerPress editor for a selected HVACB email',
			'description' => 'Read-only, returns the exact MailerPress campaign edit URL or readiness for a new draft.',
			'execute_callback' => static function ( array $input ): array {
				$key = (string) ( $input['key'] ?? '' );
				return array( 'success' => isset( self::definitions()[$key] ), 'editing' => self::link_for( $key ), 'no_data_changed' => true );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'key' => array( 'type' => 'string', 'maxLength' => 100 ) ),
				'required' => array( 'key' ), 'additionalProperties' => false ),
		) ) );
		wp_register_ability( 'hvacb-email-design/prepare-editor-draft', array_merge( $base, array(
			'label' => 'Open or safely create a MailerPress draft for a selected email',
			'description' => 'Creates only an isolated no-send draft for messages without a verified adapter; idempotent; never enables workflows.',
			'execute_callback' => static function ( array $input ): array {
				return true !== ( $input['confirm_prepare'] ?? false )
					? array( 'success' => false, 'error' => 'explicit_confirmation_required' )
					: self::prepare( (string) ( $input['key'] ?? '' ) );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'key' => array( 'type' => 'string', 'maxLength' => 100 ),
				'confirm_prepare' => array( 'type' => 'boolean' ) ),
				'required' => array( 'key', 'confirm_prepare' ), 'additionalProperties' => false ),
			'meta' => array_merge( $base['meta'], array( 'annotations' => array(
				'readonly' => false, 'destructive' => false, 'idempotent' => true ) ) ),
		) ) );
	}
}
