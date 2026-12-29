<?php
/**
 * M2 booking.request_received: separate immutable approved MailerPress HTML; never claims confirmation.
 * MailerPress remains the visual editor; HVACB alone renders and sends.
 */
namespace HVACB\Notifications;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class EmailRequestDesign {
	const KEY = 'booking.request_received';
	const STATE_OPTION = 'hvacb_email_design_binding_v2';
	const SNAP_PREFIX = 'hvacb_email_design_approved_v2_';
	const MAX_HTML_BYTES = 524288;

	/** Only the reviewed request-received event is supported in M2. Never read/send from a mutable campaign at runtime. */
	public static function register(): void {
		add_filter( 'hvacb_booking_email', array( __CLASS__, 'filter_booking' ), 105, 4 );
	}

	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? (array) ( $state[ self::KEY ] ?? array() ) : array();
	}

	private static function all_states(): array {
		$all = get_option( self::STATE_OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	private static function save_state( array $state ): bool {
		$all = self::all_states();
		$all[ self::KEY ] = $state;
		$result = update_option( self::STATE_OPTION, $all, false );
		return $result || self::state() === $state;
	}

	private static function industry(): string {
		$config = BusinessConfiguration::get();
		return sanitize_key( (string) ( $config['industry'] ?? BusinessContext::type() ) );
	}

	private static function fingerprint( string $subject, string $html ): string {
		return hash( 'sha256', self::KEY . "\0" . self::industry() . "\0" . $subject . "\0" . $html );
	}

	/** Only approved, trustworthy request-received fields. No money or confirmed time. */
	public static function fields(): array {
		return array(
			'customer.name' => 'Name of the requesting customer',
			'booking.reference' => 'Reference of the unconfirmed request',
			'booking.services' => 'Requested services (may be absent)',
			'business.name' => 'Business name',
			'business.phone' => 'Business contact number',
			'terminology.booking' => 'Current owner-resolved booking noun',
		);
	}

	/** Validate a compiled *transactional* HTML document, not the editor block JSON. */
	public static function validate( string $subject, string $html ): array {
		$errors = array();
		if ( '' === trim( $subject ) || strlen( $subject ) > 200 || preg_match( '/[\r\n]/', $subject ) ) {
			$errors[] = 'Subject must be a single line of at most 200 bytes.';
		}
		if ( '' === trim( $html ) || strlen( $html ) > self::MAX_HTML_BYTES || ! preg_match( '/<body\b/i', $html ) || ! preg_match( '/<\/body>/i', $html ) ) {
			$errors[] = 'A complete compiled HTML email is required (maximum 512 KiB).';
		}
		if ( preg_match( '/\{\{|%%MP_|%[A-Za-z_][A-Za-z_0-9.]*%|data-merge-tag/i', $subject . $html ) ) {
			$errors[] = 'Marketing, tracking or conditional merge tokens are not permitted.';
		}
		if ( preg_match( '/<\s*(script|iframe|form|object|embed|video|audio)\b|\bon[a-z]+\s*=|javascript\s*:/i', $html ) ) {
			$errors[] = 'Active/interactive HTML and script handlers are not permitted.';
		}
		if ( preg_match( '/<[^>]*\[\[HVACB:/s', $html ) ) {
			$errors[] = 'Dynamic fields cannot appear inside HTML tags or attributes.';
		}
		if ( preg_match_all( '/<style\b[^>]*>(.*?)<\/style>/is', $html, $style_blocks ) ) {
			foreach ( $style_blocks[1] as $style ) {
				if ( false !== strpos( $style, '[[HVACB:' ) ) {
					$errors[] = 'Dynamic fields cannot appear in stylesheets.';
					break;
				}
			}
		}
		$combined = $subject . "\n" . $html;
		if ( preg_match_all( '/\[\[HVACB:([^\]]*)\]\]/', $combined, $tags ) ) {
			$allow = self::fields();
			foreach ( $tags[1] as $key ) {
				if ( ! isset( $allow[ $key ] ) ) {
					$errors[] = 'Unknown or unsafe HVACB field: ' . substr( $key, 0, 80 );
				}
			}
		}
		if ( false !== strpos( $combined, '[[HVACB:' ) ) {
			$remainder = preg_replace( '/\[\[HVACB:[^\]]*\]\]/', '', $combined );
			if ( false !== strpos( (string) $remainder, '[[HVACB:' ) ) {
				$errors[] = 'Incomplete HVACB dynamic field.';
			}
		}
		if ( false === strpos( $combined, '[[HVACB:booking.reference]]' ) || false === strpos( $combined, '[[HVACB:customer.name]]' ) ) {
			$errors[] = 'The design must include both booking.reference and customer.name.';
		}
		// Request received is neither an appointment confirmation nor payment receipt.
		$plain = (string) wp_strip_all_tags( $subject . "\n" . $html );
		if ( ! preg_match( '/\\breceiv(?:e|ed|ing)\\b/i', $plain ) ) {
			$errors[] = 'This email must state that the request was received.';
		}
		if ( preg_match( '/\\b(?:confirmed|completed|paid|refunded|charged)\\b|\\bpayment\\s+received\\b/i', $plain ) ) {
			$errors[] = 'A request acknowledgment must not claim confirmation, completion or payment.';
		}
		return array_values( array_unique( $errors ) );
	}

	/**
	 * Substitute only plain text in document text nodes.
	 * Return null on an incomplete event rather than send a misleading message.
	 */
	public static function render( array $snapshot, array $vars ): ?array {
		if ( ! empty( self::validate( (string) ( $snapshot['subject'] ?? '' ), (string) ( $snapshot['html'] ?? '' ) ) ) ) {
			return null;
		}
		$values = EmailAuthoringContext::values( $vars );
		$subject = (string) $snapshot['subject'];
		$html = (string) $snapshot['html'];
		$used = array();
		preg_match_all( '/\[\[HVACB:([a-z.]+)\]\]/', $subject . "\n" . $html, $found );
		foreach ( $found[1] as $key ) {
			$used[ $key ] = true;
			if ( ! array_key_exists( $key, $values ) || '' === trim( (string) $values[ $key ] ) ) {
				return null; // no made-up technician, time, address or other event fact
			}
		}
		$replace_text = static function ( array $match ) use ( $values ): string {
			return esc_html( (string) $values[ $match[1] ] );
		};
		$replace_subject = static function ( array $match ) use ( $values ): string {
			return trim( wp_strip_all_tags( (string) $values[ $match[1] ] ) );
		};
		$subject = preg_replace_callback( '/\[\[HVACB:([a-z.]+)\]\]/', $replace_subject, $subject );
		$html = preg_replace_callback( '/\[\[HVACB:([a-z.]+)\]\]/', $replace_text, $html );
		if ( ! is_string( $subject ) || ! is_string( $html ) || preg_match( '/[\r\n]/', $subject ) ) {
			return null;
		}
		return array( 'subject' => $subject, 'html' => $html );
	}

	/**
	 * Detect an editor/HTML mismatch instead of trusting MailerPress "ready".
	 * Every visible leaf text/heading/button in the editor must be present in
	 * the compiled HTML; blocks with dynamic placeholders are compared literally.
	 * This check is intentionally conservative for M1.
	 */
	private static function editor_matches_html( array $node, string $html ): bool {
		$visible = wp_strip_all_tags( html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$visible = trim( (string) preg_replace( '/\s+/u', ' ', $visible ) );
		$scan = static function ( array $block ) use ( &$scan, $visible ): bool {
			$type = (string) ( $block['type'] ?? '' );
			if ( in_array( $type, array( 'text', 'heading', 'button' ), true ) ) {
				$copy = (string) ( $block['data']['content'] ?? '' );
				$copy = wp_strip_all_tags( html_entity_decode( $copy, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				$copy = trim( (string) preg_replace( '/\s+/u', ' ', $copy ) );
				if ( '' !== $copy && false === strpos( $visible, $copy ) ) { return false;
				}
			}
			foreach ( (array) ( $block['children'] ?? array() ) as $child ) {
				if ( is_array( $child ) && ! $scan( $child ) ) { return false;
				}
			}
			return true;
		};
		return $scan( $node );
	}

	/**
	 * Every visual-editor button must have its own working, absolute link in
	 * compiled HTML. A plain, unclickable "Click here" label is not a CTA.
	 * This is separate from editor-text coherence and does not mutate a draft.
	 */
	private static function button_link_errors( array $editor, string $html ): array {
		$buttons = array();
		$walk = static function ( array $block ) use ( &$walk, &$buttons ): void {
			if ( 'button' === (string) ( $block['type'] ?? '' ) ) {
				$caption = trim( (string) wp_strip_all_tags(
					html_entity_decode( (string) ( $block['data']['content'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
				) );
				if ( '' !== $caption ) { $buttons[] = $caption;
				}
			}
			foreach ( (array) ( $block['children'] ?? array() ) as $child ) {
				if ( is_array( $child ) ) { $walk( $child );
				}
			}
		};
		$walk( $editor );
		if ( ! $buttons ) { return array();
		}
		$working = array();
		if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$url = trim( html_entity_decode( (string) $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( ! preg_match( '~^(?:https?://|mailto:|tel:)~i', $url ) ) { continue;
				}
				$caption = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags(
					html_entity_decode( (string) $match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' )
				) ) );
				$working[] = $caption;
			}
		}
		$errors = array();
		foreach ( $buttons as $button ) {
			$found = false;
			foreach ( $working as $caption ) {
				if ( '' !== $caption && str_contains( $caption, $button ) ) { $found = true; break; }
			}
			if ( ! $found ) {
				$errors[] = 'Button "' . mb_substr( $button, 0, 90 )
					. '" has no working clickable link. Add an absolute URL in the email designer, or remove the button.';
			}
		}
		return array_values( array_unique( $errors ) );
	}

	/**
	 * Explain why a current MailerPress visual draft cannot yet be approved.
	 * Uses only the editor's own content and its compiled HTML; no customer PII.
	 */
	public static function draft_diagnostics( int $id ): array {
		if ( $id < 1 ) { return array( 'ready' => false, 'issues' => array( 'No request-received email draft is linked.' ) );
		}
		global $wpdb;
		$table = $wpdb->prefix . 'mailerpress_campaigns';
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT campaign_id, status, subject, campaign_type, content_html FROM {$table} WHERE campaign_id=%d LIMIT 1", $id
		), ARRAY_A );
		if ( ! is_array( $row ) || 'transactional' !== (string) ( $row['campaign_type'] ?? '' )
			|| 'draft' !== (string) ( $row['status'] ?? '' ) ) {
			return array( 'ready' => false, 'issues' => array( 'Linked email campaign is not an editable transactional draft.' ) );
		}
		$editor = json_decode( (string) ( $row['content_html'] ?? '' ), true );
		if ( ! is_array( $editor ) || ! $editor ) {
			return array( 'ready' => false, 'issues' => array( 'The email designer content is missing.' ) );
		}
		$html = get_option( 'mailerpress_batch_' . $id . '_html', '' );
		if ( ! is_string( $html ) || '' === trim( $html ) ) {
			return array( 'ready' => false, 'issues' => array( 'Compiled HTML is missing. Open the visual editor and save the design.' ) );
		}
		$issues = self::validate( (string) ( $row['subject'] ?? '' ), $html );
		if ( ! self::editor_matches_html( $editor, $html ) ) {
			$issues[] = 'The editor text differs from the compiled HTML. Save the design again in the email designer.';
		}
		$issues = array_merge( $issues, self::button_link_errors( $editor, $html ) );
		$issues = array_values( array_unique( $issues ) );
		return array( 'ready' => ! $issues, 'issues' => $issues );
	}

	/** Validate the on-disk immutable record and its active pointer. */
	public static function approved(): ?array {
		$state = self::state();
		$hash = (string) ( $state['approved_hash'] ?? '' );
		$option = (string) ( $state['approved_option'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) || self::SNAP_PREFIX . $hash !== $option ) {
			return null;
		}
		$snapshot = get_option( $option, null );
		if ( ! is_array( $snapshot ) || 2 !== (int) ( $snapshot['version'] ?? 0 ) || self::KEY !== ( $snapshot['key'] ?? '' ) ||
			$hash !== ( $snapshot['hash'] ?? '' ) || $hash !== self::fingerprint( (string) ( $snapshot['subject'] ?? '' ), (string) ( $snapshot['html'] ?? '' ) ) ||
			self::industry() !== ( $snapshot['industry'] ?? '' ) ) {
			return null;
		}
		return empty( self::validate( (string) $snapshot['subject'], (string) $snapshot['html'] ) ) ? $snapshot : null;
	}

	/** Replace content of the existing native mail array. Never queue an independent send. */
	public static function filter_booking( $mail, $kind = '', $booking = array(), $vars = array() ) {
		if ( 'request_received' !== $kind || ! is_array( $mail ) || ! is_array( $vars ) ) { return $mail;
		}
		try {
			$snapshot = self::approved();
			if ( ! $snapshot ) { return $mail;
			}
			$rendered = self::render( $snapshot, $vars );
			if ( ! $rendered ) { return $mail;
			}
			$mail['subject'] = $rendered['subject'];
			$mail['html'] = $rendered['html'];
		} catch ( \Throwable $e ) {
			return $mail; // a design failure must not prevent a legitimate confirmation
		}
		return $mail;
	}

	/**
	 * Provider-compatible read of a transactional draft. Does not touch MailerPress vendor files.
	 * An editor tree and the separate compiled HTML must both exist.
	 */
	public static function read_draft( int $id ): ?array {
		if ( $id < 1 ) { return null;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'mailerpress_campaigns';
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT campaign_id, name, status, subject, campaign_type, content_html FROM {$table} WHERE campaign_id = %d LIMIT 1", $id
		), ARRAY_A );
		if ( ! is_array( $row ) || 'transactional' !== ( $row['campaign_type'] ?? '' ) || 'draft' !== ( $row['status'] ?? '' ) ) { return null;
		}
		$editor = json_decode( (string) ( $row['content_html'] ?? '' ), true );
		if ( ! is_array( $editor ) || ! $editor ) { return null;
		}
		$html = get_option( 'mailerpress_batch_' . $id . '_html', '' );
		if ( ! is_string( $html ) || '' === trim( $html ) ) { return null;
		}
		$subject = (string) ( $row['subject'] ?? '' );
		if ( self::validate( $subject, $html )
			|| ! self::editor_matches_html( $editor, $html )
			|| self::button_link_errors( $editor, $html ) ) { return null;
		}
		return array(
			'campaign_id' => $id,
			'name' => (string) ( $row['name'] ?? '' ),
			'subject' => $subject,
			'html' => $html,
			'editor_hash' => hash( 'sha256', (string) $row['content_html'] ),
			'hash' => self::fingerprint( $subject, $html ),
		);
	}

	public static function set_draft( int $id ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) { return false;
		}
		if ( $id < 1 || $id === (int) ( EmailDesignBinding::state()['draft_campaign_id'] ?? 0 ) ) { return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'mailerpress_campaigns';
		$campaign = $wpdb->get_row( $wpdb->prepare(
			"SELECT campaign_id, campaign_type, status, content_html FROM {$table} WHERE campaign_id = %d LIMIT 1", $id
		), ARRAY_A );
		if ( ! is_array( $campaign ) || 'transactional' !== ( $campaign['campaign_type'] ?? '' ) ||
			'draft' !== ( $campaign['status'] ?? '' ) ) { return false;
		}
		$tree = json_decode( (string) ( $campaign['content_html'] ?? '' ), true );
		if ( ! is_array( $tree ) || ! $tree ) { return false; // compiled HTML is not required until approval
		}
		$state = self::state();
		$state['draft_campaign_id'] = $id;
		return self::save_state( $state );
	}

	/** Legacy owner review remains available but is no longer required by an enabled engine. */
	public static function approve( int $id, string $expected_hash, string $expected_editor_hash ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) { return false;
		}
		return self::publish_verified( $id, $expected_hash, $expected_editor_hash, get_current_user_id(), 'owner' );
	}

	/** Internal CRON/QA engine: authorized only by a site-level key-scoped policy. */
	public static function auto_publish( int $id, string $expected_hash, string $expected_editor_hash ): bool {
		if ( ! EmailDesignAutoApproval::enabled_for( self::KEY ) ) { return false;
		}
		return self::publish_verified( $id, $expected_hash, $expected_editor_hash, 0, 'validated_engine_v1' );
	}

	/** Immutable publish implementation shared by owner and constrained engine paths. */
	private static function publish_verified( int $id, string $expected_hash, string $expected_editor_hash,
		int $approved_by, string $approved_via ): bool {
		$state = self::state();
		if ( $id < 1 || (int) ( $state['draft_campaign_id'] ?? 0 ) !== $id ||
			( ! preg_match( '/^[a-f0-9]{64}$/D', $expected_hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected_editor_hash ) ) ) { return false;
		}
		$draft = self::read_draft( $id );
		if ( ! $draft || ! hash_equals( $expected_hash, $draft['hash'] ) || ! hash_equals( $expected_editor_hash, $draft['editor_hash'] ) ) { return false;
		}
		// Read twice to fail closed if editor/compiled revision changes mid-approval.
		$repeat = self::read_draft( $id );
		if ( ! $repeat || ! hash_equals( $draft['hash'], $repeat['hash'] )
			|| ! hash_equals( $draft['editor_hash'], $repeat['editor_hash'] ) ) { return false;
		}
		$hash = $draft['hash'];
		$option = self::SNAP_PREFIX . $hash;
		$snapshot = array(
			'version' => 2,
			'key' => self::KEY,
			'industry' => self::industry(),
			'campaign_id' => $id,
			'editor_hash' => $draft['editor_hash'],
			'subject' => $draft['subject'],
			'html' => $draft['html'],
			'hash' => $hash,
			'approved_at' => current_time( 'mysql', true ),
			'approved_by' => $approved_by,
			'approved_via' => $approved_via,
		);
		// add_option never overwrites an existing approved version.
		if ( ! add_option( $option, $snapshot, '', false ) ) {
			$existing = get_option( $option, null );
			if ( ! is_array( $existing ) || ! hash_equals( $hash, (string) ( $existing['hash'] ?? '' ) ) ) { return false;
			}
		}
		$verified = get_option( $option, null );
		if ( ! is_array( $verified ) || $hash !== self::fingerprint( (string) ( $verified['subject'] ?? '' ), (string) ( $verified['html'] ?? '' ) ) ) { return false;
		}
		// Keep a bounded history of immutable snapshots; drafts never enter history.
		$history = (array) ( $state['approved_history'] ?? array() );
		$prior = (string) ( $state['approved_hash'] ?? '' );
		if ( preg_match( '/^[a-f0-9]{64}$/D', $prior ) ) { $history[] = $prior;
		}
		$history[] = $hash;
		$history = array_values( array_unique( array_filter( $history, static function ( $v ) {
			return is_string( $v ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $v );
		} ) ) );
		$state['approved_history'] = array_slice( $history, -50 );
		$state['approved_hash'] = $hash;
		$state['approved_option'] = $option;
		$state['approved_at'] = $snapshot['approved_at'];
		$state['approved_by'] = $approved_by;
		$state['approved_via'] = $approved_via;
		return self::save_state( $state );
	}

	/** Reset only the binding pointer, keeping both the editable draft and old approved options. */
	public static function use_standard(): bool {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' ) ) { return false;
		}
		$state = self::state();
		unset( $state['approved_hash'], $state['approved_option'], $state['approved_at'], $state['approved_by'] );
		return self::save_state( $state );
	}

	/** List previously approved snapshots, not mutable MailerPress drafts. */
	public static function revisions(): array {
		$state = self::state();
		$hashes = (array) ( $state['approved_history'] ?? array() );
		$current = (string) ( $state['approved_hash'] ?? '' );
		if ( preg_match( '/^[a-f0-9]{64}$/D', $current ) ) { $hashes[] = $current;
		}
		$hashes = array_values( array_unique( $hashes ) );
		$out = array();
		foreach ( array_slice( $hashes, -50 ) as $hash ) {
			if ( ! is_string( $hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) { continue;
			}
			$snapshot = get_option( self::SNAP_PREFIX . $hash, null );
			if ( ! is_array( $snapshot ) || self::KEY !== ( $snapshot['key'] ?? '' )
				|| 2 !== (int) ( $snapshot['version'] ?? 0 ) || self::industry() !== ( $snapshot['industry'] ?? '' )
				|| $hash !== ( $snapshot['hash'] ?? '' )
				|| $hash !== self::fingerprint( (string) ( $snapshot['subject'] ?? '' ), (string) ( $snapshot['html'] ?? '' ) )
				|| self::validate( (string) $snapshot['subject'], (string) $snapshot['html'] ) ) { continue;
			}
			$out[] = array( 'hash' => $hash, 'campaign_id' => (int) ( $snapshot['campaign_id'] ?? 0 ),
				'approved_at' => (string) ( $snapshot['approved_at'] ?? '' ), 'current' => $hash === $current );
		}
		return $out;
	}

	/** Restore only an actually approved, intact, site-scoped revision. */
	public static function restore_revision( string $hash ): bool {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'mailerpress_manage_campaigns' )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) { return false;
		}
		$valid = false;
		foreach ( self::revisions() as $version ) {
			if ( $hash === (string) $version['hash'] ) { $valid = true; break; }
		}
		if ( ! $valid ) { return false;
		}
		$snapshot = get_option( self::SNAP_PREFIX . $hash, null );
		if ( ! is_array( $snapshot ) ) { return false;
		}
		$state = self::state();
		$state['approved_hash'] = $hash;
		$state['approved_option'] = self::SNAP_PREFIX . $hash;
		$state['approved_at'] = (string) ( $snapshot['approved_at'] ?? '' );
		$state['approved_by'] = (int) ( $snapshot['approved_by'] ?? 0 );
		return self::save_state( $state );
	}

	/** Preview an approved design with fake values; no real bookings are opened. */
	public static function preview_approved(): ?array {
		$snapshot = self::approved();
		return $snapshot ? self::render( $snapshot, EmailAuthoringContext::sample_facts() ) : null;
	}
}
