<?php
namespace HVACB\Notifications;

use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as StorefrontSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Business-level action links an email design may use for its button.
 *
 * The designer receives the exact URLs and may put them in a link. Validation accepts
 * a link only if it is a page of this site or exactly one of these URLs, so nothing
 * else can be introduced. Per-booking links (manage, reschedule, pay, calendar) stay
 * in the native message and are not available here.
 */
final class EmailActionLinks {
	/** @return array<string,array{url:string,label:string,use_for:string}> only links that are really configured */
	public static function kit(): array {
		$brand = Brand::get();
		$kit   = array();
		$digits = preg_replace( '/[^0-9+]/', '', (string) ( $brand['phone'] ?? '' ) );
		if ( is_string( $digits ) && strlen( preg_replace( '/\D/', '', $digits ) ) >= 7 ) {
			$kit['call'] = array( 'url' => 'tel:' . $digits, 'label' => 'Call us',
				'use_for' => 'Reminders, changes, problems and anything urgent. Show the phone number as text next to the button.' );
		}
		$dir = Brand::directions();
		if ( '' !== $dir && 0 === strpos( $dir, 'https://' ) ) {
			$kit['directions'] = array( 'url' => $dir, 'label' => 'Get directions',
				'use_for' => 'Only when the customer comes to the business location. Not for visits at the customer address.' );
		}
		$book = StorefrontSettings::page_url( 'home' );
		if ( '' !== $book ) {
			$kit['book'] = array( 'url' => $book, 'label' => 'Book another service',
				'use_for' => 'After a completed visit, after a decline or cancellation, and in plan emails.' );
		}
		$rewards = StorefrontSettings::page_url( 'rewards' );
		if ( '' !== $rewards ) {
			$kit['rewards'] = array( 'url' => $rewards, 'label' => 'View your rewards',
				'use_for' => 'Points and welcome emails only.' );
		}
		$plans = StorefrontSettings::page_url( 'plans' );
		if ( '' !== $plans ) {
			$kit['plans'] = array( 'url' => $plans, 'label' => 'View service plans',
				'use_for' => 'Plan expiring and expired emails only.' );
		}
		$kit['website'] = array( 'url' => home_url( '/' ), 'label' => 'Visit our website',
			'use_for' => 'Last resort. Never the main button of an event email.' );
		return $kit;
	}

	public static function is_kit_url( string $url ): bool {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		foreach ( self::kit() as $row ) {
			if ( $row['url'] === $url ) { return true;
			}
		}
		return false;
	}
}
