<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRules;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\PointsExpiry;
use HVACB\Loyalty\Services;
use HVACB\Marketing\CampaignBuilder;
use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Warns customers before their points or a voucher expire. Daily, once per expiry:
 * points are marked with the time of the customer's last activity (a new activity period can warn again),
 * vouchers with a warned_at stamp in their own data. Transactional, so no marketing consent is needed.
 * The owner sets how many days ahead (0 = no warnings).
 */
final class ExpiryReminders {
	const HOOK = 'hvacb_expiry_reminders_daily';
	const META = 'hvacb_expiry_warned_points';

	public static function register(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow 03:40' ), 'daily', self::HOOK );
		}
	}

	/** @return int emails sent */
	public static function run( $now = 0 ): int {
		if ( ! RewardsService::enabled() ) { return 0;
		}
		$cfg  = RewardsService::configuration();
		$warn = (int) $cfg['expiry_warning_days'];
		if ( $warn < 1 ) { return 0;
		}
		$now = $now ? (int) $now : time();
		return self::points( (int) $cfg['points_expiry_days'], $warn, $now ) + self::vouchers( $warn, $now );
	}

	private static function points( int $days, int $warn, int $now ): int {
		if ( $days < 1 ) { return 0;
		}
		$warn = min( $warn, $days );
		$sent = 0;
		foreach ( PointsExpiry::inactive( $now - ( $days - $warn ) * DAY_IN_SECONDS, $now - $days * DAY_IN_SECONDS ) as $r ) {
			$uid  = (int) $r['user_id'];
			$last = (int) $r['last'];
			if ( (int) get_user_meta( $uid, self::META, true ) === $last ) { continue;
			}
			$bal  = (int) Services::ledger()->balance( $uid );
			$user = get_userdata( $uid );
			if ( $bal < 1 || ! $user ) { continue;
			}
			update_user_meta( $uid, self::META, $last ); // claim first: never twice for this period
			if ( self::send( 'points', $user, array(
				'points_text' => $bal . ' ' . strtolower( RewardsService::point_label( $bal ) ),
				'date'        => wp_date( 'j M Y', $last + $days * DAY_IN_SECONDS ),
			) ) ) {
				$sent++;
			} else {
				delete_user_meta( $uid, self::META ); // let a later run try again
			}
		}
		return $sent;
	}

	private static function vouchers( int $warn, int $now ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'hvacb_growth_redemptions';
		$rows  = $wpdb->get_results( "SELECT id, wp_user_id, reward_label, data FROM {$table} WHERE status = 'issued' AND wp_user_id > 0 ORDER BY id ASC LIMIT 500", ARRAY_A ) ?: array();
		$by    = array();
		foreach ( $rows as $r ) {
			$d  = json_decode( (string) $r['data'], true );
			$d  = is_array( $d ) ? $d : array();
			$at = (string) ( $d['expires_at'] ?? '' );
			if ( '' === $at || ! empty( $d['warned_at'] ) ) { continue;
			}
			$ts = (int) strtotime( $at . ' UTC' );
			if ( $ts <= $now || $ts > $now + $warn * DAY_IN_SECONDS ) { continue;
			}
			$by[ (int) $r['wp_user_id'] ][] = array( 'id' => (int) $r['id'], 'label' => (string) $r['reward_label'], 'date' => wp_date( 'j M Y', $ts ), 'data' => $d );
		}
		$sent = 0;
		foreach ( $by as $uid => $list ) {
			$user = get_userdata( $uid );
			if ( ! $user ) { continue;
			}
			if ( self::send( 'vouchers', $user, array( 'vouchers' => $list ) ) ) {
				foreach ( $list as $v ) {
					$v['data']['warned_at'] = gmdate( 'Y-m-d H:i:s', $now );
					$wpdb->update( $table, array( 'data' => wp_json_encode( $v['data'] ) ), array( 'id' => $v['id'] ) );
				}
				$sent++;
			}
		}
		return $sent;
	}

	private static function send( string $kind, $user, array $vars ): bool {
		if ( ! is_email( $user->user_email ) || BookingRules::is_sentinel( $user->user_email ) ) { return false;
		}
		$mail = ExpiryEmail::build( $kind, $vars + array( 'name' => $user->display_name, 'business' => Brand::get()['name'], 'link' => Storefront::page_url( 'rewards' ) ) );
		$mail = $mail ? apply_filters( 'hvacb_expiry_email', $mail, $kind, $user ) : null;
		if ( ! is_array( $mail ) ) { return false;
		}
		$html = TransactionalLayout::wrap( CampaignBuilder::brand(), $mail['subject'], $mail['html'] );
		// An approved MailerPress design may add an introduction; the whole native message stays below it.
		$facts   = $vars + array( 'name' => $user->display_name, 'business' => Brand::get()['name'], 'link' => Storefront::page_url( 'rewards' ) );
		$wrapped = apply_filters( 'hvacb_expiry_email_wrapped', array( 'subject' => $mail['subject'], 'html' => $html ), $kind, $facts );
		if ( is_array( $wrapped ) && is_string( $wrapped['html'] ?? null ) && '' !== trim( $wrapped['html'] ) ) { $html = $wrapped['html'];
		}
		if ( wp_mail( $user->user_email, $mail['subject'], $html, array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
			\HVACB\Support\LastSent::mark( 'loyalty:expiry_' . $kind );
			return true;
		}
		return false;
	}
}
