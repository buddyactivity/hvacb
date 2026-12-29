<?php
namespace HVACB\Notifications;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: the two expiry warnings. points = unused points are about to expire; vouchers = one or more vouchers are about to expire. */
final class ExpiryEmail {
	const KINDS = array( 'points', 'vouchers' );

	/** @param array $v name, business, link, date (points), points_text (points), vouchers (list of label + date) @return array{subject:string,html:string,spec:array}|null html is an EmailKit fragment */
	public static function build( string $kind, array $v ): ?array {
		$mail = EmailCopy::expiry( $kind, $v );
		if ( ! $mail ) {
			return null;
		}
		return array( 'subject' => $mail['subject'], 'html' => EmailKit::fragment( $mail['spec'], EmailCopy::brand( $v ) ), 'spec' => $mail['spec'] );
	}
}
