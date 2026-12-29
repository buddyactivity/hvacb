<?php
/**
 * "Results are out": an informational notice to a customer who qualified for a challenge round but was not
 * selected. Winners get the gift email instead, so nobody gets two.
 *
 * It tells the customer about their own entry. It carries no offer, no discount and no marketing content, and it
 * never subscribes anyone. The owner approved it for the challenge when activating it (recorded in the audit log),
 * and the round's frozen snapshot says whether it is on. Every send re-checks the address at the moment it goes:
 * a real, verified customer account whose email matches the contact, never a placeholder address.
 *
 * One email per customer per round: the entry's mail_state is claimed pending -> sending in one conditional
 * update, so two workers cannot both send. Failures retry a bounded number of times, then stop.
 * "sent" means the mail transport accepted it, not that it was delivered or read.
 *
 * @package HVACB
 */

namespace HVACB\Notifications;

use HVACB\Booking\BookingRules;
use HVACB\Challenges\ChallengeStore;
use HVACB\Growth\CustomerDirectory;
use HVACB\Identity\PortalCustomer;
use HVACB\Marketing\CampaignBuilder;
use HVACB\Storefront\Settings as Storefront;

defined( 'ABSPATH' ) || exit;

final class ChallengeResultsMail {
	const MAX_ATTEMPTS = 3;

	/** Send up to $limit notices. Returns how many are still waiting after this run. */
	public static function run_batch( ChallengeStore $store, int $limit = 25 ): int {
		$pending = $store->entries_to_notify( $limit );
		foreach ( $pending as $e ) {
			self::send_one( $store, $e );
		}
		return count( $store->entries_to_notify( 1 ) );
	}

	private static function send_one( ChallengeStore $store, array $e ): void {
		$id = (int) $e['id'];
		if ( ! $store->claim_entry_mail( $id, 'pending', 'sending' ) ) {
			return; // another worker has it
		}
		$round = $store->round( (int) $e['round_id'] );
		$snap  = $round ? json_decode( (string) $round['snapshot'], true ) : null;
		if ( ! is_array( $snap ) || 'qualified' !== (string) ( $snap['results_email'] ?? 'off' ) || empty( $snap['approved_by'] ) ) {
			$store->claim_entry_mail( $id, 'sending', 'skipped' ); // not switched on, or never approved by an owner
			return;
		}
		$to   = ( new CustomerDirectory() )->contact_email( (int) $e['contact_id'] );
		$user = is_email( $to ) && ! BookingRules::is_sentinel( $to ) ? PortalCustomer::for_email( $to ) : null;
		if ( ! $user || (int) $user['contact_id'] !== (int) $e['contact_id'] ) {
			$store->claim_entry_mail( $id, 'sending', 'skipped' ); // no verified customer account at this address
			return;
		}
		$mail = self::build( $snap, $user );
		$ok   = wp_mail( $to, $mail['subject'], $mail['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
		if ( $ok ) {
			$store->claim_entry_mail( $id, 'sending', 'sent' );
			return;
		}
		$tries = (int) $e['mail_attempts'] + 1;
		$store->claim_entry_mail( $id, 'sending', $tries >= self::MAX_ATTEMPTS ? 'failed' : 'pending', array( 'mail_attempts' => $tries ) );
	}

	private static function build( array $snap, array $user ): array {
		$brand = CampaignBuilder::brand();
		$biz   = (string) $brand['name'];
		$name  = trim( (string) ( $user['user']->first_name ?? '' ) );
		$name  = '' !== $name ? $name : (string) ( $user['user']->display_name ?? '' );
		$title = (string) $snap['name'];
		/* translators: 1: challenge name */
		$subject = sprintf( __( 'Results are out: %s', 'hvacb' ), $title );
		$p       = 'style="margin:0 0 14px;font-size:16px;line-height:1.55"';
		$html    = '<p ' . $p . '>' . esc_html( sprintf( /* translators: %s: customer first name */ __( 'Hi %s,', 'hvacb' ), $name ) ) . '</p>';
		$html   .= '<p ' . $p . '>' . esc_html( sprintf( /* translators: 1: challenge name, 2: business name */ __( 'The results of "%1$s" at %2$s are out. You took part and qualified, but you were not one of the winners this time. Thank you for taking part.', 'hvacb' ), $title, $biz ) ) . '</p>';
		if ( ! empty( $snap['show_names'] ) ) {
			$html .= '<p ' . $p . '>' . esc_html__( 'You can see the winners, with names partly hidden, on your account page.', 'hvacb' ) . '</p>';
		}
		$link  = (string) Storefront::page_url( 'rewards' );
		$color = '' !== (string) ( $brand['color'] ?? '' ) ? (string) $brand['color'] : '#1a56db';
		if ( '' !== $link ) {
			$html .= '<p style="margin:22px 0 4px"><a href="' . esc_url( $link ) . '" style="display:inline-block;background:' . esc_attr( $color ) . ';color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:8px;font-weight:600">' . esc_html__( 'See the results', 'hvacb' ) . '</a></p>';
		}
		$html .= '<p style="margin:18px 0 0;font-size:13px;color:#6b7280">' . esc_html__( 'You are getting this because you qualified for this challenge. It is a notice about your own entry, not an advertisement.', 'hvacb' ) . '</p>';
		return array( 'subject' => $subject, 'html' => TransactionalLayout::wrap( $brand, $subject, $html ) );
	}
}
