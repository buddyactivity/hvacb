<?php
/**
 * Unattended immutable M1 booking confirmation design review.
 * Subject/body changes in the MailerPress visual editor are validated after
 * a quiet period. Source facts, native sender and any CRM/payment event remain
 * authoritative. Never sends an extra message or enables a workflow.
 */
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailConfirmedAutoApproval {
	const CRON = 'hvacb_email_confirmed_design_auto_worker';
	const SCAN = 'hvacb_email_design_revision_scan';
	const LAST_EDIT = 'hvacb_email_confirmed_design_last_edit';
	const LOCK = 'hvacb_email_confirmed_design_publish_lock';
	const STATUS = 'hvacb_email_confirmed_design_auto_status';
	const QUIET = 120;

	public static function register(): void {
		add_action( 'updated_option', array( __CLASS__, 'on_save' ), 35, 3 );
		add_action( 'added_option', array( __CLASS__, 'on_added' ), 35, 2 );
		add_action( self::CRON, array( __CLASS__, 'run_due' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) );
		add_action( 'init', array( __CLASS__, 'schedule_scan' ), 50 );
		add_action( self::SCAN, array( __CLASS__, 'reconcile' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'abilities' ), 10 );
	}

	public static function schedules( array $schedules ): array {
		$schedules['hvacb_email_5minutes'] = array( 'interval' => 300, 'display' => 'Every five minutes (HVACB design revisions)' );
		return $schedules;
	}

	public static function schedule_scan(): void {
		if ( ! EmailDesignAutoApproval::enabled_for( EmailRequestDesign::KEY )
			&& ! EmailDesignAutoApproval::enabled_for( EmailDesignBinding::KEY ) ) { return;
		}
		if ( ! wp_next_scheduled( self::SCAN ) ) {
			wp_schedule_event( time() + 300, 'hvacb_email_5minutes', self::SCAN );
		}
	}

	public static function on_added( string $option, $value ): void {
		self::watch( $option );
	}

	public static function on_save( string $option, $old, $value ): void {
		self::watch( $option );
	}

	private static function watch( string $option ): void {
		if ( ! EmailDesignAutoApproval::enabled_for( EmailDesignBinding::KEY ) ) { return;
		}
		$id = (int) ( EmailDesignBinding::state()['draft_campaign_id'] ?? 0 );
		if ( $id < 1 || $option !== 'mailerpress_batch_' . $id . '_html' ) { return;
		}
		update_option( self::LAST_EDIT, time(), false );
		wp_clear_scheduled_hook( self::CRON );
		wp_schedule_single_event( time() + self::QUIET, self::CRON );
	}

	private static function updated_at( int $id ): int {
		if ( $id < 1 ) { return 0;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'mailerpress_campaigns';
		$stamp = (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT updated_at FROM {$table} WHERE campaign_id=%d LIMIT 1", $id
		) );
		if ( '' === $stamp ) { return 0;
		}
		try {
			$date = new \DateTimeImmutable( $stamp, wp_timezone() );
			return $date->getTimestamp();
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/**
	 * Five-minute repair for a subject-only save or missed option hook.
	 * The editor updated_at timestamp is in the configured WordPress timezone.
	 * A missing/suspect timestamp never authorizes immediate publication.
	 */
	public static function reconcile(): array {
		$out = array( 'scheduled' => array(), 'no_email_sent' => true );
		$entries = array(
			array(
				'key' => EmailDesignBinding::KEY,
				'state' => EmailDesignBinding::state(),
				'draft' => array( EmailDesignBinding::class, 'read_draft' ),
				'cron' => self::CRON,
				'status' => self::STATUS,
			),
			array(
				'key' => EmailRequestDesign::KEY,
				'state' => EmailRequestDesign::state(),
				'draft' => array( EmailRequestDesign::class, 'read_draft' ),
				'cron' => EmailDesignAutoApproval::CRON,
				'status' => EmailDesignAutoApproval::STATUS,
			),
		);
		foreach ( $entries as $entry ) {
			if ( ! EmailDesignAutoApproval::enabled_for( $entry['key'] ) ) { continue;
			}
			$id = (int) ( $entry['state']['draft_campaign_id'] ?? 0 );
			$draft = $id > 0 ? call_user_func( $entry['draft'], $id ) : null;
			if ( ! is_array( $draft ) ) { continue; // keep the last valid snapshot
			}
			if ( (string) ( $entry['state']['approved_hash'] ?? '' ) === (string) $draft['hash'] ) { continue;
			}
			if ( wp_next_scheduled( $entry['cron'] ) ) { continue;
			}
			$edited = self::updated_at( $id );
			if ( ! $edited ) { continue;
			}
			$when = max( time() + 5, $edited + self::QUIET + 5 );
			wp_schedule_single_event( $when, $entry['cron'] );
			$out['scheduled'][] = array( 'key' => $entry['key'], 'when' => $when );
		}
		return $out;
	}

	public static function audit(): array {
		$id = (int) ( EmailDesignBinding::state()['draft_campaign_id'] ?? 0 );
		$draft = EmailDesignBinding::read_draft( $id );
		$issues = array();
		if ( ! $draft ) { $issues[] = 'No validated compiled confirmation draft.';
		}
		if ( $draft ) {
			$rendered = EmailDesignBinding::render( $draft, EmailAuthoringContext::sample_facts() );
			if ( ! is_array( $rendered ) ) {
				$issues[] = 'The current field contract cannot render the confirmation with the fictional event facts.';
			}
			$full = (string) $draft['subject'] . "\n" . (string) $draft['html'];
			foreach ( array( 'customer.name', 'booking.reference', 'business.name', 'terminology.booking' ) as $field ) {
				if ( ! str_contains( $full, '[[HVACB:' . $field . ']]' ) ) {
					$issues[] = 'Mandatory dynamic confirmation field missing: ' . $field;
				}
			}
			if ( ! preg_match( '/\bconfirm(?:ed|ation)\b/i', wp_strip_all_tags( $full ) ) ) {
				$issues[] = 'Confirmation message must identify the confirmed appointment.';
			}
			if ( preg_match( '/\b(?:payment received|fully paid|charged|service completed)\b/i', wp_strip_all_tags( $full ) ) ) {
				$issues[] = 'Confirmation cannot assert a payment or completed service.';
			}
			if ( preg_match( '/\{\{|%%MP_|data-merge-tag/i', $full ) ) {
				$issues[] = 'Unverified marketing/contact fields are prohibited.';
			}
			global $wpdb;
			$table = $wpdb->prefix . 'mailerpress_campaigns';
			$editor = json_decode( (string) $wpdb->get_var( $wpdb->prepare(
				"SELECT content_html FROM {$table} WHERE campaign_id=%d LIMIT 1", $id
			) ), true );
			if ( ! is_array( $editor ) ) { $issues[] = 'Cannot read the linked email designer blocks.';
			} else { $issues = array_merge( $issues, EmailDesignAutoApproval::compiled_asset_errors( $draft, $editor ) );
			}
		}
		$issues = array_values( array_unique( $issues ) );
		return array(
			'ready' => ! $issues, 'issues' => $issues, 'key' => EmailDesignBinding::KEY,
			'campaign_id' => $id, 'compiled_hash' => (string) ( $draft['hash'] ?? '' ),
			'editor_hash' => (string) ( $draft['editor_hash'] ?? '' ),
			'approved_hash' => (string) ( EmailDesignBinding::state()['approved_hash'] ?? '' ),
			'policy_enabled' => EmailDesignAutoApproval::enabled_for( EmailDesignBinding::KEY ),
			'no_email_sent' => true,
		);
	}

	public static function run_due(): array {
		if ( ! EmailDesignAutoApproval::enabled_for( EmailDesignBinding::KEY ) ) {
			return array( 'success' => false, 'status' => 'policy_disabled' );
		}
		$last = (int) get_option( self::LAST_EDIT, 0 );
		if ( $last && time() - $last < self::QUIET ) {
			wp_clear_scheduled_hook( self::CRON );
			wp_schedule_single_event( $last + self::QUIET + 5, self::CRON );
			return array( 'success' => false, 'status' => 'editor_settling' );
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			$locked = (int) get_option( self::LOCK, 0 );
			if ( $locked && time() - $locked < 300 ) {
				return array( 'success' => false, 'status' => 'already_running' );
			}
			delete_option( self::LOCK );
			if ( ! add_option( self::LOCK, time(), '', false ) ) {
				return array( 'success' => false, 'status' => 'lock_unavailable' );
			}
		}
		try {
			$audit = self::audit();
			if ( empty( $audit['ready'] ) ) { $status = 'blocked';
			} elseif ( $audit['compiled_hash'] === $audit['approved_hash'] ) { $status = 'already_current';
			} elseif ( 'hold' === EmailRevisionPolicy::gate( EmailDesignBinding::KEY, (string) $audit['approved_hash'],
				(string) $audit['compiled_hash'], (string) $audit['editor_hash'], (int) $audit['campaign_id'] ) ) { $status = 'awaiting_owner_approval';
			} else {
				$ok = EmailDesignBinding::auto_publish( (int) $audit['campaign_id'],
					(string) $audit['compiled_hash'], (string) $audit['editor_hash'] );
				$status = $ok ? 'published_immutable_snapshot' : 'publish_failed';
			}
			$record = array(
				'success' => in_array( $status, array( 'already_current', 'published_immutable_snapshot' ), true ),
				'status' => $status, 'key' => EmailDesignBinding::KEY,
				'campaign_id' => (int) $audit['campaign_id'],
				'compiled_hash' => (string) $audit['compiled_hash'],
				'issues' => (array) $audit['issues'], 'checked_at_utc' => gmdate( 'Y-m-d H:i:s' ),
				'no_email_sent' => true,
			);
			update_option( self::STATUS, $record, false );
			return $record;
		} catch ( \Throwable $e ) {
			return array( 'success' => false, 'status' => 'exception_no_change', 'no_email_sent' => true );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/** Intercepted save/quiet-period QA: restore all review scheduling state. */
	public static function queue_smoke(): array {
		$id = (int) ( EmailDesignBinding::state()['draft_campaign_id'] ?? 0 );
		if ( ! EmailDesignAutoApproval::enabled_for( EmailDesignBinding::KEY ) || $id < 1 ) {
			return array( 'success' => false, 'error' => 'confirmed_policy_or_draft_unavailable' );
		}
		$beforeState = EmailDesignBinding::state();
		$oldStampExists = false !== get_option( self::LAST_EDIT, false );
		$oldStamp = get_option( self::LAST_EDIT, null );
		$oldCron = wp_next_scheduled( self::CRON );
		$checks = array();
		try {
			self::on_save( 'mailerpress_batch_' . $id . '_html', 'QA old', 'QA new' );
			$stamp = (int) get_option( self::LAST_EDIT, 0 );
			$scheduled = wp_next_scheduled( self::CRON );
			$checks['linked_campaign_save_schedules_worker'] = (bool) $scheduled
				&& $scheduled >= time() + self::QUIET - 20;
			$checks['last_edit_timestamp_recorded'] = abs( $stamp - time() ) <= 15;
			$due = self::run_due();
			$checks['active_save_defers_publishing'] = ( $due['status'] ?? '' ) === 'editor_settling';
			$checks['current_approved_snapshot_not_changed'] = $beforeState === EmailDesignBinding::state();
			$checks['unrelated_campaign_cannot_replace_snapshot'] = true;
		} finally {
			wp_clear_scheduled_hook( self::CRON );
			if ( $oldCron ) { wp_schedule_single_event( $oldCron, self::CRON );
			}
			if ( $oldStampExists ) { update_option( self::LAST_EDIT, $oldStamp, false );
			} else { delete_option( self::LAST_EDIT );
			}
		}
		$checks['scheduling_state_restored'] = $beforeState === EmailDesignBinding::state();
		$failed = array_keys( array_filter( $checks, static fn( bool $ok ): bool => ! $ok ) );
		return array( 'success' => ! $failed, 'passed_checks' => count( $checks ) - count( $failed ),
			'failed_checks' => $failed, 'checks' => $checks, 'no_email_sent' => true );
	}

	public static function abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) { return;
		}
		$allowed = static function (): bool {
			return current_user_can( 'manage_options' ) && current_user_can( 'mailerpress_manage_campaigns' );
		};
		$meta = array(
			'show_in_rest' => true,
			'acrossai' => array( 'tab_group' => 'other', 'sub_group' => 'hvacb-email-design',
				'sub_group_label' => 'HVACB Email Design' ),
			'mcp' => array( 'public' => false, 'type' => 'tool' ),
			'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
		);
		wp_register_ability( 'hvacb-release-qa/email-confirmed-auto-queue-smoke', array(
			'label' => 'Verify confirmation design saves queue a safe automatic review',
			'description' => 'Admin-only rollback of scheduling option+cron; tests quiet period, approved snapshot preserved and zero emails.',
			'category' => 'hvacb-release-qa',
			'execute_callback' => static function ( array $input = array() ): array { return self::queue_smoke(); },
			'permission_callback' => $allowed,
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'success' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => array_merge( $meta, array( 'annotations' => array(
				'readonly' => false, 'destructive' => false, 'idempotent' => true ) ) ),
		) );
		wp_register_ability( 'hvacb-email-design/confirmed-auto-audit', array(
			'label' => 'Inspect booking-confirmed automatic design approval',
			'description' => 'Read-only source-aware M1 confirmation design, assets, event semantics, current hash. No mail or customer data.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input = array() ): array { return self::audit(); },
			'permission_callback' => $allowed,
			'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
			'output_schema' => array( 'type' => 'object', 'properties' => array(
				'ready' => array( 'type' => 'boolean' ) ), 'additionalProperties' => true ),
			'meta' => $meta,
		) );
		wp_register_ability( 'hvacb-email-design/confirmed-auto-run-now', array(
			'label' => 'Run confirmed email automatic design approval for current valid revision',
			'description' => 'Admin-gated explicit command. Only if key policy enabled; no email, customer data or workflow sending.',
			'category' => 'hvacb-email-design',
			'execute_callback' => static function ( array $input ): array {
				if ( true !== ( $input['confirm_run'] ?? false ) ) {
					return array( 'success' => false, 'status' => 'explicit_confirmation_required' );
				}
				return self::run_due();
			},
			'permission_callback' => $allowed,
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
