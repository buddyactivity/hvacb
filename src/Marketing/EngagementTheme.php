<?php
/**
 * Which soft colour family a customer email category or a campaign belongs to.
 *
 * Presentation only. It returns a CSS class name (hve-fam--blue and so on) that the Customer
 * engagement stylesheet turns into a tint, a line colour and a button gradient. An unknown
 * category or campaign falls back to Slate, so adding a feature never breaks a screen.
 * Green is never a family: it is reserved for "done" (ticked, on, live, updated).
 *
 * @package HVACB
 */

namespace HVACB\Marketing;

defined( 'ABSPATH' ) || exit;

final class EngagementTheme {

	const FALLBACK = 'slate';

	/** Campaign key => family. */
	const CAMPAIGNS = array(
		'winback'              => 'rose',
		'vip'                  => 'rose',
		'referrals'            => 'rose',
		'repeat_bookings'      => 'rose',
		'reviews'              => 'rose',
		'welcome'              => 'purple',
		'first_thanks'         => 'purple',
		'second_nudge'         => 'purple',
		'anniversary'          => 'purple',
		'promotions'           => 'blue',
		'service_announcement' => 'blue',
		'occasions'            => 'blue',
	);

	/** Campaign group heading and the order groups appear in. */
	const CAMPAIGN_GROUPS = array(
		'rose'   => array( 'winback', 'vip', 'referrals', 'repeat_bookings', 'reviews' ),
		'purple' => array( 'welcome', 'first_thanks', 'second_nudge', 'anniversary' ),
		'blue'   => array( 'promotions', 'service_announcement', 'occasions' ),
	);

	/** Family for a customer email category, by what its name talks about. */
	public static function for_email_group( string $title ): string {
		$t = strtolower( $title );
		$map = array(
			'reminder' => 'apricot',
			'follow'   => 'apricot',
			'booking'  => 'blue',
			'appointment' => 'blue',
			'loyalty'  => 'purple',
			'reward'   => 'purple',
			'points'   => 'purple',
			'payment'  => 'gold',
			'invoice'  => 'gold',
			'plan'     => 'rose',
			'package'  => 'rose',
			'identity' => 'slate',
			'security' => 'slate',
			'account'  => 'slate',
		);
		foreach ( $map as $word => $family ) {
			if ( false !== strpos( $t, $word ) ) {
				return $family;
			}
		}
		return self::FALLBACK;
	}

	public static function for_campaign( string $key ): string {
		return self::CAMPAIGNS[ $key ] ?? self::FALLBACK;
	}

	/** The class to put on an element so it takes a family's colours. */
	public static function css( string $family ): string {
		$ok = array( 'blue', 'purple', 'gold', 'rose', 'apricot', 'slate' );
		return 'hve-fam--' . ( in_array( $family, $ok, true ) ? $family : self::FALLBACK );
	}
}
