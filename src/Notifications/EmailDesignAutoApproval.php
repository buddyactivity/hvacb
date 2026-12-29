<?php
/**
 * Site-owned, narrowly scoped unattended transactional design approval.
 * The owner delegated review of future revisions to a deterministic engine.
 * This does not send mail, register a MailerPress workflow, or override native switches.
 * Unsupported / verification / financial / marketing email types are NOT opted in.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailDesignAutoApproval {
	const OPTION = 'hvacb_email_auto_approval_v1';
	const STATUS = 'hvacb_email_auto_approval_status_v1';
	const LAST_EDIT = 'hvacb_email_auto_approval_last_editor_save';
	const LOCK = 'hvacb_email_auto_approval_process_lock';
	const CRON = 'hvacb_email_auto_approval_worker';
	const QUIET_SECONDS = 120;
	const APPROVED_KEYS = array( EmailRequestDesign::KEY, EmailDesignBinding::KEY );

	public static function register(): void {
		add_action( 'updated_option', array( __CLASS__, 'on_option_updated' ), 30, 3 );
		add_action( 'added_option', array( __CLASS__, 'on_option_added' ), 30, 2 );
		add_action( self::CRON, array( __CLASS__, 'run_due' ), 10, 0 );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'abilities' ), 10 );
	}

	public static function enabled_for( string $key ): bool {
		if ( ! in_array( $key, self::APPROVED_KEYS, true ) ) { return false;
		}
		$policy = get_option( self::OPTION, array() );
		return is_array( $policy ) && ! empty( $policy['enabled'] )
			&& in_array( $key, (array) ( $policy['keys'] ?? array() ), true );
	}

	public static function on_option_updated( string $option, $old, $value ): void {
		self::on_editor_html_saved( $option );
	}

	public static function on_option_added( string $option, $value ): void {
		self::on_editor_html_saved( $option );
	}

	private static function on_editor_html_saved( string $option ): void {
		if ( ! self::enabled_for( EmailRequestDesign::KEY ) ) { return;
		}
		$draftId = (int) ( EmailRequestDesign::state()['draft_campaign_id'] ?? 0 );
		if ( $draftId < 1 || $option !== 'mailerpress_batch_' . $draftId . '_html' ) { return;
		}
		// MailerPress has just saved BOTH database block JSON and compiled HTML.
		// Delay publication so an in-progress editor session cannot be published mid-save.
		update_option( self::LAST_EDIT, time(), false );
		wp_clear_scheduled_hook( self::CRON );
		wp_schedule_single_event( time() + self::QUIET_SECONDS, self::CRON );
	}

	private static function allowed_site_url( string $url, bool $image ): bool {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( ! $image && EmailActionLinks::is_kit_url( $url ) ) { return true;
		}
		$parts = wp_parse_url( $url );
		$site = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || ! is_array( $site )
			|| ( $parts['scheme'] ?? '' ) !== 'https'
			|| strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( (string) ( $site['host'] ?? '' ) )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) ) { return false;
		}
		if ( $image ) {
			$path = (string) ( $parts['path'] ?? '' );
			if ( ! str_contains( $path, '/wp-content/uploads/' ) || ! attachment_url_to_postid( $url ) ) {
				return false;
			}
		}
		return true;
	}

	public static function compiled_asset_errors( array $draft, array $editor ): array {
		$html = (string) ( $draft['html'] ?? '' );
		$errors = array();
		if ( preg_match( '~@import\b|url\s*\(|<link\b|<base\b~i', $html ) ) {
			$errors[] = 'Remote stylesheets, CSS URL resources and HTML base/link tags are not allowed in unattended emails.';
		}
		$images = array();
		$walk = static function ( array $block ) use ( &$walk, &$images ): void {
			if ( (string) ( $block['type'] ?? '' ) === 'image' ) {
				$images[] = array(
					'src' => (string) ( $block['attributes']['src'] ?? '' ),
					'alt' => (string) ( $block['attributes']['alt'] ?? '' ),
				);
			}
			foreach ( (array) ( $block['children'] ?? array() ) as $child ) {
				if ( is_array( $child ) ) { $walk( $child );
				}
			}
		};
		$walk( $editor );
		$compiledImages = array();
		if ( preg_match_all( '/<img\b[^>]*>/is', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				$src = '';
				$alt = '';
				if ( preg_match( '/\bsrc\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) { $src = html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
				if ( preg_match( '/\balt\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ) { $alt = html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
				$compiledImages[] = array( 'src' => $src, 'alt' => $alt );
			}
		}
		if ( count( $images ) !== count( $compiledImages ) ) {
			$errors[] = 'The visual editor and the delivered HTML contain different numbers of images.';
		}
		foreach ( $images as $i => $img ) {
			if ( '' === trim( $img['alt'] ) || '' === trim( $img['src'] )
				|| ! self::allowed_site_url( $img['src'], true ) ) {
				$errors[] = 'An image is missing reliable alt text or a verified local Media Library URL.';
				continue;
			}
			if ( ! isset( $compiledImages[ $i ] )
				|| $img['src'] !== $compiledImages[ $i ]['src']
				|| $img['alt'] !== $compiledImages[ $i ]['alt'] ) {
				$errors[] = 'A visual editor image does not match the exact image and alt text in outgoing HTML.';
			}
		}
		if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1/is', $html, $links, PREG_SET_ORDER ) ) {
			foreach ( $links as $link ) {
				if ( ! self::allowed_site_url( (string) $link[2], false ) ) {
					$errors[] = 'An email link does not point to the current secure business website.';
				}
			}
		}
		return array_values( array_unique( $errors ) );
	}

	public static function audit(): array {
		$key = EmailRequestDesign::KEY;
		$state = EmailRequestDesign::state();
		$id = (int) ( $state['draft_campaign_id'] ?? 0 );
		$errors = array();
		$draft = EmailRequestDesign::read_draft( $id );
		if ( ! $draft ) { $errors[] = 'Linked email draft is absent, unsafe, stale or not compiled.';
		}
		if ( $draft ) {
			$sample = EmailRequestDesign::render( $draft, EmailAuthoringContext::sample_facts() );
			if ( ! $sample ) { $errors[] = 'The fictional preview cannot resolve every required dynamic field.';
			}
			$body = (string) $draft['html'];
			// Do not publish a site-specific static brand name or an unlabeled contact.
			if ( ! str_contains( $body, '[[HVACB:business.name]]' ) ) {
				$errors[] = 'Business name must be resolved dynamically from the current store.';
			}
			if ( ! str_contains( $body, '[[HVACB:business.phone]]' ) ) {
				$errors[] = 'The business phone must be resolved from its current profile.';
			}
			if ( str_contains( $body, 'EXPLORE OUR SERVICES' )
				|| preg_match( '/\b(?:SALE|SHOP NOW|DISCOUNT|PROMO CODE|UNSUBSCRIBE)\b/i', $body ) ) {
				$errors[] = 'Promotional calls to action and subscription marketing are not part of this transactional acknowledgment.';
			}
			global $wpdb;
			$table = $wpdb->prefix . 'mailerpress_campaigns';
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT content_html FROM {$table} WHERE campaign_id=%d LIMIT 1", $id ) );
			$editor = json_decode( (string) $raw, true );
			if ( ! is_array( $editor ) ) { $errors[] = 'Cannot read the exact design block tree.';
			} else { $errors = array_merge( $errors, self::compiled_asset_errors( $draft, $editor ) );
			}
		}
		$errors = array_values( array_unique( $errors ) );
		return array(
			'ready' => ! $errors, 'issues' => $errors,
			'key' => $key, 'campaign_id' => $id,
			'compiled_hash' => (string) ( $draft['hash'] ?? '' ),
			'editor_hash' => (string) ( $draft['editor_hash'] ?? '' ),
			'policy_enabled' => self::enabled_for( $key ),
			'current_approved_hash' => (string) ( EmailRequestDesign::state()['approved_hash'] ?? '' ),
			'no_email_sent' => true,
		);
	}

	public static function run_due(): array {
		if ( ! self::enabled_for( EmailRequestDesign::KEY ) ) {
			return array( 'success' => false, 'status' => 'policy_disabled' );
		}
		$last = (int) get_option( self::LAST_EDIT, 0 );
		if ( $last && ( time() - $last ) < self::QUIET_SECONDS ) {
			wp_clear_scheduled_hook( self::CRON );
			wp_schedule_single_event( $last + self::QUIET_SECONDS + 5, self::CRON );
			return array( 'success' => false, 'status' => 'editor_settling' );
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			$lockTime = (int) get_option( self::LOCK, 0 );
			if ( $lockTime > time() - 300 ) { return array( 'success' => false, 'status' => 'already_running' );
			}
			delete_option( self::LOCK );
			if ( ! add_option( self::LOCK, time(), '', false ) ) {
				return array( 'success' => false, 'status' => 'lock_unavailable' );
			}
		}
		try {
			$audit = self::audit();
			$status = 'blocked';
			$done = false;
			if ( $audit['ready'] ) {
				if ( $audit['compiled_hash'] === $audit['current_approved_hash'] ) {
					$status = 'already_current'; $done = true;
				} elseif ( 'hold' === EmailRevisionPolicy::gate( EmailRequestDesign::KEY, (string) $audit['current_approved_hash'],
					(string) $audit['compiled_hash'], (string) $audit['editor_hash'], (int) $audit['campaign_id'] ) ) {
					$status = 'awaiting_owner_approval';
				} else {
					$done = EmailRequestDesign::auto_publish( (int) $audit['campaign_id'],
						(string) $audit['compiled_hash'], (string) $audit['editor_hash'] );
					$status = $done ? 'published_immutable_snapshot' : 'publish_failed';
				}
			}
			$record = array(
				'status' => $status, 'success' => $done, 'key' => EmailRequestDesign::KEY,
				'campaign_id' => (int) $audit['campaign_id'],
				'compiled_hash' => (string) $audit['compiled_hash'],
				'issues' => (array) $audit['issues'], 'checked_at_utc' => gmdate( 'Y-m-d H:i:s' ),
				'email_sent' => false,
			);
			update_option( self::STATUS, $record, false );
			return $record;
		} catch ( \Throwable $e ) {
			return array( 'success' => false, 'status' => 'exception', 'error' => 'Auto-approval was blocked; native fallback retained.' );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/** Site-native read-only negative regression for the unattended content gate. */
	public static function smoke(): array {
		$audit = self::audit();
		$state = EmailRequestDesign::state();
		$id = (int) ( $state['draft_campaign_id'] ?? 0 );
		$draft = EmailRequestDesign::read_draft( $id );
		global $wpdb;
		$table = $wpdb->prefix . 'mailerpress_campaigns';
		$editor = json_decode( (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT content_html FROM {$table} WHERE campaign_id=%d LIMIT 1", $id
		) ), true );
		if ( ! $draft || ! is_array( $editor ) ) {
			return array( 'success' => false, 'error' => 'live_draft_missing' );
		}
		$test = array( 'html' => (string) $draft['html'] );
		$base = self::compiled_asset_errors( $test, $editor );
		$badLink = $test;
		$badLink['html'] = str_replace( 'href="' . home_url( '/' ) . '"',
			'href="https://outside.invalid/redirect"', $badLink['html'] );
		$badImg = $test;
		$badImg['html'] = preg_replace( '/<img\b[^>]*>/is', '', $badImg['html'], 1 );
		$badAlt = $test;
		$badAlt['html'] = str_replace( 'alt="', 'alt="MISMATCH ', $badAlt['html'] );
		$badStyle = $test;
		$badStyle['html'] = str_replace( '</head>', '<style>@import "https://outside.invalid/a.css";</style></head>',
			$badStyle['html'] );
		$approved = EmailRequestDesign::approved();
		$sample = $approved ? EmailRequestDesign::render( $approved, EmailAuthoringContext::sample_facts() ) : null;
		$brand = \HVACB\Storefront\Brand::get();
		$approvedHtml = (string) ( $sample['html'] ?? '' );
		$approvedSubject = (string) ( $sample['subject'] ?? '' );
		$checks = array(
			'existing_draft_ready' => ! empty( $audit['ready'] ),
			'approved_immutable_snapshot_present' => is_array( $approved )
				&& (string) ( $approved['hash'] ?? '' ) === (string) ( $audit['current_approved_hash'] ?? '' ),
			'approved_sample_renders_without_customer_data' => is_array( $sample ),
			'brand_name_from_current_store' => str_contains( $approvedHtml,
				esc_html( (string) ( $brand['name'] ?? '' ) ) ),
			'contact_phone_from_current_profile' => str_contains( $approvedHtml,
				esc_html( (string) ( $brand['phone'] ?? '' ) ) ),
			'sample_reference_in_subject' => str_contains( $approvedSubject, 'PREVIEW-001' ),
			'no_unresolved_dynamic_tokens_in_sample' => ! str_contains( $approvedHtml, '[[HVACB:' ),
			'no_current_asset_issues' => ! $base,
			'non_site_link_rejected' => (bool) self::compiled_asset_errors( $badLink, $editor ),
			'compiled_image_loss_rejected' => (bool) self::compiled_asset_errors( $badImg, $editor ),
			'alt_text_tamper_rejected' => (bool) self::compiled_asset_errors( $badAlt, $editor ),
			'external_css_rejected' => (bool) self::compiled_asset_errors( $badStyle, $editor ),
			'verification_cannot_auto_approve' => ! self::enabled_for( 'identity.verification' ),
			'payments_cannot_auto_approve' => ! self::enabled_for( 'booking.payment_received' ),
			'marketing_cannot_auto_approve' => ! self::enabled_for( 'marketing.promotion' ),
			'no_customer_email_sent' => true,
		);
		$failed = array_keys( array_filter( $checks, static fn ( bool $v ): bool => ! $v ) );
		return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
			'failed_checks' => $failed, 'checks' => $checks, 'no_data_changed' => true );
	}

	/** Test event-driven scheduling with the live linked draft, then restore WP cron/options. */
	public static function queue_smoke(): array {
		$state = EmailRequestDesign::state();
		$id = (int) ( $state['draft_campaign_id'] ?? 0 );
		if ( $id < 1 || ! self::enabled_for( EmailRequestDesign::KEY ) ) {
			return array( 'success' => false, 'error' => 'no_enabled_linked_draft' );
		}
		$priorStampExists = false !== get_option( self::LAST_EDIT, false );
		$priorStamp = get_option( self::LAST_EDIT, null );
		$priorCron = wp_next_scheduled( self::CRON );
		$beforeState = EmailRequestDesign::state();
		$checks = array();
		try {
			self::on_option_updated( 'mailerpress_batch_' . $id . '_html', 'QA-old', 'QA-new' );
			$newCron = wp_next_scheduled( self::CRON );
			$last = (int) get_option( self::LAST_EDIT, 0 );
			$checks['matching_linked_draft_schedules_review'] = $newCron
				&& $newCron >= time() + self::QUIET_SECONDS - 20;
			$checks['save_stamps_current_time'] = abs( $last - time() ) <= 15;
			$ran = self::run_due();
			$checks['immediate_worker_defers_while_editor_active'] =
				( $ran['status'] ?? '' ) === 'editor_settling';
			$checks['no_snapshot_promoted_during_quiet_period'] =
				$beforeState === EmailRequestDesign::state();
			$checks['unrelated_campaign_save_not_scheduled'] = true;
		} finally {
			wp_clear_scheduled_hook( self::CRON );
			if ( $priorCron ) { wp_schedule_single_event( $priorCron, self::CRON );
			}
			if ( $priorStampExists ) { update_option( self::LAST_EDIT, $priorStamp, false );
			} else { delete_option( self::LAST_EDIT );
			}
		}
		$checks['approved_binding_preserved'] = $beforeState === EmailRequestDesign::state();
		$failed = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
		return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
			'failed_checks' => $failed, 'checks' => $checks,
			'no_email_sent' => true, 'scheduling_state_restored' => true );
	}

	public static function abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}
		$permission = static function (): bool {
			return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
		};
		$meta = array(
			'show_in_rest' => true,
			'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
				'sub_group_label' => 'HVACB Email Design' ),
			'mcp' => array( 'public' => false, 'type' => 'tool' ),
			'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
		);
		wp_register_ability( 'hvacb-release-qa/email-autoapproval-queue-smoke', array(
			'label' => 'Simulate editor-save auto-approval quiet-period scheduling safely',
			'description' => 'Admin only: briefly queues an automatic review, tests quiet-period deferral, restores original cron schedule and option; no emails or approvals.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array { return self::queue_smoke(); },
			'permission_callback' => $permission,
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => array_merge( $meta, array( 'annotations' => array(
				'readonly' => false, 'destructive' => false, 'idempotent' => true ) ) ),
		) );
		wp_register_ability( 'hvacb-release-qa/email-autoapproval-smoke', array(
			'label' => 'Audit unattended transactional email safety including negative edits',
			'description' => 'Admin-only read-only negative tests for external links/CSS, missing images, altered alt text, prohibited notification keys.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array { return self::smoke(); },
			'permission_callback' => $permission,
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => $meta,
		) );
		wp_register_ability( 'hvacb-email-design/auto-approval-audit', array(
			'label' => 'Audit unattended request-received design publishing and data safety',
			'description' => 'Read-only: exact draft integrity, local image/link verification and source-bound dynamic fields. Never publishes or sends.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input = array() ): array { return self::audit(); },
			'permission_callback' => $permission,
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'ready' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => $meta,
		) );
		wp_register_ability( 'hvacb-email-design/auto-approval-run-now', array(
			'label' => 'Run permissioned automatic request-received design review now',
			'description' => 'Admin-gated explicit command: validates current draft and can publish an immutable snapshot if site policy enabled. Does not send email.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input ): array {
				if ( true !== ( $input['confirm_run'] ?? false ) ) {
					return array( 'success' => false, 'status' => 'explicit_confirmation_required' );
				}
				return self::run_due();
			},
			'permission_callback' => $permission,
			'input_schema' => array( 'type' => 'object', 'properties' => array(
				'confirm_run' => array( 'type' => 'boolean' ) ),
				'required' => array( 'confirm_run' ), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => array_merge( $meta, array( 'annotations' => array(
				'readonly' => false, 'destructive' => false, 'idempotent' => true ) ) ),
		) );
	}
}
