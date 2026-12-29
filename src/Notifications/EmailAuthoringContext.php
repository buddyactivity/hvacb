<?php
/**
 * M1: provider-neutral, read-only authoring contract for one native booking email.
 * No customer queries, outbound mail, campaign creation or settings writes.
 */
namespace HVACB\Notifications;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;
use HVACB\Core\TerminologyRegistry;
use HVACB\Marketing\CampaignBuilder;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

final class EmailAuthoringContext {
	const KEY = 'booking.confirmed';
	const GRAMMAR = '[[HVACB:field.name]]';
	const VERSION = 1;

	/** Only these event facts can be interpolated. Values are plain text, never markup. */
	public static function fields(): array {
		return array(
			'customer.name'       => 'Recipient name from the eligible booking',
			'booking.reference'   => 'Public booking reference, not an internal numeric id',
			'booking.services'    => 'Confirmed service line descriptions',
			'booking.when'        => 'Scheduled date and time in the configured site timezone; may be blank',
			'booking.where'       => 'Service location, which may be the customer address',
			'booking.staff'       => 'Confirmed technician or staff name only; may be blank',
			'business.name'       => 'Current business display name',
			'business.phone'      => 'Current business contact phone',
			'terminology.booking' => 'Current owner-resolved noun for booking/service request',
			'terminology.service' => 'Current owner-resolved noun for service',
			'terminology.staff'   => 'Current owner-resolved noun for technician/staff',
		);
	}

	/** Never include stored booking/customer records in the authoring brief. */
	public static function contract(): array {
		$config = BusinessConfiguration::get();
		$industry = sanitize_key( (string) ( $config['industry'] ?? BusinessContext::type() ) );
		$brand = CampaignBuilder::brand();
		$labels = array();
		foreach ( array( 'booking', 'service', 'staff', 'customer', 'plan' ) as $key ) {
			$labels[ $key ] = array(
				'singular' => (string) TerminologyRegistry::singular( $key ),
				'plural'   => (string) TerminologyRegistry::plural( $key ),
			);
		}
		$fields = array();
		foreach ( self::fields() as $name => $meaning ) {
			$fields[] = array( 'key' => $name, 'token' => '[[HVACB:' . $name . ']]', 'type' => 'plain_text', 'meaning' => $meaning );
		}
		return array(
			'version'         => self::VERSION,
			'key'             => self::KEY,
			'purpose'         => 'A service request or appointment is confirmed. Do not imply a visit has happened or a payment has settled.',
			'industry'        => $industry,
			'industry_label'  => (string) ( BusinessConfiguration::industries()[ $industry ] ?? $industry ),
			'labels'          => $labels,
			'brand'           => array_intersect_key( $brand, array_flip( array( 'name', 'logo', 'color', 'phone', 'address' ) ) ),
			'fields'          => $fields,
			'grammar'         => self::GRAMMAR,
			'authoring_rules' => array(
				'Write natural, complete sentences appropriate to the configured industry and event.',
				'The booking is confirmed; neither payment nor service completion may be inferred.',
				'Use the listed exact HVACB field tokens in text nodes only, never in HTML attributes, CSS or URLs.',
				'Do not add MailerPress contact tags, unsubscribe links, tracking pixels, conditional blocks or marketing calls to action.',
				'Use only explicitly approved customer facts. Blank schedule, location or staff facts must not become promises.',
				'All fields are escaped as plain text at send time. No customer data is sent to AI by this operation.',
			),
			'editor'          => 'MailerPress compiled HTML; HVACB approval snapshot controls delivery',
			'publication'     => 'Explicit administrator approval; drafts never alter native email sending',
			'sample_only'     => true,
		);
	}

	/** The *same* fact resolution is used for fictional preview and real sending. */
	public static function values( array $facts ): array {
		$brand = Brand::get();
		return array(
			'customer.name'       => (string) ( $facts['name'] ?? '' ),
			'booking.reference'   => (string) ( $facts['reference'] ?? '' ),
			'booking.services'    => (string) ( $facts['services'] ?? '' ),
			'booking.when'        => (string) ( $facts['when'] ?? '' ),
			'booking.where'       => (string) ( $facts['where'] ?? '' ),
			'booking.staff'       => (string) ( $facts['staff'] ?? '' ),
			'business.name'       => (string) ( $brand['name'] ?? '' ),
			'business.phone'      => (string) ( $brand['phone'] ?? '' ),
			'terminology.booking' => (string) TerminologyRegistry::singular( 'booking' ),
			'terminology.service' => (string) TerminologyRegistry::singular( 'service' ),
			'terminology.staff'   => (string) TerminologyRegistry::singular( 'staff' ),
		);
	}

	/** Preview data is always synthetic and is never a customer/database lookup. */
	public static function sample_facts(): array {
		$facts = EmailCatalogue::sample_facts();
		$facts['staff'] = 'Sample ' . TerminologyRegistry::singular( 'staff' );
		if ( empty( $facts['where'] ) ) { $facts['where'] = 'Example Street, Sample City';
		}
		return $facts;
	}


	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_ability' ) );
	}

	public static function register_category(): void {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category( 'hvacb-email-design', array(
				'label' => 'HVACB Transactional Email Authoring',
				'description' => 'Safe, provider-neutral event/industry/field briefs without customer data.',
			) );
		}
	}

	public static function register_ability(): void {
		wp_register_ability( 'hvacb-email-design/get-authoring-context', array(
			'label' => 'Get industry-aware HVACB booking confirmation authoring context',
			'description' => 'booking.confirmed only. For any other email, or as the starting point for every design, call get-design-package instead. No PII.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input = array() ): array {
				if ( isset( $input['key'] ) && self::KEY !== $input['key'] ) {
					return array( 'success' => false, 'error' => 'Only booking.confirmed is supported by M1.' );
				}
				return array( 'success' => true, 'context' => self::contract(), 'no_data_changed' => true );
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'hvacb_manage_campaigns' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'key' => array( 'type' => 'string', 'enum' => array( self::KEY ) ),
			), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ),
				'context' => array( 'type' => 'object', 'additionalProperties' => true ),
				'no_data_changed' => array( 'type' => 'boolean' ),
				'error' => array( 'type' => 'string' ),
			), 'additionalProperties' => true ),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		) );

		wp_register_ability( 'hvacb-email-design/validate-draft', array(
			'label' => 'Validate transactional email HTML (any email key)',
			'description' => 'Pass the email key to check the design against that email\'s own rules (fields, links, HTML safety, no marketing tokens). Without a key it checks booking.confirmed. Does not send or save. For design quality advice use review-design.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input ): array {
				$vkey = sanitize_text_field( (string) ( $input['key'] ?? '' ) );
				$vsub = (string) ( $input['subject'] ?? '' );
				$vhtml = (string) ( $input['html'] ?? '' );
				if ( '' === $vkey || EmailDesignBinding::KEY === $vkey ) {
					$errors = EmailDesignBinding::validate( $vsub, $vhtml );
				} elseif ( EmailRequestDesign::KEY === $vkey || EmailEnquiryDesign::KEY === $vkey ) {
					$errors = EmailRequestDesign::validate( $vsub, $vhtml );
				} elseif ( EmailNativeNonFinancialDesign::supports( $vkey ) ) {
					$errors = EmailNativeNonFinancialDesign::validate( $vkey, $vsub, $vhtml );
				} else {
					return array( 'success' => false, 'error' => 'unknown_key' );
				}
				return array( 'success' => true, 'key' => $vkey ?: EmailDesignBinding::KEY, 'valid' => empty( $errors ), 'errors' => $errors, 'no_data_changed' => true );
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'hvacb_manage_campaigns' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'key' => array( 'type' => 'string', 'maxLength' => 100 ),
				'subject' => array( 'type' => 'string', 'maxLength' => 300 ),
				'html' => array( 'type' => 'string', 'maxLength' => 524288 ),
			), 'required' => array( 'subject', 'html' ), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ),
				'valid' => array( 'type' => 'boolean' ),
				'errors' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'no_data_changed' => array( 'type' => 'boolean' ),
			), 'additionalProperties' => true ),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		) );

		wp_register_ability( 'hvacb-email-design/create-draft', array(
			'label' => 'Create or retrieve the editable MailerPress booking confirmation draft',
			'description' => 'Administrator-only, idempotent: create one native transactional MailerPress draft linked to booking.confirmed; does not approve, publish, create a workflow or send.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input = array() ): array {
				return EmailDesignAdmin::create_draft();
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ),
				'campaign_id' => array( 'type' => 'integer' ),
				'already_exists' => array( 'type' => 'boolean' ),
				'no_email_sent' => array( 'type' => 'boolean' ),
				'error' => array( 'type' => 'string' ),
			), 'additionalProperties' => true ),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
			),
		) );

		wp_register_ability( 'hvacb-email-design/check-draft', array(
			'label' => 'Verify HVACB booking confirmation draft with fictional facts',
			'description' => 'Read-only coherence check for the linked MailerPress editable draft and saved HTML; renders only artificial sample values, never sends or approves.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input = array() ): array {
				$state = EmailDesignBinding::state();
				$id = absint( $state['draft_campaign_id'] ?? 0 );
				if ( $id < 1 ) { return array( 'success' => false, 'ready' => false, 'error' => 'no_linked_draft' );
				}
				$draft = EmailDesignBinding::read_draft( $id );
				if ( ! $draft ) { return array( 'success' => true, 'ready' => false, 'campaign_id' => $id,
					'error' => 'draft_missing_or_editor_compiled_html_mismatch', 'no_data_changed' => true );
				}
				$mail = EmailDesignBinding::render( $draft, self::sample_facts() );
				if ( ! $mail ) { return array( 'success' => true, 'ready' => false, 'campaign_id' => $id,
					'error' => 'synthetic_render_failed', 'no_data_changed' => true );
				}
				$unresolved = false !== strpos( $mail['subject'] . $mail['html'], '[[HVACB:' );
				$fake_native = array( 'subject' => 'NATIVE-SAMPLE', 'html' => '<html><body>UNMODIFIED SAMPLE</body></html>' );
				$synthetic = self::sample_facts();
				// With an approved design, replacement is expected. True fallback must
				// instead be tested when a required event fact cannot be resolved.
				$missing = $synthetic;
				unset( $missing['name'] );
				$fallback_ok = $fake_native === EmailDesignBinding::filter_booking(
					$fake_native, 'confirmed', array( 'id' => 0, 'is_test' => 1 ), $missing
				);
				$approved_mail = EmailDesignBinding::filter_booking(
					$fake_native, 'confirmed', array( 'id' => 0, 'is_test' => 1 ), $synthetic
				);
				$is_approved = (bool) EmailDesignBinding::approved();
				$adapter_selected = $is_approved
					? is_array( $approved_mail ) && 'NATIVE-SAMPLE' !== ( $approved_mail['subject'] ?? '' )
						&& $mail['subject'] === ( $approved_mail['subject'] ?? '' )
					: $fake_native === $approved_mail;
				$unrelated_ok = $fake_native === EmailDesignBinding::filter_booking(
					$fake_native, 'cancelled', array( 'id' => 0, 'is_test' => 1 ), $synthetic
				);
				$unsafe = $synthetic;
				$unsafe['name'] = 'Sample <img src=x onerror=alert(1)> & Co';
				$escaped_mail = EmailDesignBinding::filter_booking(
					$fake_native, 'confirmed', array( 'id' => 0, 'is_test' => 1 ), $unsafe
				);
				$escapes_customer_html = ! $is_approved || (
					is_array( $escaped_mail )
					&& false !== strpos( (string) ( $escaped_mail['html'] ?? '' ), '&lt;img src=x onerror=alert(1)&gt;' )
					&& false === strpos( (string) ( $escaped_mail['html'] ?? '' ), '<img src=x onerror=alert(1)>' )
				);
				// Fictitious booking ID never resolves to a customer. This bypasses BookingMail::send
				// deliberately; it cannot claim a notice, call wp_mail, or record an event.
				$fake_booking = array(
					'id' => PHP_INT_MAX, 'booking_id' => 'PREVIEW-001',
					'customer_name' => 'Sample Customer', 'currency' => 'INR',
					'total_minor' => 0, 'staff_id' => 0, 'service_location' => 'business',
					'starts_at_utc' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ),
					'ends_at_utc' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS + HOUR_IN_SECONDS ),
					'is_test' => 1,
				);
				global $wp_filter;
				$before_callbacks = isset( $wp_filter['phpmailer_init'] ) ? (array) $wp_filter['phpmailer_init']->callbacks : array();
				$test_booking = $fake_booking;
				$test_booking['customer_email'] = 'sample-synthetic@example.org';
				$test_booking['status'] = 'success';
				// "is_test" blocks the native sender before notice claims or wp_mail.
				$test_booking_blocked = false === BookingMail::send( 'confirmed', $test_booking );
				$with_extras = BookingMailExtras::filter( $mail, 'confirmed', $fake_booking );
				$calendar_ok = is_array( $with_extras ) && false !== strpos( (string) ( $with_extras['html'] ?? '' ), 'Add to Google Calendar' );
				$whatsapp_expected = \HVACB\Booking\WhatsAppShare::enabled();
				$whatsapp_ok = is_array( $with_extras ) && false !== strpos( (string) ( $with_extras['html'] ?? '' ), 'Send your booking details on WhatsApp' );
				$after_callbacks = isset( $wp_filter['phpmailer_init'] ) ? (array) $wp_filter['phpmailer_init']->callbacks : array();
				$new_ics_hooks = array();
				foreach ( $after_callbacks as $priority => $registered ) {
					foreach ( $registered as $uid => $data ) {
						if ( ! isset( $before_callbacks[ $priority ][ $uid ] ) && is_callable( $data['function'] ?? null ) ) {
							$new_ics_hooks[] = $data['function'];
						}
					}
				}
				$attachment_valid = false;
				if ( 1 === count( $new_ics_hooks ) ) {
					$mailer_double = new class {
						public $attachments = array();
						public function addStringAttachment( $text, $filename, $encoding = '', $type = '' ) {
							$this->attachments[] = array( 'text' => $text, 'filename' => $filename, 'type' => $type );
							return true;
						}
					};
					try {
						call_user_func( $new_ics_hooks[0], $mailer_double );
						$attachment = $mailer_double->attachments[0] ?? array();
						$attachment_valid = 1 === count( $mailer_double->attachments )
							&& 'booking.ics' === ( $attachment['filename'] ?? '' )
							&& false !== strpos( (string) ( $attachment['type'] ?? '' ), 'text/calendar' )
							&& false !== strpos( (string) ( $attachment['text'] ?? '' ), 'BEGIN:VCALENDAR' )
							&& false !== strpos( (string) ( $attachment['text'] ?? '' ), 'END:VCALENDAR' );
					} catch ( \Throwable $e ) {
						$attachment_valid = false;
					}
				}
				return array(
					'success' => true, 'ready' => ! $unresolved, 'campaign_id' => $id,
					'compiled_hash' => $draft['hash'], 'editor_hash' => $draft['editor_hash'],
					'sample_subject' => $mail['subject'],
					'sample_html' => $mail['html'],
					'placeholder_unresolved' => $unresolved,
					'approved' => $is_approved,
					'approved_adapter_selected' => $adapter_selected,
					'native_fallback_ok' => $fallback_ok,
					'customer_html_escaped' => $escapes_customer_html,
					'unrelated_notice_untouched' => $unrelated_ok,
					'test_booking_blocked_before_send' => $test_booking_blocked,
					'calendar_link_added' => $calendar_ok,
					'whatsapp_feature_enabled' => $whatsapp_expected,
					'whatsapp_link_added' => $whatsapp_ok,
					'ics_callback_attaches_calendar' => $attachment_valid,
					'no_email_sent' => true, 'no_data_changed' => true,
				);
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'hvacb_manage_campaigns' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ),
				'ready' => array( 'type' => 'boolean' ),
				'campaign_id' => array( 'type' => 'integer' ),
				'compiled_hash' => array( 'type' => 'string' ),
				'editor_hash' => array( 'type' => 'string' ),
				'sample_subject' => array( 'type' => 'string' ),
				'sample_html' => array( 'type' => 'string' ),
				'placeholder_unresolved' => array( 'type' => 'boolean' ),
				'approved' => array( 'type' => 'boolean' ),
				'approved_adapter_selected' => array( 'type' => 'boolean' ),
				'native_fallback_ok' => array( 'type' => 'boolean' ),
				'customer_html_escaped' => array( 'type' => 'boolean' ),
				'ics_callback_attaches_calendar' => array( 'type' => 'boolean' ),
				'unrelated_notice_untouched' => array( 'type' => 'boolean' ),
				'test_booking_blocked_before_send' => array( 'type' => 'boolean' ),
				'calendar_link_added' => array( 'type' => 'boolean' ),
				'whatsapp_feature_enabled' => array( 'type' => 'boolean' ),
				'whatsapp_link_added' => array( 'type' => 'boolean' ),
				'no_email_sent' => array( 'type' => 'boolean' ),
				'no_data_changed' => array( 'type' => 'boolean' ),
				'error' => array( 'type' => 'string' ),
			), 'additionalProperties' => true ),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		) );

		wp_register_ability( 'hvacb-email-design/approve-draft', array(
			'label' => 'Approve one exact HVACB booking confirmation design revision',
			'description' => 'Explicit administrator-authorized publication of the reviewed immutable booking.confirmed snapshot; does not send, schedule or activate any MailerPress workflow.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input ): array {
				$id = absint( $input['campaign_id'] ?? 0 );
				$hash = (string) ( $input['compiled_hash'] ?? '' );
				$editor_hash = (string) ( $input['editor_hash'] ?? '' );
				if ( true !== ( $input['confirm_approval'] ?? false ) ) {
					return array( 'success' => false, 'approved' => false, 'error' => 'explicit_approval_required' );
				}
				$ok = EmailDesignBinding::approve( $id, $hash, $editor_hash );
				return array( 'success' => $ok, 'approved' => $ok,
					'campaign_id' => $id, 'no_email_sent_by_action' => true,
					'error' => $ok ? '' : 'revision_changed_or_unavailable' );
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
			},
			'input_schema' => array(
				'type' => 'object',
				'properties' => array(
					'campaign_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					'compiled_hash' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
					'editor_hash' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
					'confirm_approval' => array( 'type' => 'boolean' ),
				),
				'required' => array( 'campaign_id', 'compiled_hash', 'editor_hash', 'confirm_approval' ),
				'additionalProperties' => false,
			),
			'output_schema' => array(
				'type' => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'approved' => array( 'type' => 'boolean' ),
					'campaign_id' => array( 'type' => 'integer' ),
					'no_email_sent_by_action' => array( 'type' => 'boolean' ),
					'error' => array( 'type' => 'string' ),
				), 'additionalProperties' => true,
			),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
			),
		) );

		wp_register_ability( 'hvacb-email-design/revert-to-standard', array(
			'label' => 'Revert booking confirmation to the standard HVACB design',
			'description' => 'Administrator-confirmed rollback of the approved design pointer only. Immutable history and MailerPress drafts remain intact.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input ): array {
				if ( true !== ( $input['confirm_revert'] ?? false ) ) {
					return array( 'success' => false, 'reverted' => false, 'error' => 'explicit_revert_confirmation_required' );
				}
				$ok = EmailDesignBinding::use_standard();
				return array( 'success' => $ok, 'reverted' => $ok, 'no_email_sent_by_action' => true );
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'confirm_revert' => array( 'type' => 'boolean' ),
			), 'required' => array( 'confirm_revert' ), 'additionalProperties' => false ),
			'output_schema' => array(
				'type' => 'object', 'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'reverted' => array( 'type' => 'boolean' ),
					'no_email_sent_by_action' => array( 'type' => 'boolean' ),
					'error' => array( 'type' => 'string' ),
				), 'additionalProperties' => true,
			),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => true ),
			),
		) );

		// The two abilities below are developer QA (a real test send and a rollback-only regression).
		if ( ! \HVACB\QA\DevTools::enabled() ) { return;
		}

		wp_register_ability( 'hvacb-email-design/send-controlled-test', array(
			'label' => 'Send one approved HVACB confirmation to a controlled test inbox',
			'description' => 'Administrator-only, explicit consent and one-shot deduplication per recipient and approved revision. Sends fictional booking email and calendar attachment through the native wp_mail transport. Does not create a booking or MailerPress batch.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input ): array {
				return EmailDesignTestSend::send( $input );
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
			},
			'input_schema' => array(
				'type' => 'object',
				'properties' => array(
					'recipient_email' => array( 'type' => 'string', 'minLength' => 5, 'maxLength' => 254 ),
					'confirm_send' => array( 'type' => 'string', 'enum' => array( 'SEND ONE SYNTHETIC HVACB CONFIRMATION' ) ),
				),
				'required' => array( 'recipient_email', 'confirm_send' ),
				'additionalProperties' => false,
			),
			'output_schema' => array(
				'type' => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'already_attempted' => array( 'type' => 'boolean' ),
					'wp_mail_accepted' => array( 'type' => 'boolean' ),
					'approved_hash' => array( 'type' => 'string' ),
					'recipient' => array( 'type' => 'string' ),
					'synthetic_only' => array( 'type' => 'boolean' ),
					'booking_created' => array( 'type' => 'boolean' ),
					'mailerpress_batch_created' => array( 'type' => 'boolean' ),
					'subject' => array( 'type' => 'string' ),
					'error_code' => array( 'type' => 'string' ),
					'transport_delivery_not_inbox_verified' => array( 'type' => 'boolean' ),
					'error' => array( 'type' => 'string' ),
				), 'additionalProperties' => true,
			),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
			),
		) );

		wp_register_ability( 'hvacb-email-design/run-native-regression', array(
			'label' => 'Run isolated synthetic HVACB booking email retry and duplicate checks',
			'description' => 'Administrator-only native confirmed-event sender regression in an InnoDB transaction: inject wp_mail failure then success, repeat event to verify notice-log claim dedup, capture approved template, rollback item fixture. No external email, booking, order, CRM or marketing triggers.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input ): array {
				return EmailDesignNativeRegression::run( $input );
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
			},
			'input_schema' => array(
				'type' => 'object',
				'properties' => array(
					'confirm_isolated_test' => array( 'type' => 'boolean' ),
					'database_backed' => array( 'type' => 'boolean' ),
				),
				'required' => array( 'confirm_isolated_test' ),
				'additionalProperties' => false,
			),
			'output_schema' => array(
				'type' => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'error' => array( 'type' => 'string' ),
					'detail' => array( 'type' => 'string' ),
					'native_listener_found' => array( 'type' => 'boolean' ),
					'email_interceptor_active' => array( 'type' => 'boolean' ),
					'failure_claim_released' => array( 'type' => 'boolean' ),
					'retry_injected_success' => array( 'type' => 'boolean' ),
					'success_claim_retained' => array( 'type' => 'boolean' ),
					'duplicate_notification_suppressed' => array( 'type' => 'boolean' ),
					'owner_disabled_confirmation_blocked' => array( 'type' => 'boolean' ),
					'test_booking_guard_blocked' => array( 'type' => 'boolean' ),
					'approved_subject_used' => array( 'type' => 'boolean' ),
					'approved_body_fields_escaped' => array( 'type' => 'boolean' ),
					'calendar_link_preserved' => array( 'type' => 'boolean' ),
					'fixture_cleanup_verified' => array( 'type' => 'boolean' ),
					'database_backed_fixture_used' => array( 'type' => 'boolean' ),
					'booking_row_readback_verified' => array( 'type' => 'boolean' ),
					'wp_mail_invocations_captured' => array( 'type' => 'integer' ),
					'no_external_mail_attempted' => array( 'type' => 'boolean' ),
				), 'additionalProperties' => true,
			),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design', 'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
			),
		) );
	}
}
