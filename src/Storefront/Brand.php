<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Who the storefront says it is. Name, logo and address come from FluentCart's store settings
 * (the one place the owner already enters them); phone, map link, WhatsApp and the "area" line
 * are the public contact details kept in the storefront settings. Store-setting keys are
 * verified in the G2 staging run.
 */
final class Brand {
	/** Option holding the Instagram profile link (HVACB > Business profile). */
	const INSTAGRAM_OPTION = 'hvacb_instagram_url';

	/** A logo at least this much wider than it is tall is treated as a wordmark: shown alone, the name is not repeated beside it. */
	const WIDE_RATIO = 2.0;

	private static $memo = null;

	/** Width divided by height of an uploaded image, 0 when it is not known. */
	public static function logo_ratio( int $attachment_id ): float {
		if ( $attachment_id <= 0 ) {
			return 0.0;
		}
		$m = wp_get_attachment_metadata( $attachment_id );
		$w = is_array( $m ) ? (int) ( $m['width'] ?? 0 ) : 0;
		$h = is_array( $m ) ? (int) ( $m['height'] ?? 0 ) : 0;
		return ( $w > 0 && $h > 0 ) ? round( $w / $h, 2 ) : 0.0;
	}

	public static function get(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}
		$store = get_option( 'fluent_cart_store_settings', array() );
		$store = is_array( $store ) ? $store : array();
		$p     = Settings::get( 'profile', array() );
		// Phone and email are kept once, in the Business profile; the storefront copy is only a fallback.
		$biz        = \HVACB\Core\BusinessContext::get();
		$biz_phone  = trim( (string) $biz->getPhone() );
		$biz_email  = trim( (string) $biz->getEmail() );

		$name = trim( $biz->getName() ) ?: trim( (string) ( $store['store_name'] ?? '' ) );
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}
		$logo        = '';
		$logo_id     = 0;
		$biz_logo_id = (int) get_option( 'hvacb_business_logo_id', 0 ); // the logo chosen in Business profile comes first
		if ( $biz_logo_id ) {
			$logo    = (string) wp_get_attachment_image_url( $biz_logo_id, 'medium' );
			$logo_id = '' !== $logo ? $biz_logo_id : 0;
		}
		if ( '' === $logo && ! empty( $store['store_logo'] ) ) {
			$logo    = is_array( $store['store_logo'] ) ? (string) ( $store['store_logo']['url'] ?? '' ) : (string) $store['store_logo'];
			$logo_id = '' !== $logo ? (int) attachment_url_to_postid( $logo ) : 0;
		}
		if ( '' === $logo && has_custom_logo() ) {
			$custom_id = (int) get_theme_mod( 'custom_logo' );
			$logo      = (string) wp_get_attachment_image_url( $custom_id, 'medium' );
			$logo_id   = '' !== $logo ? $custom_id : 0;
		}
		$ratio = '' !== $logo ? self::logo_ratio( $logo_id ) : 0.0;
		$wide  = $ratio >= self::WIDE_RATIO;
		if ( $wide ) {
			// A wordmark is shown wide, so the small "medium" copy would look soft; use the full image when it is a sensible size.
			$meta = wp_get_attachment_metadata( $logo_id );
			$full = ( is_array( $meta ) && (int) ( $meta['width'] ?? 0 ) <= 1000 ) ? (string) wp_get_attachment_image_url( $logo_id, 'full' ) : '';
			if ( '' !== $full ) {
				$logo = $full;
			}
		}
		$address = implode( ', ', array_filter( array_map( 'trim', array(
			(string) ( $store['store_address1'] ?? '' ), (string) ( $store['store_address2'] ?? '' ),
			(string) ( $store['store_city'] ?? '' ), (string) ( $store['store_state'] ?? '' ), (string) ( $store['store_postcode'] ?? '' ),
		) ) ) );
		if ( '' !== trim( $biz->getAddress() ) ) { // the address in Business profile comes first
			$address = implode( ', ', array_filter( array_map( 'trim', array( $biz->getAddress(), $biz->getAddressLine2(), $biz->getCity(), $biz->getState(), $biz->getPostalCode() ) ) ) );
		}
		return self::$memo = array(
			'name'     => $name,
			'logo'     => $logo,
			'logo_ratio' => $ratio,
			'logo_wide'  => $wide,
			'initial'  => function_exists( 'mb_substr' ) ? mb_strtoupper( mb_substr( $name, 0, 1 ) ) : strtoupper( substr( $name, 0, 1 ) ),
			'phone'    => $biz_phone ?: (string) ( $p['phone'] ?? '' ),
			'whatsapp' => (string) ( $p['whatsapp'] ?? '' ),
			'email'    => $biz_email ?: (string) ( $p['email'] ?? '' ) ?: (string) ( $store['store_email'] ?? '' ),
			'address'  => $address,
			'area'     => (string) ( $p['area'] ?? '' ),
			'map_url'  => (string) ( $p['map_url'] ?? '' ),
			'review_url' => \HVACB\Reputation\Settings::google_url(),
			'instagram_url' => esc_url_raw( (string) get_option( self::INSTAGRAM_OPTION, '' ) ),
			'about'    => (string) ( $p['about'] ?? '' ),
		);
	}

	/** Directions link: the owner's map link, else a map search for the address. */
	public static function directions(): string {
		$b = self::get();
		if ( $b['map_url'] ) {
			return $b['map_url'];
		}
		return $b['address'] ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $b['address'] ) : '';
	}
}
