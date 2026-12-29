<?php
/**
 * Administrator-only M1 controls. Separate from the legacy all-checkbox settings form.
 * Never activates a workflow or sends an email. Uses MailerPress REST to create the draft.
 */
namespace HVACB\Notifications;

use HVACB\Core\TerminologyRegistry;
use HVACB\Storefront\Brand;

defined( 'ABSPATH' ) || exit;

final class EmailDesignAdmin {
	const CREATE = 'hvacb_email_design_create';
	const BIND = 'hvacb_email_design_bind';
	const APPROVE = 'hvacb_email_design_approve';
	const RESET = 'hvacb_email_design_reset';
	const PREVIEW = 'hvacb_email_design_preview';

	public static function register(): void {
		add_action( 'admin_post_' . self::CREATE, array( __CLASS__, 'create' ) );
		add_action( 'admin_post_' . self::BIND, array( __CLASS__, 'bind' ) );
		add_action( 'admin_post_' . self::APPROVE, array( __CLASS__, 'approve' ) );
		add_action( 'admin_post_' . self::RESET, array( __CLASS__, 'reset' ) );
		add_action( 'admin_post_' . self::PREVIEW, array( __CLASS__, 'preview' ) );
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
			array( 'page' => 'hvacb-marketing', 'tab' => 'transactional', 'design_notice' => $notice ),
			admin_url( 'admin.php' )
		) . '#hvacb-confirmed-design' );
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
					$make_text( 'Your [[HVACB:terminology.booking]] [[HVACB:booking.reference]] is confirmed.', '20px', '700' ),
					$make_text( 'Services: [[HVACB:booking.services]]', '16px' ),
					$make_text( 'Scheduled for: [[HVACB:booking.when]]', '16px' ),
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
		$state = EmailDesignBinding::state();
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
		$request->set_param( 'title', 'HVACB — booking.confirmed — editable draft' );
		$request->set_param( 'campaign_type', 'transactional' );
		$request->set_param( 'meta', array(
			'json' => self::starter_tree(),
			'emailConfig' => array(
				'campaignSubject' => '[[HVACB:terminology.booking]] confirmed: [[HVACB:booking.reference]]',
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
		if ( $id < 1 || ! EmailDesignBinding::set_draft( $id ) ) {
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
		self::home( EmailDesignBinding::set_draft( $id ) ? 'linked' : 'bind_failed' );
	}

	public static function approve(): void {
		self::guard( self::APPROVE );
		if ( '1' !== (string) ( $_POST['reviewed'] ?? '' ) ) { self::home( 'review_required' );
		}
		$state = EmailDesignBinding::state();
		$id = absint( $state['draft_campaign_id'] ?? 0 );
		$hash = sanitize_text_field( wp_unslash( $_POST['expected_hash'] ?? '' ) );
		$editor_hash = sanitize_text_field( wp_unslash( $_POST['expected_editor_hash'] ?? '' ) );
		self::home( EmailDesignBinding::approve( $id, $hash, $editor_hash ) ? 'approved' : 'approval_failed' );
	}

	public static function reset(): void {
		self::guard( self::RESET );
		self::home( EmailDesignBinding::use_standard() ? 'standard' : 'reset_failed' );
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
			$state = EmailDesignBinding::state();
			$draft = EmailDesignBinding::read_draft( absint( $state['draft_campaign_id'] ?? 0 ) );
			$mail = $draft ? EmailDesignBinding::render( $draft, EmailAuthoringContext::sample_facts() ) : null;
		} else {
			$mail = EmailDesignBinding::preview_approved();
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
		$state = EmailDesignBinding::state();
		$draft_id = absint( $state['draft_campaign_id'] ?? 0 );
		$draft = $draft_id ? EmailDesignBinding::read_draft( $draft_id ) : null;
		$approved = EmailDesignBinding::approved();
		$can_edit = self::authorized();
		$automatic = EmailDesignAutoApproval::enabled_for( EmailDesignBinding::KEY );
		$notices = array(
			'created' => 'Transactional draft created. Open the email designer, edit and save the design before approval.',
			'linked' => 'Transactional draft linked.',
			'approved' => 'The reviewed compiled design is now approved for booking confirmations.',
			'standard' => 'The standard native booking confirmation is active. Approved versions remain stored.',
			'mailerpress_missing' => 'The email designer is unavailable.',
			'create_failed' => 'The email designer could not create the transactional draft.',
			'bind_failed' => 'The campaign is not an editable email draft.',
			'review_required' => 'Review the exact sample before approval.',
			'approval_failed' => 'Approval refused: the draft or its compiled HTML changed, is invalid or is missing.',
			'reset_failed' => 'The standard-design selection could not be saved.',
		);
		$notice = sanitize_key( (string) ( $_GET['design_notice'] ?? '' ) );
		echo '<section id="hvacb-confirmed-design" class="hmes-panel" style="margin:18px 0;padding:22px">';
		echo '<h3>Booking confirmation — editable email design</h3>';
		echo '<p>Purpose: <code>booking.confirmed</code>. Only a validated immutable design replaces native copy. The email designer does not send it separately; calendar and WhatsApp extras remain part of HVACB delivery.</p>';
		if ( $automatic ) {
			$last = get_option( EmailConfirmedAutoApproval::STATUS, array() );
			$last = is_array( $last ) ? $last : array();
			echo '<p><strong>Automatic approval enabled:</strong> Save in the email designer. The engine checks the editor, compiled HTML, source fields and media, then publishes a valid immutable revision after a settling period. Invalid updates leave the existing approved design intact.</p>';
			if ( ! empty( $last['status'] ) ) { echo '<p><strong>Last review:</strong> ' . esc_html( (string) $last['status'] ) . '</p>';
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
				: 'Not yet compiled, or it contains unsafe/unresolved merge fields. Open the email designer and save a valid transactional design.</p>';
		} else {
			echo '<p><strong>Editable draft:</strong> none linked yet.</p>';
		}
		if ( ! $can_edit ) {
			echo '<p>Design creation and approval currently use the existing WordPress administrator and email campaign permissions.</p></section>';
			return;
		}
		self::form_open( self::CREATE );
		echo '<button type="submit" class="button">Create new email draft</button></form>';
		self::form_open( self::BIND );
		echo '<label>Or link an existing transactional draft ID: <input type="number" name="campaign_id" min="1" required></label> ';
		echo '<button class="button">Link draft</button></form>';
		if ( $draft && ! $automatic ) {
			self::form_open( self::APPROVE );
			echo '<input type="hidden" name="expected_hash" value="' . esc_attr( $draft['hash'] ) . '">';
			echo '<input type="hidden" name="expected_editor_hash" value="' . esc_attr( $draft['editor_hash'] ) . '">';
			echo '<p>Compiled HTML SHA-256: <code>' . esc_html( $draft['hash'] ) . '</code></p>';
			echo '<label><input type="checkbox" name="reviewed" value="1" required> I reviewed the compiled sample and authorize it for <code>booking.confirmed</code>.</label> ';
			echo '<button class="button button-primary">Approve this exact revision</button></form>';
		}
		if ( $approved && ! $automatic ) {
			self::form_open( self::RESET );
			echo '<button class="button">Revert to standard confirmation</button></form>';
		}
		echo '<p class="description">No email workflow, campaign batch, promotional list, customer data, notification switch or existing campaign is modified by these controls.</p>';
		echo '</section>';
	}
}
