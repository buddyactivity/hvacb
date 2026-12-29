<?php
namespace HVACB\Marketing;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/** Pure: the owner's switches for what HVACB hands to MailerPress. All default on. */
final class MarketingSwitches {
	/** key => [label, help] */
	const KEYS = array(
		'sync'        => array( 'Send customers to your marketing list', 'Keeps one marketing contact per customer email with tags and details for your campaigns. Off: nothing is sent or updated, and the offers box disappears from the booking sheet.' ),
		'offers_box'  => array( 'Show "Send me offers" on the booking sheet', 'An unticked box. Customers who tick it get a confirmation email once. Nobody is signed up without it.' ),
		'renewal_tag' => array( 'Mark customers who are due a plan renewal', 'Adds the renewal tag so your email campaign can offer a new plan. It is removed when they renew.' ),
	);

	public static function clean( $saved ): array {
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( array_keys( self::KEYS ) as $k ) {
			$out[ $k ] = isset( $saved[ $k ] ) ? ( empty( $saved[ $k ] ) ? 0 : 1 ) : 1;
		}
		return $out;
	}

	/** From a submitted form: an unticked box means off. */
	public static function from_form( $post ): array {
		$post = is_array( $post ) ? $post : array();
		$out  = array();
		foreach ( array_keys( self::KEYS ) as $k ) {
			$out[ $k ] = empty( $post[ $k ] ) ? 0 : 1;
		}
		return $out;
	}
}
