<?php
namespace HVACB\Notifications;

use HVACB\Booking\BookingRules;
use HVACB\Marketing\CampaignBuilder;
use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as Storefront;

defined( 'ABSPATH' ) || exit;

/** Tells a customer a new scratch card is waiting. Transactional: they earned it. The prize is never named, only that there is one. */
final class RewardCardEmail {
	/** @param array $card name, expires (formatted date) @return array{subject:string,html:string,spec:array} html is an EmailKit fragment */
	public static function build( array $card, array $v ): array {
		$mail = EmailCopy::card( $card, $v );
		return array( 'subject' => $mail['subject'], 'html' => EmailKit::fragment( $mail['spec'], EmailCopy::brand( $v ) ), 'spec' => $mail['spec'] );
	}

	public static function send( int $user_id, array $card ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) || BookingRules::is_sentinel( $user->user_email ) ) { return false;
		}
		$mail = self::build( $card, array( 'name' => $user->display_name, 'business' => Brand::get()['name'], 'link' => Storefront::page_url( 'rewards' ) ) );
		$mail = apply_filters( 'hvacb_reward_card_email', $mail, $card, $user );
		if ( ! is_array( $mail ) ) { return false;
		}
		$html = TransactionalLayout::wrap( CampaignBuilder::brand(), $mail['subject'], $mail['html'] );
		// An approved MailerPress design may add an introduction; the whole native message stays below it.
		$facts   = array( 'name' => $user->display_name, 'business' => Brand::get()['name'], 'link' => Storefront::page_url( 'rewards' ) );
		$wrapped = apply_filters( 'hvacb_reward_card_email_wrapped', array( 'subject' => $mail['subject'], 'html' => $html ), $card, $facts );
		if ( is_array( $wrapped ) && is_string( $wrapped['html'] ?? null ) && '' !== trim( $wrapped['html'] ) ) { $html = $wrapped['html'];
		}
		if ( wp_mail( $user->user_email, $mail['subject'], $html, array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
			\HVACB\Support\LastSent::mark( 'loyalty:reward_card' );
			return true;
		}
		return false;
	}
}
