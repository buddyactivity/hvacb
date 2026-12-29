<?php
/**
 * Builds the editable MailerPress designs for the customer emails from the same layout the native emails use.
 *
 * One-off and owner-triggered: nothing runs unless the option hvacb_design_seed_pending is set to
 * array( 'run' => 1, 'keys' => array|'all', 'dry' => bool ). It writes only the isolated, unsent transactional
 * draft already linked to each email (block tree, subject, compiled HTML). It sends nothing, approves nothing and
 * activates nothing: the design engines and the owner's approval step decide what goes live. Every dynamic value is a
 * [[HVACB:field]] text token, so the same design works for any client site.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

defined( 'ABSPATH' ) || exit;

final class EmailDesignSeed {

	const FLAG   = 'hvacb_design_seed_pending';
	const RESULT = 'hvacb_design_seed_result';

	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'maybe_run' ), 99 );
	}

	public static function maybe_run(): void {
		$flag = get_option( self::FLAG, null );
		if ( ! is_array( $flag ) || empty( $flag['run'] ) ) {
			return;
		}
		delete_option( self::FLAG );
		try {
			$res = self::run( $flag );
		} catch ( \Throwable $e ) {
			$res = array( 'fatal' => $e->getMessage() );
		}
		update_option( self::RESULT, $res, false );
	}

	private static function t( string $f ): string {
		return '[[HVACB:' . $f . ']]';
	}

	/** @return array<string,array> key => mode (replace|intro), subject, spec */
	public static function specs( array $links ): array {
		$hello = 'Hello ' . self::t( 'customer.name' ) . ',';
		$bk    = self::t( 'terminology.booking' );
		$ref   = self::t( 'booking.reference' );
		$biz   = self::t( 'business.name' );
		$help  = static function ( string $title ) {
			return array( 'title' => $title, 'text' => 'Call us on ' . self::t( 'business.phone' ) . '.' );
		};
		$sign  = 'Warm regards, the ' . $biz . ' team';
		$book  = '' !== $links['book'] ? array( 'url' => $links['book'] ) : array();
		$call  = '' !== $links['call'] ? array( 'url' => $links['call'] ) : array();
		$rows  = array( array( 'Reference', $ref ) );
		$s     = array();

		$rep = static function ( string $subject, array $spec ) use ( $hello, $sign ) {
			return array( 'mode' => 'replace', 'subject' => $subject, 'spec' => $spec + array( 'greeting' => $hello, 'sign' => $sign ) );
		};
		$intro = static function ( string $subject, array $spec ) use ( $hello ) {
			return array( 'mode' => 'intro', 'subject' => $subject, 'spec' => $spec + array( 'greeting' => $hello, 'sign' => '' ) );
		};

		$s['booking.declined'] = $rep( 'We could not take your ' . $bk . ' ' . $ref, array(
			'pill' => array( 'label' => 'Request declined', 'tone' => 'neutral' ), 'headline' => 'We could not take this request',
			'paras' => array( 'Sorry, we could not take your ' . $bk . '. Please contact us and we will do our best to find another option for you.' ),
			'facts' => array( 'title' => 'Details', 'rows' => $rows ), 'button' => $book ? $book + array( 'label' => 'Book another time' ) : array(),
			'help' => $help( 'Prefer to talk it through?' ) ) );
		$s['booking.rescheduled'] = $rep( $bk . ' ' . $ref . ': new time', array(
			'pill' => array( 'label' => 'Time changed', 'tone' => 'warning' ), 'headline' => 'Your appointment time has changed',
			'paras' => array( 'The time of your ' . $bk . ' has changed. Please check the new time below and call us if it does not suit you.' ),
			'highlight' => array( 'label' => 'New time', 'value' => self::t( 'booking.when' ) ),
			'facts' => array( 'title' => 'Details', 'rows' => $rows ), 'button' => $call ? $call + array( 'label' => 'Call us' ) : array(),
			'help' => $help( 'Need a different time?' ) ) );
		$s['booking.cancelled'] = $rep( $bk . ' ' . $ref . ' is cancelled', array(
			'pill' => array( 'label' => 'Cancelled', 'tone' => 'neutral' ), 'headline' => 'Your ' . $bk . ' is cancelled',
			'paras' => array( 'Your ' . $bk . ' has been cancelled. If that comes as a surprise, please call us and we will sort it out.' ),
			'facts' => array( 'title' => 'Details', 'rows' => $rows ), 'button' => $book ? $book + array( 'label' => 'Book again' ) : array(),
			'help' => $help( 'Was this a mistake?' ) ) );
		$s['booking.reminder_24h'] = $rep( 'Reminder: ' . $bk . ' ' . $ref, array(
			'pill' => array( 'label' => 'Reminder', 'tone' => 'info' ), 'headline' => 'Your appointment is coming up',
			'paras' => array( 'This is a reminder about your upcoming appointment. Please check the time below and call us if you need to change it.' ),
			'highlight' => array( 'label' => 'Your appointment', 'value' => self::t( 'booking.when' ) ),
			'facts' => array( 'title' => 'Details', 'rows' => $rows ), 'button' => $call ? $call + array( 'label' => 'Call us' ) : array(),
			'help' => $help( 'Need to change something?' ) ) );
		$s['booking.reminder_same_day'] = $rep( 'Reminder: ' . $bk . ' ' . $ref . ' soon', array(
			'pill' => array( 'label' => 'Reminder', 'tone' => 'info' ), 'headline' => 'We will see you soon',
			'paras' => array( 'This is a reminder about your upcoming appointment. We are looking forward to seeing you. Please check the time below.' ),
			'highlight' => array( 'label' => 'Your appointment', 'value' => self::t( 'booking.when' ) ),
			'facts' => array( 'title' => 'Details', 'rows' => $rows ), 'button' => $call ? $call + array( 'label' => 'Call us' ) : array(),
			'help' => $help( 'Running late or need help?' ) ) );
		$s['booking.completed'] = $rep( 'Thank you for choosing us ' . $ref, array(
			'pill' => array( 'label' => 'Service completed', 'tone' => 'success' ), 'headline' => 'Your service is complete',
			'paras' => array( 'Your ' . $bk . ' has been completed. We hope everything went well, and we are here if you need anything else.' ),
			'facts' => array( 'title' => 'Your visit', 'rows' => $rows ), 'button' => $book ? $book + array( 'label' => 'Book another service' ) : array() ) );

		$ib = static function ( string $pill, string $tone, string $head, string $para ) {
			return array( 'pill' => array( 'label' => $pill, 'tone' => $tone ), 'headline' => $head, 'paras' => array( $para ) );
		};
		$s['booking.invoice']          = $intro( 'Your invoice from ' . $biz, $ib( 'Invoice', 'info', 'Your invoice is ready', 'Thank you for choosing ' . $biz . '. Your invoice for ' . $ref . ' is below.' ) );
		$s['booking.payment_received'] = $intro( 'Payment received by ' . $biz . ' ' . $ref, $ib( 'Payment received', 'success', 'We received your payment', 'Payment received. Thank you for choosing ' . $biz . '. Your payment for ' . $ref . ' is recorded below.' ) );
		$s['booking.payment_due']      = $intro( 'Balance due for ' . $ref, $ib( 'Balance due', 'warning', 'A balance is waiting', 'There is a balance due for ' . $ref . ' with ' . $biz . '. The details are below.' ) );
		$s['booking.payment_failed']   = $intro( 'Your payment did not go through ' . $ref, $ib( 'Payment failed', 'danger', 'Your payment did not go through', 'Your payment did not go through for ' . $ref . '. ' . $biz . ' has listed the details below.' ) );
		$s['booking.refunded']         = $intro( 'Your refund from ' . $biz . ' ' . $ref, $ib( 'Refund issued', 'success', 'Your refund was issued', 'Your refund was issued by ' . $biz . ' for ' . $ref . '. It can take a few days to show in your account.' ) );
		$s['booking.points_earned']    = $intro( 'You earned points at ' . $biz, $ib( 'Points added', 'success', 'You earned points', 'Thank you for your visit. We added rewards to your account for ' . $ref . '.' ) );
		$s['account.welcome']          = $intro( 'Welcome to ' . $biz, $ib( 'Welcome', 'success', 'Welcome, and thank you', 'Thank you for creating your account with ' . $biz . '. Your welcome bonus is below.' ) );
		$s['account.profile_bonus']    = $intro( 'Thanks for completing your profile', $ib( 'Points added', 'success', 'Thanks for finishing your profile', 'We added points to your account as a thank you from ' . $biz . '.' ) );
		$plan = self::t( 'plan.name' );
		$s['plan.activated']     = $intro( 'Your ' . $plan . ' is active', $ib( 'Plan active', 'success', 'Your plan is active', 'Thank you. Your ' . $plan . ' with ' . $biz . ' is ready to use. The details are below.' ) );
		$s['plan.used']          = $intro( 'Your ' . $plan . ' was used', $ib( 'Plan used', 'info', 'Your plan was used', $biz . ' applied your ' . $plan . ' to a visit. The details are below.' ) );
		$s['plan.expiring']      = $intro( 'Your ' . $plan . ' ends soon', $ib( 'Ending soon', 'warning', 'Your plan ends soon', 'Your ' . $plan . ' with ' . $biz . ' is close to its end date. The details are below.' ) );
		$s['plan.expired']       = $intro( 'Your ' . $plan . ' has ended', $ib( 'Plan ended', 'neutral', 'Your plan has ended', 'Your ' . $plan . ' with ' . $biz . ' has ended. The details are below.' ) );
		$s['plan.visit_due']     = $intro( 'Time to book your ' . $plan . ' visit', $ib( 'Visit due', 'info', 'Time to book your visit', 'A visit from your ' . $plan . ' with ' . $biz . ' is due. The details are below.' ) );
		$s['plan.visit_overdue'] = $intro( 'Your ' . $plan . ' visit is overdue', $ib( 'Visit overdue', 'warning', 'Your plan visit is overdue', 'A visit from your ' . $plan . ' with ' . $biz . ' has not been booked yet. The details are below.' ) );
		$s['plan.visit_offer']   = $intro( 'Pick a time for your ' . $plan . ' visit', $ib( 'Choose a time', 'info', 'Pick a time for your visit', $biz . ' has a visit from your ' . $plan . ' due. Choose a time that suits you below.' ) );
		$s['loyalty.points_expiring']  = $intro( 'Your rewards points are about to expire', $ib( 'Expiring soon', 'warning', 'Your points are about to expire', 'Some of your points with ' . $biz . ' will expire soon. The details are below.' ) );
		$s['loyalty.voucher_expiring'] = $intro( 'Your reward is about to expire', $ib( 'Expiring soon', 'warning', 'Your reward is about to expire', 'A reward from ' . $biz . ' is ready to use but will expire soon. The details are below.' ) );
		$s['loyalty.scratch_card']     = $intro( 'You have a scratch card waiting', $ib( 'A gift for you', 'success', 'You have a scratch card waiting', 'A gift from ' . $biz . ' is waiting for you. Open the details below to scratch it.' ) );
		return $s;
	}

	/** Drop empty parts so the layout never prints an empty card. */
	private static function prune( array $s ): array {
		foreach ( array( 'pill', 'button', 'help', 'highlight', 'notice', 'facts' ) as $k ) {
			if ( isset( $s[ $k ] ) && ! $s[ $k ] ) {
				unset( $s[ $k ] );
			}
		}
		return $s;
	}

	public static function run( array $flag ): array {
		global $wpdb;
		$brand = EmailCopy::brand( array() );
		$links = array( 'book' => EmailCopy::link( 'book', array() ), 'call' => EmailCopy::link( 'call', array() ) );
		$specs = self::specs( $links );
		$want  = isset( $flag['keys'] ) && is_array( $flag['keys'] ) ? $flag['keys'] : array_keys( $specs );
		$dry   = ! empty( $flag['dry'] );
		$out   = array( 'dry' => $dry, 'keys' => array() );
		foreach ( $want as $key ) {
			if ( ! isset( $specs[ $key ] ) ) {
				$out['keys'][ $key ] = array( 'status' => 'no_spec' );
				continue;
			}
			$sp     = $specs[ $key ];
			$spec   = self::prune( $sp['spec'] );
			$intro  = 'intro' === $sp['mode'];
			$tree   = EmailKit::tree( $spec, $brand, array( 'intro' => $intro ) );
			$pre    = (string) ( $spec['paras'][0] ?? '' );
			$html   = EmailKit::html( $tree, (string) $sp['subject'], $pre, $intro );
			$ok_key = EmailNativeNonFinancialDesign::supports( $key );
			$issues = $ok_key ? EmailNativeNonFinancialDesign::validate( $key, (string) $sp['subject'], $html ) : array( 'unsupported_key' );
			$id     = EmailNativeNonFinancialDesign::linked_campaign_id( $key );
			$rec    = array( 'status' => 'dry', 'campaign_id' => $id, 'issues' => $issues, 'bytes' => strlen( $html ) );
			if ( ! $dry ) {
				if ( $issues || $id < 1 ) {
					$rec['status'] = 'not_saved';
				} else {
					$table = $wpdb->prefix . 'mailerpress_campaigns';
					$row   = $wpdb->get_row( $wpdb->prepare( "SELECT config FROM {$table} WHERE campaign_id=%d", $id ), ARRAY_A );
					$cfg   = json_decode( (string) ( $row['config'] ?? '' ), true );
					$cfg   = is_array( $cfg ) ? $cfg : array();
					$cfg['campaignSubject'] = (string) $sp['subject'];
					$ok = $wpdb->update( $table, array(
						'subject' => (string) $sp['subject'], 'content_html' => wp_json_encode( $tree ),
						'config' => wp_json_encode( $cfg ), 'updated_at' => current_time( 'mysql' ),
					), array( 'campaign_id' => $id ) );
					update_option( 'mailerpress_batch_' . $id . '_html', $html, false );
					$rec['status'] = false === $ok ? 'db_error' : 'saved';
				}
			}
			$out['keys'][ $key ] = $rec;
		}
		return $out;
	}
}
