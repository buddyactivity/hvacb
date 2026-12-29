<?php
/**
 * M1 booking.confirmed: immutable, site-owned approved MailerPress HTML.
 * MailerPress remains the visual editor; HVACB alone renders and sends.
 */
namespace HVACB\Notifications;

use HVACB\Core\BusinessConfiguration;
use HVACB\Core\BusinessContext;

defined( 'ABSPATH' ) || exit;

final class EmailDesignBinding {
	const KEY = 'booking.confirmed';
	const STATE_OPTION = 'hvacb_email_design_binding_v1';
	const SNAP_PREFIX = 'hvacb_email_design_approved_v1_';
	const MAX_HTML_BYTES = 524288;

	/** Only one event is supported in M1. Never read/send from a mutable campaign at runtime. */
	public static function register(): void {
		add_filter( 'hvacb_booking_email', array( __CLASS__, 'filter_booking' ), 100, 4 );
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
		return hash( 'sha256', self::industry() . "\0" . $subject . "\0" . $html );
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
		if ( preg_match( '/\{\{|\}\}|%%MP_|%[A-Za-z_][A-Za-z_0-9.]*%|data-merge-tag/i', $subject . $html ) ) {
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
			$allow = EmailAuthoringContext::fields();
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

	/** Validate the on-disk immutable record and its active pointer. */
	public static function approved(): ?array {
		$state = self::state();
		$hash = (string) ( $state['approved_hash'] ?? '' );
		$option = (string) ( $state['approved_option'] ?? '' );
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) || self::SNAP_PREFIX . $hash !== $option ) {
			return null;
		}
		$snapshot = get_option( $option, null );
		if ( ! is_array( $snapshot ) || self::KEY !== ( $snapshot['key'] ?? '' ) ||
			$hash !== ( $snapshot['hash'] ?? '' ) || $hash !== self::fingerprint( (string) ( $snapshot['subject'] ?? '' ), (string) ( $snapshot['html'] ?? '' ) ) ||
			self::industry() !== ( $snapshot['industry'] ?? '' ) ) {
			return null;
		}
		return empty( self::validate( (string) $snapshot['subject'], (string) $snapshot['html'] ) ) ? $snapshot : null;
	}

	/** Replace content of the existing native mail array. Never queue an independent send. */
	public static function filter_booking( $mail, $kind = '', $booking = array(), $vars = array() ) {
		if ( 'confirmed' !== $kind || ! is_array( $mail ) || ! is_array( $vars ) ) { return $mail;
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
		if ( self::validate( $subject, $html ) || ! self::editor_matches_html( $editor, $html ) ) { return null;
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
		if ( $id < 1 ) { return false;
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

	/** Publish an immutable copy after an explicit administrator preview/approval. */
	public static function approve( int $id, string $expected_hash, string $expected_editor_hash ): bool {
		$state = self::state();
		if ( $id < 1 || (int) ( $state['draft_campaign_id'] ?? 0 ) !== $id ||
			( ! preg_match( '/^[a-f0-9]{64}$/D', $expected_hash ) || ! preg_match( '/^[a-f0-9]{64}$/D', $expected_editor_hash ) ) ) { return false;
		}
		$draft = self::read_draft( $id );
		if ( ! $draft || ! hash_equals( $expected_hash, $draft['hash'] ) || ! hash_equals( $expected_editor_hash, $draft['editor_hash'] ) ) { return false;
		}
		$hash = $draft['hash'];
		$option = self::SNAP_PREFIX . $hash;
		$snapshot = array(
			'version' => 1,
			'key' => self::KEY,
			'industry' => self::industry(),
			'campaign_id' => $id,
			'editor_hash' => $draft['editor_hash'],
			'subject' => $draft['subject'],
			'html' => $draft['html'],
			'hash' => $hash,
			'approved_at' => current_time( 'mysql', true ),
			'approved_by' => get_current_user_id(),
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
		$state['approved_hash'] = $hash;
		$state['approved_option'] = $option;
		$state['approved_at'] = $snapshot['approved_at'];
		$state['approved_by'] = get_current_user_id();
		return self::save_state( $state );
	}

	/** Site-owner-delegated, key-scoped automatic approval. Same immutable hash gate as manual approval. */
	public static function auto_publish( int $id, string $expected_hash, string $expected_editor_hash ): bool {
		if ( ! EmailDesignAutoApproval::enabled_for( self::KEY ) ) { return false;
		}
		return self::approve( $id, $expected_hash, $expected_editor_hash );
	}

	/** Reset only the binding pointer, keeping both the editable draft and old approved options. */
	public static function use_standard(): bool {
		$state = self::state();
		unset( $state['approved_hash'], $state['approved_option'], $state['approved_at'], $state['approved_by'] );
		return self::save_state( $state );
	}

	/** Preview an approved design with fake values; no real bookings are opened. */
	public static function preview_approved(): ?array {
		$snapshot = self::approved();
		return $snapshot ? self::render( $snapshot, EmailAuthoringContext::sample_facts() ) : null;
	}
}
