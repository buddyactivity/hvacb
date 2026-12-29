<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * F3 staging worker: resolves a queued batch to an accurate, safe preview.
 * There is intentionally NO push, wp_mail or external dispatch in this class.
 * It is the required state-revalidation boundary before a future sender.
 */
final class NotificationBatchProcessor {
	const HOOK = 'hvacb_sne_prepare_attention';
	/** One pass right after something that needs action happens (see kick()). */
	const FAST = 'hvacb_sne_fast_lane';

	public static function register(): void {
		add_action( self::HOOK, array( __CLASS__, 'prepare_due' ) );
		add_action( self::FAST, array( __CLASS__, 'fast_run' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'intervals' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ), 100 );
	}

	/**
	 * Called when an event that needs action is recorded. Asks WordPress for one background pass right now (a separate
	 * request, so the person who pressed the button never waits). It costs one short request per such event and nothing
	 * while the site is idle; the 5-minute passes remain as the backup if this one cannot run.
	 */
	public static function kick(): void {
		try {
			if ( ! PushConfiguration::ready() ) { return;
			}
			if ( ! wp_next_scheduled( self::FAST, array( 'now' ) ) ) {
				wp_schedule_single_event( time(), self::FAST, array( 'now' ) );
			}
			if ( ! wp_doing_cron() && function_exists( 'spawn_cron' ) ) { spawn_cron();
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'HVACB fast lane not queued: ' . $e->getMessage() );
			}
		}
	}

	/** The pass itself: prepare what is due, then send what is ready. Bounded, and safe to run twice. */
	public static function fast_run(): void {
		try {
			self::prepare_due();
			PushDeliveryWorker::run();
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) { error_log( 'HVACB fast lane failed: ' . $e->getMessage() );
			}
		}
	}

	public static function intervals( array $schedules ): array {
		$schedules['hvacb_sne_five_minutes'] = array(
			'interval' => 300, 'display' => __( 'HVACB notification preparations (5 min)', 'hvacb' ),
		);
		return $schedules;
	}

	public static function maybe_schedule(): void {
		// Preview preparation is low-frequency; later Web Push dispatch needs
		// a reliable server-side job runner and separate transport opt-in.
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, 'hvacb_sne_five_minutes', self::HOOK );
		}
	}

	/** Each run is bounded; no customer-visible side effects. */
	public static function prepare_due(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_notification_batches';
		$now = current_time( 'mysql', true );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id,business_id,recipient_user_id,recipient_type,revision,batch_key,latest_event_id,
			priority,state,available_at,first_planned_at,prepare_attempts FROM {$table}
			WHERE (state='pending' AND available_at<=%s)
				OR (state='preparing' AND lease_expires_at<%s)
			ORDER BY available_at ASC LIMIT 30",
			$now, $now
		), ARRAY_A ) ?: array();
		foreach ( $rows as $candidate ) {
			$id = (int) $candidate['id'];
			$revision = (int) $candidate['revision'];
			$token = wp_generate_uuid4();
			$lease_end = gmdate( 'Y-m-d H:i:s', time() + 120 );
			$claimed = $wpdb->query( $wpdb->prepare(
				"UPDATE {$table} SET state='preparing',lease_token=%s,lease_expires_at=%s
				WHERE id=%d AND revision=%d AND
				((state='pending' AND available_at<=%s) OR
				 (state='preparing' AND lease_expires_at<%s))",
				$token, $lease_end, $id, $revision, $now, $now
			) );
			if ( 1 !== (int) $claimed ) { continue;
			}
			try {
				$first = strtotime( (string) $candidate['first_planned_at'] . ' UTC' );
				if ( ( $first && $first < time() - 172800 ) || (int) $candidate['prepare_attempts'] >= 3 ) {
					$wpdb->query( $wpdb->prepare(
						"UPDATE {$table} SET state='suppressed',lease_token='',lease_expires_at=NULL,
						last_error_code='expired_or_retry_limit',prepared_at=%s
						WHERE id=%d AND revision=%d AND state='preparing' AND lease_token=%s",
						$now, $id, $revision, $token
					) );
					continue;
				}
				$summary = NotificationComposer::compose( $candidate );
				if ( empty( $summary['valid'] ) ) {
					$wpdb->query( $wpdb->prepare(
						"UPDATE {$table} SET state='suppressed',preview_title='',preview_body='',
						lease_token='',lease_expires_at=NULL,prepared_at=%s,
						last_error_code='stale_or_unauthorized'
						WHERE id=%d AND revision=%d AND state='preparing' AND lease_token=%s",
						$now, $id, $revision, $token
					) );
					continue;
				}
				// Inactive delivery: the preview is available to future channel
				// adapters, not pushed to any customer or staff device.
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$table} SET state='preview_ready',preview_title=%s,preview_body=%s,
					lease_token='',lease_expires_at=NULL,prepared_at=%s,
					last_error_code='',prepare_attempts=0
					WHERE id=%d AND revision=%d AND state='preparing' AND lease_token=%s",
					substr( sanitize_text_field( (string) $summary['title'] ), 0, 191 ),
					substr( sanitize_text_field( (string) $summary['body'] ), 0, 255 ),
					$now, $id, $revision, $token
				) );
			} catch ( \Throwable $e ) {
				// A broken projection must not jeopardize booking/payment
				// transactions or claim a message was sent.
				$next = gmdate( 'Y-m-d H:i:s', time() + 600 );
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$table} SET
					state=IF(prepare_attempts>=2,'suppressed','pending'),
					prepare_attempts=prepare_attempts+1,last_error_code='composition_failed',
					available_at=%s,lease_token='',lease_expires_at=NULL
					WHERE id=%d AND revision=%d AND lease_token=%s",
					$next, $id, $revision, $token
				) );
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'HVACB SNE preview could not prepare: ' . $e->getMessage() );
				}
			}
		}
	}
}
