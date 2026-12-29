<?php
/**
 * The optional "a gift from us" email. It is separate from issuing the gift: a failed or switched-off email
 * never changes the gift, and a gift is never given again because of an email.
 *
 * It is a personal, transactional notice, so it does not need marketing consent and does not subscribe anyone.
 * It carries no code and no secret: the customer sees the gift in their rewards page. Built with the same
 * branded layout as the other customer emails and sent through wp_mail().
 *
 * Delivery states in reward_grants.notify_state: not_requested, pending, sending, sent, failed. "sent" means the
 * mail transport accepted it, not that it was delivered or read. A claim left in "sending" is not resent
 * automatically; the owner sees it as not confirmed and may resend on purpose.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

use HVACB\Booking\BookingRules;
use HVACB\Core\AuditLog;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\RedemptionStore;
use HVACB\Loyalty\RewardGrantPolicy;
use HVACB\Loyalty\RewardGrantRepository;
use HVACB\Loyalty\ScratchService;
use HVACB\Marketing\CampaignBuilder;
use HVACB\Storefront\Settings as Storefront;
use HVACB\Support\LastSent;

defined( 'ABSPATH' ) || exit;

final class RewardGiftMail {

	const HOOK         = 'hvacb_gift_mail';
	const MAX_AUTO     = 3;
	const UNSURE_AFTER = 900; // seconds in "sending" before the owner is told it is not confirmed

	/** Send the email shortly, outside the request that gave the gift. */
	public static function queue( int $grant_id, int $delay = 30 ): void {
		if ( ! wp_next_scheduled( self::HOOK, array( $grant_id ) ) ) {
			wp_schedule_single_event( time() + max( 30, $delay ), self::HOOK, array( $grant_id ) );
		}
	}

	/** Scheduled entry point. */
	public static function run( $grant_id ): void {
		self::send( (int) $grant_id, false );
	}

	/** Is this claim old enough that nobody knows whether the mail went out? */
	public static function is_unsure( array $grant ): bool {
		return 'sending' === (string) $grant['notify_state'] && (int) strtotime( (string) $grant['updated_at'] . ' UTC' ) < time() - self::UNSURE_AFTER;
	}

	/**
	 * Send, or retry, the email for one given gift.
	 *
	 * @param bool $explicit True when a person asked for it (a resend): any state may be sent again.
	 * @return string sent | failed | skipped
	 */
	public static function send( int $grant_id, bool $explicit ): string {
		$repo = new RewardGrantRepository();
		$g    = $repo->find( $grant_id );
		if ( ! $g || RewardGrantPolicy::STATE_ISSUED !== $g['state'] ) {
			return 'skipped';
		}
		$from = (string) $g['notify_state'];
		$ok_from = $explicit ? array( 'pending', 'failed', 'sent', 'not_requested', 'sending' ) : array( 'pending', 'failed' );
		if ( ! in_array( $from, $ok_from, true ) || ( ! $explicit && 'failed' === $from && (int) $g['notify_attempts'] >= self::MAX_AUTO ) ) {
			return 'skipped';
		}
		if ( ! $repo->claim_notify( $grant_id, $from, 'sending' ) ) {
			return 'skipped'; // another request has it
		}

		$to   = ( new CustomerDirectory() )->contact_email( (int) $g['contact_id'] );
		$user = is_email( $to ) ? get_user_by( 'email', $to ) : false;
		if ( ! is_email( $to ) || BookingRules::is_sentinel( $to ) || ! $user || (int) $user->ID !== (int) $g['wp_user_id'] ) {
			$repo->claim_notify( $grant_id, 'sending', 'failed', array( 'last_error' => 'no_valid_recipient' ) );
			return 'failed';
		}
		$mail = self::build( $g, $user );
		$mail = apply_filters( 'hvacb_gift_email', $mail, $g );
		if ( ! is_array( $mail ) || empty( $mail['subject'] ) || empty( $mail['html'] ) ) {
			$repo->claim_notify( $grant_id, 'sending', 'failed', array( 'last_error' => 'email_not_built' ) );
			return 'failed';
		}
		$accepted = wp_mail( $to, (string) $mail['subject'], (string) $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
		if ( $accepted ) {
			$repo->claim_notify( $grant_id, 'sending', 'sent', array( 'last_error' => '' ) );
			LastSent::mark( 'gift' );
			if ( $explicit ) {
				AuditLog::record( 'gift_email_resent', 'A gift email was sent again on request.', array( 'grant' => $grant_id ), 'reward_grant', $grant_id );
			}
			return 'sent';
		}
		$attempts = (int) $g['notify_attempts'] + 1;
		$repo->claim_notify( $grant_id, 'sending', 'failed', array( 'last_error' => 'transport_refused', 'notify_attempts' => $attempts ) );
		if ( ! $explicit && $attempts < self::MAX_AUTO ) {
			self::queue( $grant_id, 300 * $attempts );
		}
		return 'failed';
	}

	/**
	 * Words and layout for one gift. Everything from the owner or the customer record is escaped.
	 *
	 * @return array{subject:string,html:string}
	 */
	private static function build( array $g, \WP_User $user ): array {
		$brand = CampaignBuilder::brand();
		$biz   = (string) $brand['name'];
		$snap  = json_decode( (string) $g['snapshot'], true );
		$snap  = is_array( $snap ) ? $snap : array();
		$draft = isset( $snap['draft'] ) ? (array) $snap['draft'] : array();
		$name  = trim( (string) $user->first_name );
		$name  = '' !== $name ? $name : (string) $user->display_name;

		$scratch = RewardGrantPolicy::DELIVERY_SCRATCH === (string) $g['delivery'];
		$points  = RewardGrantPolicy::KIND_POINTS === $g['kind'];
		$n      = (int) ( $draft['points'] ?? 0 );
		/* translators: %s: number of points */
		$what   = $points ? sprintf( _n( '%s point', '%s points', $n, 'hvacb' ), number_format_i18n( $n ) ) : (string) ( $snap['label'] ?? '' );

		$subject = sprintf( /* translators: %s: business name */ __( 'A gift from %s', 'hvacb' ), $biz );
		$p       = 'style="margin:0 0 14px;font-size:16px;line-height:1.55"';
		$html    = '<p ' . $p . '>' . esc_html( sprintf( /* translators: %s: customer first name */ __( 'Hi %s,', 'hvacb' ), $name ) ) . '</p>';
		if ( $scratch ) {
			// A surprise: the prize is not named anywhere before the card is opened.
			$html .= '<p ' . $p . '>' . esc_html( sprintf( /* translators: %s: business name */ __( '%s has left a scratch card in your account.', 'hvacb' ), $biz ) ) . '</p>';
		} else {
			$html .= '<p ' . $p . '>' . esc_html( sprintf( /* translators: %s: business name */ __( '%s has added a gift to your account:', 'hvacb' ), $biz ) ) . ' <strong>' . esc_html( $what ) . '</strong></p>';
		}
		$msg     = (string) ( $g['public_message'] ?? '' );
		if ( '' !== $msg ) {
			$html .= '<p ' . $p . ' ><em>' . nl2br( esc_html( $msg ) ) . '</em></p>';
		}
		if ( $scratch ) {
			$card = ScratchService::manual_card( (string) $g['grant_key'] );
			$html .= '<p ' . $p . '>' . esc_html__( 'Open your rewards page to scratch it and see what you have won.', 'hvacb' ) . '</p>';
			if ( $card ) {
				$html .= '<p ' . $p . '>' . esc_html( sprintf( /* translators: %s: date */ __( 'If you do not open it, it opens by itself on %s and the gift is added to your account.', 'hvacb' ), wp_date( get_option( 'date_format' ), (int) strtotime( (string) $card['expires_at'] . ' UTC' ) ) ) ) . '</p>';
			}
		} elseif ( $points ) {
			$html .= '<p ' . $p . '>' . esc_html__( 'The points are already in your balance.', 'hvacb' ) . '</p>';
		} else {
			$html .= '<p ' . $p . '>' . esc_html__( 'It will be applied to your next booking automatically.', 'hvacb' ) . '</p>';
			$row   = ( new RedemptionStore() )->find_by_key( RewardGrantPolicy::voucher_key( (string) $g['grant_key'] ) );
			$data  = $row ? json_decode( (string) $row['data'], true ) : array();
			$until = is_array( $data ) ? (string) ( $data['expires_at'] ?? '' ) : '';
			if ( '' !== $until ) {
				$html .= '<p ' . $p . '>' . esc_html( sprintf( /* translators: %s: date */ __( 'Please use it by %s.', 'hvacb' ), wp_date( get_option( 'date_format' ), (int) strtotime( $until . ' UTC' ) ) ) ) . '</p>';
			}
		}
		$link  = (string) Storefront::page_url( 'rewards' );
		$color = '' !== (string) ( $brand['color'] ?? '' ) ? (string) $brand['color'] : '#1a56db';
		if ( '' !== $link ) {
			$html .= '<p style="margin:22px 0 4px"><a href="' . esc_url( $link ) . '" style="display:inline-block;background:' . esc_attr( $color ) . ';color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:8px;font-weight:600">' . esc_html__( 'See my rewards', 'hvacb' ) . '</a></p>';
		}
		return array( 'subject' => $subject, 'html' => TransactionalLayout::wrap( $brand, $subject, $html ) );
	}
}
