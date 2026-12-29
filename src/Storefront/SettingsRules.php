<?php
namespace HVACB\Storefront;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: the shape of the storefront settings and how a posted form is cleaned.
 * Colours: the owner picks a palette; fine-tuned colours are stored only where they differ
 * from it. Choosing a different palette clears the fine-tuning.
 */
final class SettingsRules {
	const SECTIONS    = array( 'rewards', 'offers', 'featured', 'combos', 'plans', 'services' );
	const PAGES       = array( 'home', 'about', 'rewards', 'plans', 'contact' );
	const MAX_LOGOS   = 24;
	const DEFAULT_PLATFORM_LABEL = 'Get This for Your Business';

	public static function defaults() {
		return array(
			'palette'        => Palettes::DEFAULT_KEY,
			'overrides'      => array(),
			'sections'       => array_fill_keys( self::SECTIONS, 1 ),
			'platform_show'  => 1,     // the "Get This for Your Business" link in the More menu
			'platform_url'   => '',    // empty = HVACB's own default landing page
			'platform_label' => self::DEFAULT_PLATFORM_LABEL,
			'page_ids'       => array_fill_keys( self::PAGES, 0 ),
			'low_stock'      => 5,     // "Only N left" at or below this many (0 = never)
			'hours'          => HoursRules::defaults(),
			'profile'        => array( 'phone' => '', 'whatsapp' => '', 'email' => '', 'map_url' => '', 'area' => '', 'about' => '' ),
			'client_logos'   => array(),  // [{id: attachment id, name}]
		);
	}

	public static function text( $v, $max = 120 ) {
		$v = trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $v ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	public static function url( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v || strlen( $v ) > 500 || ! preg_match( '#^https?://#i', $v ) ) {
			return '';
		}
		return false === filter_var( $v, FILTER_VALIDATE_URL ) ? '' : $v;
	}

	public static function phone( $v ) {
		return substr( trim( preg_replace( '/[^0-9+()\-. ]/', '', (string) $v ) ), 0, 30 );
	}

	/** Saved settings completed with defaults. */
	public static function merge( $saved ) {
		$d = self::defaults();
		if ( ! is_array( $saved ) ) {
			return $d;
		}
		$out            = $d;
		$out['palette'] = Palettes::valid_key( $saved['palette'] ?? $d['palette'] );
		$out['overrides'] = self::diff( (array) ( $saved['overrides'] ?? array() ), $out['palette'] );
		foreach ( self::SECTIONS as $k ) {
			if ( isset( $saved['sections'] ) && is_array( $saved['sections'] ) && array_key_exists( $k, $saved['sections'] ) ) {
				$out['sections'][ $k ] = empty( $saved['sections'][ $k ] ) ? 0 : 1;
			}
		}
		foreach ( self::PAGES as $k ) {
			$out['page_ids'][ $k ] = max( 0, (int) ( $saved['page_ids'][ $k ] ?? 0 ) );
		}
		$out['platform_show']  = array_key_exists( 'platform_show', $saved ) && empty( $saved['platform_show'] ) ? 0 : 1;
		$out['platform_url']   = self::url( $saved['platform_url'] ?? '' );
		$label                 = self::text( $saved['platform_label'] ?? '', 60 );
		$out['platform_label'] = '' !== $label ? $label : $d['platform_label'];
		$out['low_stock']      = isset( $saved['low_stock'] ) ? max( 0, min( 999, (int) $saved['low_stock'] ) ) : $d['low_stock'];
		$out['hours']          = HoursRules::merge( $saved['hours'] ?? null );
		$out['profile']        = self::profile( (array) ( $saved['profile'] ?? array() ), $d['profile'] );
		$out['client_logos']   = self::logos( $saved['client_logos'] ?? array() );
		return $out;
	}

	/** Clean a posted form on top of the current settings; anything not posted stays as it was. */
	public static function sanitize( array $in, array $current ) {
		$cur = self::merge( $current );
		if ( isset( $in['palette'] ) ) {
			$new = Palettes::valid_key( $in['palette'] );
			if ( $new !== $cur['palette'] ) {
				$cur['palette']   = $new;
				$cur['overrides'] = array();
			}
		}
		if ( isset( $in['colors'] ) && is_array( $in['colors'] ) ) {
			$merged = array_merge( Palettes::colors( $cur['palette'] ), $cur['overrides'] );
			foreach ( Palettes::roles() as $role ) {
				if ( isset( $in['colors'][ $role ] ) && Palettes::valid_hex( $in['colors'][ $role ] ) ) {
					$merged[ $role ] = strtoupper( $in['colors'][ $role ] );
				}
			}
			$cur['overrides'] = self::diff( $merged, $cur['palette'] );
		}
		if ( isset( $in['sections'] ) && is_array( $in['sections'] ) ) {
			foreach ( self::SECTIONS as $k ) {
				$cur['sections'][ $k ] = empty( $in['sections'][ $k ] ) ? 0 : 1;
			}
		}
		if ( isset( $in['platform_show'] ) ) {
			$cur['platform_show'] = empty( $in['platform_show'] ) ? 0 : 1;
		}
		if ( isset( $in['platform_url'] ) ) {
			$cur['platform_url'] = self::url( $in['platform_url'] );
		}
		if ( isset( $in['platform_label'] ) ) {
			$label = self::text( $in['platform_label'], 60 );
			$cur['platform_label'] = '' !== $label ? $label : self::DEFAULT_PLATFORM_LABEL;
		}
		if ( isset( $in['page_ids'] ) && is_array( $in['page_ids'] ) ) {
			foreach ( self::PAGES as $k ) {
				if ( isset( $in['page_ids'][ $k ] ) ) {
					$cur['page_ids'][ $k ] = max( 0, (int) $in['page_ids'][ $k ] );
				}
			}
		}
		if ( isset( $in['low_stock'] ) && '' !== trim( (string) $in['low_stock'] ) ) {
			$cur['low_stock'] = max( 0, min( 999, (int) $in['low_stock'] ) );
		}
		if ( isset( $in['hours'] ) ) {
			$cur['hours'] = HoursRules::sanitize( $in['hours'], $cur['hours'] );
		}
		if ( isset( $in['profile'] ) && is_array( $in['profile'] ) ) {
			$cur['profile'] = self::profile( array_merge( $cur['profile'], $in['profile'] ), $cur['profile'] );
		}
		if ( isset( $in['client_logos'] ) ) {
			$cur['client_logos'] = self::logos( $in['client_logos'] );
		}
		return $cur;
	}

	/** Colours that differ from the palette's own, valid roles and hex values only. */
	public static function diff( array $colors, $palette ) {
		$out = array();
		foreach ( Palettes::colors( $palette ) as $role => $hex ) {
			if ( isset( $colors[ $role ] ) && Palettes::valid_hex( $colors[ $role ] ) && strtoupper( $colors[ $role ] ) !== strtoupper( $hex ) ) {
				$out[ $role ] = strtoupper( $colors[ $role ] );
			}
		}
		return $out;
	}

	private static function profile( array $in, array $base ) {
		$email = trim( (string) ( $in['email'] ?? '' ) );
		return array(
			'phone'      => self::phone( $in['phone'] ?? '' ),
			'whatsapp'   => substr( preg_replace( '/\D+/', '', (string) ( $in['whatsapp'] ?? '' ) ), 0, 20 ),
			'email'      => ( '' !== $email && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) ? $email : '',
			'map_url'    => self::url( $in['map_url'] ?? '' ),
			'area'       => self::text( $in['area'] ?? '', 80 ),
			'about'      => substr( trim( preg_replace( "/\r\n?/", "\n", strip_tags( (string) ( $in['about'] ?? '' ) ) ) ), 0, 1500 ),
		);
	}

	/** Client logos: attachment id and the client's name, at most 24. */
	public static function logos( $raw ) {
		$out = array();
		foreach ( (array) $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id < 1 ) {
				continue;
			}
			$out[] = array( 'id' => $id, 'name' => self::text( $row['name'] ?? '', 60 ) );
			if ( count( $out ) >= self::MAX_LOGOS ) {
				break;
			}
		}
		return $out;
	}
}
