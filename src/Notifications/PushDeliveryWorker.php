<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Fail-closed F3 Web Push dispatcher. Existing BookingMail/PlanMail own email.
 * Browser relay acceptance is NOT proof that a notification was read.
 */
final class PushDeliveryWorker {
	const HOOK = 'hvacb_sne_push_dispatch';

	public static function register(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ), 102 );
	}

	public static function maybe_schedule(): void {
		if ( ! PushConfiguration::ready() ) {
			if ( wp_next_scheduled( self::HOOK ) ) { wp_clear_scheduled_hook( self::HOOK );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, 'hvacb_sne_five_minutes', self::HOOK );
		}
	}

	/**
	 * Where tapping the alert goes. A team alert about one booking opens that booking;
	 * anything else opens the Inbox. Customers always land on their own home.
	 */
	private static function link_for( string $type, int $booking ): string {
		if ( 'customer' === $type ) {
			return \HVACB\Storefront\Shell::home_url();
		}
		if ( $booking > 0 && class_exists( '\HVACB\Admin\Bookings\Scope' ) ) {
			$url = (string) \HVACB\Admin\Bookings\Scope::detail_url( $booking );
			if ( '' !== $url ) {
				return $url;
			}
		}
		return admin_url( 'admin.php?page=hvacb-inbox' );
	}

	/**
	 * Tap buttons on a team alert. They only open a screen (the phone checks they stay on this site), so they change nothing.
	 * Customers get none. Phones that cannot show buttons simply ignore them.
	 *
	 * @return array<int,array{action:string,title:string,url:string}>
	 */
	private static function actions_for( string $type, int $booking, int $uid = 0 ): array {
		if ( 'customer' === $type ) {
			return array();
		}
		$inbox = admin_url( 'admin.php?page=hvacb-inbox' );
		if ( $booking > 0 ) {
			$quick = self::quick_confirm( $booking, $uid );
			if ( $quick ) {
				return array( $quick, array( 'action' => 'open', 'title' => __( 'Open booking', 'hvacb' ), 'url' => self::link_for( $type, $booking ) ) );
			}
			return array(
				array( 'action' => 'open', 'title' => __( 'Open booking', 'hvacb' ), 'url' => self::link_for( $type, $booking ) ),
				array( 'action' => 'inbox', 'title' => __( 'Inbox', 'hvacb' ), 'url' => $inbox ),
			);
		}
		$today = class_exists( '\HVACB\Admin\DashboardPage' ) ? (string) \HVACB\Admin\DashboardPage::url() : admin_url( 'admin.php?page=hvacb' );
		return array(
			array( 'action' => 'inbox', 'title' => __( 'Open Inbox', 'hvacb' ), 'url' => $inbox ),
			array( 'action' => 'today', 'title' => __( 'Today', 'hvacb' ), 'url' => $today ),
		);
	}

	/** The Confirm button: only for a booking still waiting for a yes, and only for a person who may open this screen. */
	private static function quick_confirm( int $booking, int $uid ): ?array {
		if ( $uid < 1 || ! class_exists( '\HVACB\Admin\Bookings\BookingsTools' ) ) {
			return null;
		}
		$b = ( new \HVACB\Booking\BookingRepository() )->find( $booking );
		if ( ! $b || 'requested' !== (string) $b['confirmation_status'] || 'success' !== (string) $b['status'] ) {
			return null;
		}
		return array( 'action' => 'confirm', 'title' => __( 'Confirm', 'hvacb' ), 'url' => \HVACB\Admin\Bookings\BookingsTools::quick_url( $uid, $booking ) );
	}

	public static function run(): void {
		if ( ! PushConfiguration::ready() ) { return;
		}
		global $wpdb;
		$batches = $wpdb->prefix . 'hvacb_notification_batches';
		$dispatches = $wpdb->prefix . 'hvacb_notification_dispatches';
		$now = current_time( 'mysql', true );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id,business_id,recipient_user_id,recipient_type,batch_key,
			revision,priority,prepared_at,first_planned_at,state FROM {$batches}
			WHERE state='preview_ready' AND prepared_at>=%s
			ORDER BY prepared_at ASC LIMIT 12",
			gmdate( 'Y-m-d H:i:s', time() - 7200 )
		), ARRAY_A ) ?: array();
		foreach ( $rows as $batch ) {
			$bid = (int) $batch['business_id'];
			$uid = (int) $batch['recipient_user_id'];
			$batch_id = (int) $batch['id'];
			$revision = (int) $batch['revision'];
			$principal = RecipientAccess::principal_for( $uid );
			if ( ! $principal || (int) $principal['business_id'] !== $bid ||
				$principal['type'] !== (string) $batch['recipient_type'] ) { continue;
			}
			// F8: a future module cannot enable browser push merely by
			// inserting a reward/plan/marketing batch. Only the existing
			// source-verified booking pipeline has transport authorization.
			$gate = ExternalAttentionGate::evaluate( $batch, 'web_push' );
			if ( empty( $gate['allowed'] ) ) {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$batches} SET state='suppressed',last_error_code=%s
					WHERE id=%d AND business_id=%d AND revision=%d AND state='preview_ready'",
					(string) $gate['reason'], $batch_id, $bid, $revision
				) );
				continue;
			}
			// The team's phones are for things that need someone. Routine booking
			// chatter stays in the Inbox (the daily summary is the one exception).
			if ( 'team' === (string) $batch['recipient_type'] && 'routine' === (string) $batch['priority']
				&& 0 !== strpos( (string) $batch['batch_key'], 'daily:digest:' ) ) {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$batches} SET state='suppressed',last_error_code='routine_stays_in_inbox'
					WHERE id=%d AND business_id=%d AND revision=%d AND state='preview_ready'",
					$batch_id, $bid, $revision
				) );
				continue;
			}
			// Recreate from LIVE ledger state and current permissions.
			$preview = NotificationComposer::compose( $batch );
			if ( empty( $preview['valid'] ) ) {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$batches} SET state='suppressed',last_error_code='send_state_changed'
					WHERE id=%d AND business_id=%d AND revision=%d AND state='preview_ready'",
					$batch_id, $bid, $revision
				) );
				continue;
			}

			$booking = 0;
			if ( preg_match( '/^booking:([0-9]+):/', (string) $batch['batch_key'], $m ) ) { $booking = (int) $m[1];
			}
			if ( $booking ) {
				$already = NotificationAttentionBudget::handed_off_count( $bid, $uid, $booking, $batch_id, $revision );
				$mode = NotificationSettings::get()['mode'];
				$budget = NotificationAttentionBudget::evaluate( (string) $batch['priority'], $mode, $already, 'web_push' );
				if ( ! $budget['allowed'] ) {
					$wpdb->query( $wpdb->prepare(
						"UPDATE {$batches} SET state='suppressed',last_error_code='routine_budget_exhausted'
						WHERE id=%d AND business_id=%d AND revision=%d AND state='preview_ready'",
						$batch_id, $bid, $revision
					) );
					continue;
				}
			}
			// Recipient preferences never alter the private event thread.
			// They gate only nonessential *external* browser interruptions.
			$decision = RecipientPreferences::evaluate( $uid, $batch, $preview );
			if ( 'mute' === $decision['action'] ) {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$batches} SET state='suppressed',last_error_code=%s
					WHERE id=%d AND business_id=%d AND revision=%d AND state='preview_ready'",
					(string) $decision['reason'], $batch_id, $bid, $revision
				) );
				continue;
			}
			if ( 'defer' === $decision['action'] ) {
				$until = (string) $decision['until'];
				if ( $until > $now ) {
					$wpdb->query( $wpdb->prepare(
						"UPDATE {$batches} SET state='pending',available_at=%s,
						last_error_code='recipient_quiet_hours'
						WHERE id=%d AND business_id=%d AND revision=%d AND state='preview_ready'",
						$until, $batch_id, $bid, $revision
					) );
					continue;
				}
			}
			$devices = PushDevices::active_for( $bid, $uid );
			if ( ! $devices ) { continue; // no consented device; in-app remains usable.
			}
			$all_done = true;
			foreach ( $devices as $device ) {
				// A role/account change invalidates the old binding until
				// this device explicitly registers to the new principal type.
				if ( (string) $device['recipient_type'] !== (string) $principal['type'] ) { continue;
				}
				// Never send historical notices to a phone that opted in only
				// after the event was originally queued.
				if ( (string) $device['created_at'] > (string) $batch['first_planned_at'] ) { continue;
				}
				$device_id = (int) $device['id'];
				$wpdb->query( $wpdb->prepare(
					"INSERT IGNORE INTO {$dispatches}
					(business_id,batch_id,revision,channel,endpoint_id,status,available_at,created_at)
					VALUES (%d,%d,%d,'web_push',%d,'queued',%s,%s)",
					$bid, $batch_id, $revision, $device_id, $now, $now
				) );
				$lease = gmdate( 'Y-m-d H:i:s', time() + 120 );
				$claimed = $wpdb->query( $wpdb->prepare(
					"UPDATE {$dispatches} SET status='sending',lease_until=%s,attempts=attempts+1
					WHERE business_id=%d AND batch_id=%d AND revision=%d AND
					channel='web_push' AND endpoint_id=%d AND attempts<3
					AND ((status='queued' AND available_at<=%s)
					  OR (status='sending' AND lease_until<%s))",
					$lease, $bid, $batch_id, $revision, $device_id, $now, $now
				) );
				if ( 1 !== (int) $claimed ) {
					$status = $wpdb->get_var( $wpdb->prepare(
						"SELECT status FROM {$dispatches}
						WHERE business_id=%d AND batch_id=%d AND revision=%d
						AND channel='web_push' AND endpoint_id=%d LIMIT 1",
						$bid, $batch_id, $revision, $device_id
					) );
					if ( ! in_array( $status, array( 'handed_off', 'expired', 'failed' ), true ) ) { $all_done = false;
					}
					continue;
				}
				// Compare live revision after claiming, immediately before network I/O.
				$live_revision = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT revision FROM {$batches} WHERE id=%d AND business_id=%d AND state='preview_ready'",
					$batch_id, $bid
				) );
				if ( $live_revision !== $revision ) {
					$wpdb->query( $wpdb->prepare(
						"UPDATE {$dispatches} SET status='failed',lease_until=NULL,last_error_code='revision_changed'
						WHERE batch_id=%d AND revision=%d AND endpoint_id=%d AND status='sending'",
						$batch_id, $revision, $device_id
					) );
					break;
				}
				// Generic push: no customer address, OTP, point balance,
				// payment URL, secret or booking sensitive detail on lock screen.
				// The link opens the booking only after the person signs in to the admin,
				// where the booking screen re-checks what they may see.
				$payload = array(
					'title' => (string) $preview['title'],
					'body' => (string) $preview['body'],
					'url' => self::link_for( (string) $principal['type'], $booking ),
					'icon' => HVACB_URL . 'assets/images/pwa-192.png',
					'tag' => 'thread-' . $batch_id,
				);
				$acts = self::actions_for( (string) $principal['type'], $booking, $uid );
				if ( $acts ) {
					$with = $payload;
					$with['actions'] = $acts;
					$enc = wp_json_encode( $with, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					if ( is_string( $enc ) && strlen( $enc ) <= 1200 ) { // the push message has a size limit: drop the buttons rather than the alert
						$payload = $with;
					}
				}
				$result = PushTransport::send( $device, $payload );
				$expired = ! empty( $result['expired'] );
				if ( $expired ) { PushDevices::expire( $device_id );
				}
				$retry = ! empty( $result['retry'] );
				$attempts = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT attempts FROM {$dispatches} WHERE business_id=%d AND batch_id=%d
					AND revision=%d AND endpoint_id=%d AND channel='web_push' LIMIT 1",
					$bid, $batch_id, $revision, $device_id
				) );
				// A third failed send must become terminal, not remain queued
				// forever behind an attempts<3 eligibility condition.
				if ( $attempts >= 3 ) { $retry = false;
				}
				$status = ! empty( $result['ok'] ) ? 'handed_off' : ( $retry ? 'queued' : ( $expired ? 'expired' : 'failed' ) );
				$next = gmdate( 'Y-m-d H:i:s', time() + 300 );
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$dispatches} SET status=%s,lease_until=NULL,last_error_code=%s,
					available_at=%s,handed_off_at=IF(%s='handed_off',%s,handed_off_at)
					WHERE business_id=%d AND batch_id=%d AND revision=%d AND
					endpoint_id=%d AND channel='web_push' AND status='sending'",
					$status, (string) ( $result['code'] ?? 'unknown' ), $next, $status, current_time( 'mysql', true ),
					$bid, $batch_id, $revision, $device_id
				) );
				if ( 'queued' === $status ) { $all_done = false;
				}
			}
			if ( $all_done ) {
				$wpdb->query( $wpdb->prepare(
					"UPDATE {$batches} SET state='released',last_released_at=%s
					WHERE id=%d AND business_id=%d AND revision=%d AND state='preview_ready'",
					current_time( 'mysql', true ), $batch_id, $bid, $revision
				) );
			}
		}
	}
}
