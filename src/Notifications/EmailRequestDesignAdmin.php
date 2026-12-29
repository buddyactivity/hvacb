<?php
/**
 * Administrator-only Group 2 request-received controls; independent of M1. Separate from the legacy all-checkbox settings form.
 * Never activates a workflow or sends an email. Uses MailerPress REST to create the draft.
 */
namespace HVACB\Notifications;

use HVACB\Core\TerminologyRegistry;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

final class EmailRequestDesignAdmin {
	const CREATE = 'hvacb_email_request_create';
	const BIND = 'hvacb_email_request_bind';
	const APPROVE = 'hvacb_email_request_approve';
	const RESET = 'hvacb_email_request_reset';
	const RESTORE = 'hvacb_email_request_restore';
	const PREVIEW = 'hvacb_email_request_preview';

	/** Run AI/connector ability registration for REST as well as admin requests. */
	public static function register_connector_abilities(): void {
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ), 12 );
	}

	public static function register(): void {
		add_action( 'admin_post_' . self::CREATE, array( __CLASS__, 'create' ) );
		add_action( 'admin_post_' . self::BIND, array( __CLASS__, 'bind' ) );
		add_action( 'admin_post_' . self::APPROVE, array( __CLASS__, 'approve' ) );
		add_action( 'admin_post_' . self::RESET, array( __CLASS__, 'reset' ) );
		add_action( 'admin_post_' . self::RESTORE, array( __CLASS__, 'restore' ) );
		add_action( 'admin_post_' . self::PREVIEW, array( __CLASS__, 'preview' ) );
		// MailerPress is only the visual editor; the approval workflow lives in HVACB.
		add_action( 'admin_notices', array( __CLASS__, 'editor_review_notice' ) );

	}

	/** Link back to the owner-only approval panel; the draft editor never publishes. */
	public static function review_url(): string {
		return add_query_arg( array( 'page' => 'hvacb-marketing', 'tab' => 'transactional' ),
			admin_url( 'admin.php' ) ) . '#hvacb-request-design';
	}

	public static function editor_review_notice(): void {
		if ( ! self::authorized() ) { return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		$id = isset( $_GET['edit'] ) ? absint( wp_unslash( $_GET['edit'] ) ) : 0;
		if ( 'mailerpress/new' !== $page
			|| $id < 1 || $id !== (int) ( EmailRequestDesign::state()['draft_campaign_id'] ?? 0 ) ) { return;
		}
		if ( EmailDesignAutoApproval::enabled_for( EmailRequestDesign::KEY ) ) {
			echo '<div class="notice notice-info"><p><strong>HVACB automatic email quality check:</strong> '
				. 'Save your design here. After a brief settling period, the validated revision is published automatically '
				. 'without sending a test email. '
				. '<a href="' . esc_url( self::review_url() ) . '">View status in HVACB Email Studio</a>. '
				. 'Invalid edits cannot replace the last valid design.</p></div>';
		} else {
			echo '<div class="notice notice-info"><p><strong>HVACB Request received design:</strong> '
				. 'Save your work here in the email designer, then '
				. '<a href="' . esc_url( self::review_url() ) . '">return to HVACB Email Studio to review and approve</a>. '
				. 'Saving an email draft does not approve or send this transactional email.</p></div>';
		}
	}

	private static function authorized(): bool {
		// Existing administrator-only MailerPress permissions; no owner role changes in M1.
		return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
	}

	private static function guard( string $action ): void {
		if ( ! self::authorized() ) {
			wp_die( 'An administrator with email campaign access is required.', '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private static function home( string $notice ): void {
		wp_safe_redirect( add_query_arg(
			array( 'page' => 'hvacb-marketing', 'tab' => 'transactional', 'request_design_notice' => $notice ),
			admin_url( 'admin.php' )
		) . '#hvacb-request-design' );
		exit;
	}

	private static function node( string $type, array $attributes, array $data, array $children = array() ): array {
		return array(
			'type' => $type,
			'data' => $data,
			'attributes' => $attributes,
			'children' => $children,
			'clientId' => wp_generate_uuid4(),
		);
	}

	/** A small editable MailerPress block tree, not a sent campaign or workflow. */
	private static function starter_tree(): array {
		$brand = Brand::get();
		$color = (string) ( \HVACB\Marketing\CampaignBuilder::brand()['color'] ?? '#0B1B3A' );
		if ( ! preg_match( '/^#[0-9a-f]{6}$/i', $color ) ) { $color = '#0B1B3A';
		}
		$make_text = static function ( string $content, string $size, string $weight = '400' ): array {
			return self::node( 'text', array(
				'font-size' => $size, 'color' => '#111827', 'font-weight' => $weight,
				'font-family' => 'Arial, Helvetica, sans-serif', 'line-height' => '1.6',
				'padding-bottom' => '10px',
			), array( 'content' => $content ) );
		};
		$section = static function ( array $texts, string $background ): array {
			return self::node( 'section', array(
				'background-color' => $background, 'padding-top' => '24px',
				'padding-bottom' => '24px', 'padding-right' => '32px', 'padding-left' => '32px',
			), array( 'columnCount' => 1, 'size' => 'full' ), array(
				self::node( 'column', array( 'vertical-align' => 'top' ), array(), $texts ),
			) );
		};
		return array(
			'type' => 'page',
			'attributes' => array( 'width' => '600px', 'background-color' => '#f4f4f4' ),
			'children' => array(
				$section( array( $make_text( esc_html( (string) ( $brand['name'] ?? 'Business' ) ), '22px', '700' ) ), $color ),
				$section( array(
					$make_text( 'Hello [[HVACB:customer.name]],', '16px' ),
					$make_text( 'We received your [[HVACB:terminology.booking]] [[HVACB:booking.reference]].', '20px', '700' ),
					$make_text( 'Services: [[HVACB:booking.services]]', '16px' ),
					$make_text( 'Thank you. We will review your request and confirm it separately.', '16px' ),
					$make_text( 'If anything needs changing, please contact [[HVACB:business.name]].', '16px' ),
				), '#ffffff' ),
				$section( array( $make_text( '[[HVACB:business.name]]', '13px' ) ), '#f4f4f4' ),
			),
			'data' => array( 'lock' => true ),
			'clientId' => wp_generate_uuid4(),
			'current' => array(),
		);
	}

	/**
	 * Shared admin/AI creation path. Idempotent for the linked draft and does
	 * not change a published snapshot, activate workflows, or send messages.
	 */
	public static function create_draft(): array {
		if ( ! self::authorized() ) {
			return array( 'success' => false, 'error' => 'administrator_mailerpress_permission_required' );
		}
		if ( ! class_exists( '\MailerPress\Api\Campaigns' ) ) {
			return array( 'success' => false, 'error' => 'mailerpress_missing' );
		}
		$state = EmailRequestDesign::state();
		$existing = absint( $state['draft_campaign_id'] ?? 0 );
		if ( $existing ) {
			global $wpdb;
			$table = $wpdb->prefix . 'mailerpress_campaigns';
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT campaign_id, campaign_type, status FROM {$table} WHERE campaign_id = %d", $existing
			), ARRAY_A );
			if ( is_array( $row ) && 'transactional' === ( $row['campaign_type'] ?? '' ) && 'draft' === ( $row['status'] ?? '' ) ) {
				return array( 'success' => true, 'campaign_id' => $existing, 'already_exists' => true, 'no_email_sent' => true );
			}
			// An existing link is not silently replaced by an unrelated campaign.
			return array( 'success' => false, 'error' => 'linked_draft_not_editable' );
		}
		$request = new \WP_REST_Request( 'POST', '/mailerpress/v1/campaigns' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'title', 'HVACB — booking.request_received — editable draft' );
		$request->set_param( 'campaign_type', 'transactional' );
		$request->set_param( 'meta', array(
			'json' => self::starter_tree(),
			'emailConfig' => array(
				'campaignSubject' => 'We received your [[HVACB:terminology.booking]] [[HVACB:booking.reference]]',
				'email_type' => 'html',
			),
		) );
		$response = rest_do_request( $request );
		if ( is_wp_error( $response ) ) {
			return array( 'success' => false, 'error' => $response->get_error_code() );
		}
		if ( $response->is_error() ) {
			$data = $response->get_data();
			return array( 'success' => false, 'error' => (string) ( is_array( $data ) ? ( $data['code'] ?? 'create_failed' ) : 'create_failed' ) );
		}
		$id = (int) $response->get_data();
		if ( $id < 1 || ! EmailRequestDesign::set_draft( $id ) ) {
			return array( 'success' => false, 'error' => 'bind_failed', 'campaign_id' => $id );
		}
		return array( 'success' => true, 'campaign_id' => $id, 'already_exists' => false, 'no_email_sent' => true );
	}

	public static function create(): void {
		self::guard( self::CREATE );
		$result = self::create_draft();
		self::home( ! empty( $result['success'] ) ? ( ! empty( $result['already_exists'] ) ? 'linked' : 'created' ) : (string) ( $result['error'] ?? 'create_failed' ) );
	}

	public static function bind(): void {
		self::guard( self::BIND );
		$id = absint( wp_unslash( $_POST['campaign_id'] ?? 0 ) );
		self::home( EmailRequestDesign::set_draft( $id ) ? 'linked' : 'bind_failed' );
	}

	public static function approve(): void {
		self::guard( self::APPROVE );
		if ( '1' !== (string) ( $_POST['reviewed'] ?? '' ) ) { self::home( 'review_required' );
		}
		$state = EmailRequestDesign::state();
		$id = absint( $state['draft_campaign_id'] ?? 0 );
		$hash = sanitize_text_field( wp_unslash( $_POST['expected_hash'] ?? '' ) );
		$editor_hash = sanitize_text_field( wp_unslash( $_POST['expected_editor_hash'] ?? '' ) );
		self::home( EmailRequestDesign::approve( $id, $hash, $editor_hash ) ? 'approved' : 'approval_failed' );
	}

	public static function reset(): void {
		self::guard( self::RESET );
		self::home( EmailRequestDesign::use_standard() ? 'standard' : 'reset_failed' );
	}

	public static function restore(): void {
		self::guard( self::RESTORE );
		if ( '1' !== (string) ( $_POST['reviewed'] ?? '' ) ) { self::home( 'review_required' );
		}
		$hash = sanitize_text_field( wp_unslash( $_POST['revision_hash'] ?? '' ) );
		self::home( EmailRequestDesign::restore_revision( $hash ) ? 'restored' : 'restore_failed' );
	}

	private static function preview_url( string $which ): string {
		return wp_nonce_url( add_query_arg( array(
			'action' => self::PREVIEW, 'which' => $which,
		), admin_url( 'admin-post.php' ) ), self::PREVIEW );
	}

	public static function preview(): void {
		self::guard( self::PREVIEW );
		$which = sanitize_key( (string) ( $_GET['which'] ?? '' ) );
		if ( 'draft' === $which ) {
			$state = EmailRequestDesign::state();
			$draft = EmailRequestDesign::read_draft( absint( $state['draft_campaign_id'] ?? 0 ) );
			$mail = $draft ? EmailRequestDesign::render( $draft, EmailAuthoringContext::sample_facts() ) : null;
		} else {
			$mail = EmailRequestDesign::preview_approved();
		}
		if ( ! $mail ) { wp_die( 'No valid compiled design is ready to preview.', '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=UTF-8' );
		$html = (string) $mail['html'];
		$ribbon = '<div role="note" style="padding:16px;background:#142744;color:#fff;text-align:center;font:700 14px Arial,sans-serif">SAMPLE PREVIEW ONLY — no real customer data, no email sent</div>';
		$html = preg_match( '/<body\b[^>]*>/i', $html )
			? (string) preg_replace( '/(<body\b[^>]*>)/i', '$1' . $ribbon, $html, 1 )
			: $ribbon . $html;
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- provider-sanitized, immutable HTML + escaped fictional facts.
		exit;
	}

	private static function form_open( string $action ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:12px 0">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
	}

	public static function render(): void {
		$state = EmailRequestDesign::state();
		$draft_id = absint( $state['draft_campaign_id'] ?? 0 );
		$draft = $draft_id ? EmailRequestDesign::read_draft( $draft_id ) : null;
		$diagnostics = $draft_id ? EmailRequestDesign::draft_diagnostics( $draft_id ) : array( 'ready' => false, 'issues' => array() );
		$approved = EmailRequestDesign::approved();
		$can_edit = self::authorized();
		$notices = array(
			'created' => 'Transactional draft created. Open the email designer, edit and save the design before approval.',
			'linked' => 'Transactional draft linked.',
			'approved' => 'The reviewed compiled design is now approved for request acknowledgments.',
			'standard' => 'The standard request-received email is active. Previous approved revisions remain stored.',
			'mailerpress_missing' => 'The email designer is unavailable.',
			'create_failed' => 'The email designer could not create the transactional draft.',
			'bind_failed' => 'The campaign is not an editable email draft.',
			'review_required' => 'Review the exact sample before approval.',
			'approval_failed' => 'Approval refused: the draft or its compiled HTML changed, is invalid or is missing.',
			'restored' => 'Previously approved request-received design restored.',
			'restore_failed' => 'That approved revision is missing or invalid.',
			'reset_failed' => 'The standard-design selection could not be saved.',
		);
		$notice = sanitize_key( (string) ( $_GET['request_design_notice'] ?? '' ) );
		echo '<section id="hvacb-request-design" class="hmes-panel" style="margin:18px 0;padding:22px">';
		echo '<h3>Request received — editable email design</h3>';
		$automatic = EmailDesignAutoApproval::enabled_for( EmailRequestDesign::KEY );
		echo '<p>Purpose: <code>booking.request_received</code>. A request has been received, not a confirmed visit or paid order. Only a validated immutable snapshot changes its content; HVACB still sends exactly one native event email.</p>';
		if ( $automatic ) {
			$last = get_option( EmailDesignAutoApproval::STATUS, array() );
			$last = is_array( $last ) ? $last : array();
			echo '<p><strong>Automatic approval engine:</strong> enabled for this supported transactional design. '
				. 'After an email-designer save, a 2-minute quiet period and an automatic source/content/image/link audit, '
				. 'the engine publishes a valid immutable revision. No owner click is required and no extra email is sent. '
				. 'Invalid revisions retain the prior approved version or native fallback.</p>';
			if ( ! empty( $last['status'] ) ) { echo '<p><strong>Last engine result:</strong> '
				. esc_html( (string) $last['status'] ) . ' — '
				. esc_html( (string) ( $last['checked_at_utc'] ?? '' ) ) . ' UTC</p>';
			}
		}
		if ( isset( $notices[ $notice ] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $notices[ $notice ] ) . '</p></div>';
		}
		if ( $approved ) {
			echo '<p><strong>Delivery design:</strong> approved design snapshot from campaign #' . (int) $approved['campaign_id'] . ' (<code>' . esc_html( substr( (string) $approved['hash'], 0, 12 ) ) . '</code>). ';
			echo '<a target="_blank" rel="noopener" href="' . esc_url( self::preview_url( 'approved' ) ) . '">Preview approved sample</a></p>';
		} else {
			echo '<p><strong>Delivery design:</strong> native HVACB standard (or an older incompatible design is safely ignored).</p>';
		}
		if ( $draft_id ) {
			$editor_url = add_query_arg( array( 'page' => 'mailerpress/new', 'edit' => $draft_id ), admin_url( 'admin.php' ) );
			echo '<p><strong>Editable draft:</strong> Email campaign #' . (int) $draft_id . '. ';
			if ( $can_edit ) { echo '<a href="' . esc_url( $editor_url ) . '">Open in email designer</a>. ';
			}
			echo $draft
				? '<a target="_blank" rel="noopener" href="' . esc_url( self::preview_url( 'draft' ) ) . '">Preview current compiled draft</a></p>'
				: 'Draft saved, but approval is blocked until the checks below pass.</p>';
		} else {
			echo '<p><strong>Editable draft:</strong> none linked yet.</p>';
		}
		if ( $draft_id && ! $draft ) {
			echo '<div class="notice notice-warning inline"><p><strong>Why approval is unavailable:</strong></p><ul>';
			foreach ( (array) ( $diagnostics['issues'] ?? array() ) as $issue ) {
				echo '<li>' . esc_html( (string) $issue ) . '</li>';
			}
			echo '</ul><p>Correct the design in the email designer, save it, then return here. Existing live emails are unaffected.</p></div>';
		}
		if ( $draft_id ) {
			echo '<p><a class="button button-secondary" href="' . esc_url( self::review_url() )
				. '">Refresh Email Studio approval status</a></p>';
		}
		if ( ! $can_edit ) {
			echo '<p>Design creation and approval currently use the existing WordPress administrator and email campaign permissions.</p></section>';
			return;
		}
		self::form_open( self::CREATE );
		echo '<button type="submit" class="button">Open or create email draft</button></form>';
		// No template ID field: the owner works from this event's Create/Open action.
		if ( $draft && ! $automatic ) {
			self::form_open( self::APPROVE );
			echo '<input type="hidden" name="expected_hash" value="' . esc_attr( $draft['hash'] ) . '">';
			echo '<input type="hidden" name="expected_editor_hash" value="' . esc_attr( $draft['editor_hash'] ) . '">';
			echo '<p>Compiled HTML SHA-256: <code>' . esc_html( $draft['hash'] ) . '</code></p>';
			echo '<label><input type="checkbox" name="reviewed" value="1" required> I reviewed the compiled sample and authorize it for <code>booking.request_received</code>.</label> ';
			echo '<button class="button button-primary">Approve this exact revision</button></form>';
		}
		if ( $approved ) {
			self::form_open( self::RESET );
			echo '<button class="button">Revert to standard request-received email</button></form>';
		}
		foreach ( array_reverse( EmailRequestDesign::revisions() ) as $revision ) {
			if ( ! empty( $revision['current'] ) ) { continue;
			}
			self::form_open( self::RESTORE );
			echo '<input type="hidden" name="revision_hash" value="' . esc_attr( $revision['hash'] ) . '">';
			echo '<label><input type="checkbox" name="reviewed" value="1" required> Restore approved version '
				. '<code>' . esc_html( substr( $revision['hash'], 0, 12 ) ) . '</code>'
				. ' (' . esc_html( (string) $revision['approved_at'] ) . ')</label> ';
			echo '<button class="button">Restore this version</button></form>';
		}
		echo '<p class="description">No email workflow, customer record, promotion, payment or native notification switch is modified by these controls.</p>';
		echo '</section>';
	}
	/** Authorized connector actions for both ChatGPT and Claude. */
	public static function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}
		$base = array(
			'category' => 'hvacb-email-design',
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
			},
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
					'sub_group_label' => 'HVACB Email Design' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => false, 'destructive' => false, 'idempotent' => false ),
			),
		);
		wp_register_ability( 'hvacb-email-design/request-create-draft', array_merge( $base, array(
			'label' => 'Create or reopen the editable request-received MailerPress draft',
			'description' => 'Admin only; automatically binds one draft, never approves or sends.',
			'execute_callback' => static function ( array $input = array() ): array {
				return self::create_draft();
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
		) ) );
		wp_register_ability( 'hvacb-email-design/request-check-draft', array_merge( $base, array(
			'label' => 'Review current request-received design with fictional booking data',
			'description' => 'Read-only exact compiled/editor hashes and synthetic subject; never sends.',
			'execute_callback' => static function ( array $input = array() ): array {
				$state = EmailRequestDesign::state();
				$id = absint( $state['draft_campaign_id'] ?? 0 );
				$draft = EmailRequestDesign::read_draft( $id );
				$diagnostics = EmailRequestDesign::draft_diagnostics( $id );
				$mail = $draft ? EmailRequestDesign::render( $draft, EmailAuthoringContext::sample_facts() ) : null;
				return array( 'success' => true, 'ready' => (bool) $mail, 'campaign_id' => $id,
					'compiled_hash' => (string) ( $draft['hash'] ?? '' ),
					'editor_hash' => (string) ( $draft['editor_hash'] ?? '' ),
					'subject_preview' => (string) ( $mail['subject'] ?? '' ),
					'issues' => (array) ( $diagnostics['issues'] ?? array() ),
					'review_url' => self::review_url(), 'no_data_changed' => true );
			},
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
		) ) );
		wp_register_ability( 'hvacb-email-design/request-approve-draft', array_merge( $base, array(
			'label' => 'Approve exact compiled request-received MailerPress revision',
			'description' => 'Requires admin + explicit owner confirmation and matching editor/compiled hashes. No emails sent.',
			'execute_callback' => static function ( array $input ): array {
				if ( true !== ( $input['confirm_approval'] ?? false ) ) {
					return array( 'success' => false, 'approved' => false, 'error' => 'explicit_approval_required' );
				}
				$ok = EmailRequestDesign::approve( absint( $input['campaign_id'] ?? 0 ),
					(string) ( $input['compiled_hash'] ?? '' ), (string) ( $input['editor_hash'] ?? '' ) );
				return array( 'success' => $ok, 'approved' => $ok,
					'error' => $ok ? '' : 'revision_changed_or_unavailable', 'no_email_sent' => true );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'campaign_id' => array( 'type' => 'integer', 'minimum' => 1 ),
				'compiled_hash' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
				'editor_hash' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
				'confirm_approval' => array( 'type' => 'boolean' ),
			), 'required' => array( 'campaign_id', 'compiled_hash', 'editor_hash', 'confirm_approval' ),
				'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
		) ) );
		wp_register_ability( 'hvacb-email-design/request-revert-to-standard', array_merge( $base, array(
			'label' => 'Revert request-received design without deleting approved revisions',
			'description' => 'Explicit confirmation; clears only the current request-received design pointer.',
			'execute_callback' => static function ( array $input ): array {
				if ( true !== ( $input['confirm_revert'] ?? false ) ) {
					return array( 'success' => false, 'error' => 'explicit_revert_required' );
				}
				$ok = EmailRequestDesign::use_standard();
				return array( 'success' => $ok, 'no_email_sent' => true );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'confirm_revert' => array( 'type' => 'boolean' ) ),
				'required' => array( 'confirm_revert' ), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
		) ) );		wp_register_ability( 'hvacb-email-design/request-restore-revision', array_merge( $base, array(
			'label' => 'Restore prior approved request-received email design',
			'description' => 'Admin-only, explicit confirmation and exact existing approved hash; no email send.',
			'execute_callback' => static function ( array $input ): array {
				if ( true !== ( $input['confirm_restore'] ?? false ) ) {
					return array( 'success' => false, 'error' => 'explicit_restore_required' );
				}
				$ok = EmailRequestDesign::restore_revision( (string) ( $input['approved_hash'] ?? '' ) );
				return array( 'success' => $ok, 'no_email_sent' => true,
					'error' => $ok ? '' : 'not_a_valid_previous_approved_revision' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'approved_hash' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
				'confirm_restore' => array( 'type' => 'boolean' ),
			), 'required' => array( 'approved_hash', 'confirm_restore' ), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
		) ) );
		wp_register_ability( 'hvacb-release-qa/email-group2-smoke', array(
			'label' => 'Verify request-received email design boundaries without sending',
			'description' => 'Admin-only read-only WordPress assertions on M1 isolation, six request fields, unsafe claims, native fallback and notification contract.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array {
				$native = array( 'subject' => 'NATIVE-QA', 'html' => '<html><body>Native QA</body></html>' );
				$sampleSubject = 'We received your [[HVACB:terminology.booking]] [[HVACB:booking.reference]]';
				$sampleHtml = '<html><body>Hello [[HVACB:customer.name]], we received your request [[HVACB:booking.reference]].</body></html>';
				$contract = EmailDefinitionDiscovery::context( EmailRequestDesign::KEY );
				$approvedM1 = EmailDesignBinding::approved();
				$approvedRequest = EmailRequestDesign::approved();
				$checks = array(
					'six_safely_scoped_fields' => count( EmailRequestDesign::fields() ) === 6,
					'sample_request_valid' => ! EmailRequestDesign::validate( $sampleSubject, $sampleHtml ),
					'mailerpress_css_double_closing_braces_allowed' => ! EmailRequestDesign::validate(
						$sampleSubject, str_replace( '</body>', '<style>.qa-one{color:red}.qa-two{display:block}}</style></body>', $sampleHtml ) ),
					'actual_mustache_merge_tag_still_rejected' => (bool) EmailRequestDesign::validate(
						$sampleSubject, str_replace( '</body>', '<p>{{contact.email}}</p></body>', $sampleHtml ) ),
					'unsupported_payment_field_rejected' => (bool) EmailRequestDesign::validate(
						$sampleSubject, $sampleHtml . '[[HVACB:booking.paid]]' ),
					'false_confirmation_claim_rejected' => (bool) EmailRequestDesign::validate(
						$sampleSubject, $sampleHtml . ' confirmed' ),
					'false_payment_claim_rejected' => (bool) EmailRequestDesign::validate(
						$sampleSubject, $sampleHtml . ' paid' ),
					'no_received_claim_rejected' => (bool) EmailRequestDesign::validate(
						'We got your reference [[HVACB:booking.reference]]',
						'<html><body>Hello [[HVACB:customer.name]].</body></html>' ),
					'm1_approved_kept_or_validly_standard' => ! EmailDesignBinding::state()
						|| ! empty( $approvedM1 ),
					'separate_design_option' => EmailDesignBinding::STATE_OPTION !== EmailRequestDesign::STATE_OPTION,
					'request_stable_key_and_semantics' => is_array( $contract )
						&& ( $contract['key'] ?? '' ) === EmailRequestDesign::KEY
						&& count( (array) ( $contract['fields'] ?? array() ) ) === 6,
					'unrelated_booking_confirmed_untouched' => $native === EmailRequestDesign::filter_booking(
						$native, 'confirmed', array(), array() ),
					'no_request_approval_uses_native_fallback' => $approvedRequest
						? true : ( $native === EmailRequestDesign::filter_booking(
							$native, 'request_received', array(), array() ) ),
				);
				$failed = array_keys( array_filter( $checks, static fn( bool $v ): bool => ! $v ) );
				return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
					'failed_checks' => $failed, 'no_data_changed' => true, 'no_mail_sent' => true );
			},
			'permission_callback' => static function (): bool {
				return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
			},
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => array(
				'show_in_rest' => true,
				'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-release-qa',
					'sub_group_label' => 'HVACB Release QA' ),
				'mcp' => array( 'public' => false, 'type' => 'tool' ),
				'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		) );

	}

}
