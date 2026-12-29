<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: the two rewards-account emails. welcome = the welcome bonus was added; profile_bonus = the profile bonus was added. */
final class AccountEmail {
	const KINDS = array( 'welcome', 'profile_bonus' );
	const TYPES = array( 'account_created' => 'welcome', 'profile_completed' => 'profile_bonus' );

	/** @param array $v name, business, points_text, balance_text, link, custom @return array{subject:string,html:string,spec:array}|null html is an EmailKit fragment */
	public static function build( string $kind, array $v ): ?array {
		$mail = EmailCopy::account( $kind, $v );
		if ( ! $mail ) {
			return null;
		}
		return array( 'subject' => $mail['subject'], 'html' => EmailKit::fragment( $mail['spec'], EmailCopy::brand( $v ) ), 'spec' => $mail['spec'] );
	}
}
