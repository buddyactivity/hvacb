<?php
namespace HVACB\Marketing;

use HVACB\Storefront\Brand;
use HVACB\Storefront\Settings as Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Shared email brand facts, and the read-only status of a previously linked MailerPress
 * marketing workflow. HVACB does not build, reset or enable campaigns itself: campaigns are
 * authored in MailerPress and activated through MarketingPrograms / MarketingActivation.
 */
final class CampaignBuilder {
	const HASHES   = 'hvacb_email_hashes';
	const REGISTRY = 'hvacb_campaign_instances';

	private static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'mailerpress_' . $name;
	}

	/** Width divided by height of the chosen business logo, or 1 when unknown (a square mark). */
	private static function logo_ratio(): float {
		$id = (int) get_option( 'hvacb_business_logo_id', 0 );
		if ( $id > 0 && function_exists( 'wp_get_attachment_metadata' ) ) {
			$m = wp_get_attachment_metadata( $id );
			if ( is_array( $m ) && ! empty( $m['width'] ) && ! empty( $m['height'] ) ) {
				return round( (float) $m['width'] / max( 1, (float) $m['height'] ), 2 );
			}
		}
		return 1.0;
	}

	/** The logo as the original Media Library file (the email design check only accepts that address, and it stays sharp on high-density screens). */
	private static function logo_url( string $fallback ): string {
		$id = (int) get_option( 'hvacb_business_logo_id', 0 );
		if ( $id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
			$u = wp_get_attachment_image_url( $id, 'full' );
			if ( $u ) {
				return (string) $u;
			}
		}
		return $fallback;
	}

	/** Business facts and the resolved email colour. */
	public static function brand(): array {
		$b      = Brand::get();
		$colors = Storefront::colors();
		$c      = EmailBrand::resolve( get_option( 'hvacb_email_brand_color', '' ), $colors['accent'] ?? '' );
		$logo   = '' !== (string) $b['logo'] ? self::logo_url( (string) $b['logo'] ) : '';
		return array( 'name' => $b['name'], 'logo' => $logo, 'logo_ratio' => '' !== $logo ? self::logo_ratio() : 1.0, 'phone' => $b['phone'], 'address' => $b['address'], 'website' => home_url( '/' ), 'color' => $c['color'], 'color_source' => $c['source'] );
	}

	private static function instance( string $program ): array {
		$r = get_option( self::REGISTRY, array() );
		return is_array( $r ) && isset( $r[ $program ] ) ? (array) $r[ $program ] : array();
	}

	private static function opt( int $cid ): string {
		return 'mailerpress_batch_' . $cid . '_html';
	}

	/** True when the stored campaign HTML no longer matches the fingerprint recorded for it. */
	public static function is_customised( string $program, int $cid ): bool {
		$h    = get_option( self::HASHES, array() );
		$mine = is_array( $h ) ? ( $h[ $program ]['md5'] ?? '' ) : '';
		$cur  = (string) get_option( self::opt( $cid ), '' );
		return '' !== $mine && '' !== $cur && md5( $cur ) !== $mine;
	}

	/** @return array{built:bool,enabled:bool,customised:bool,wired:bool,workflow:int,campaign:int} */
	public static function status( string $program ): array {
		global $wpdb;
		$i   = self::instance( $program );
		$wid = (int) ( $i['workflow'] ?? 0 );
		$cid = (int) ( $i['campaign'] ?? 0 );
		$st  = $wid > 0 ? $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . self::t( 'automations' ) . ' WHERE id = %d', $wid ) ) : null;
		$camp = $cid > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT automation_id, content_html FROM ' . self::t( 'campaigns' ) . ' WHERE campaign_id = %d', $cid ) ) : null;
		$wired = null !== $st && $camp && (int) $camp->automation_id === $wid && '' !== (string) get_option( self::opt( $cid ), '' ) && null !== json_decode( (string) $camp->content_html, true );
		return array( 'built' => null !== $st, 'enabled' => 'ENABLED' === $st, 'customised' => $cid > 0 && self::is_customised( $program, $cid ), 'wired' => $wired, 'workflow' => $wid, 'campaign' => $cid );
	}

	/**
	 * Pauses the managed Win-Back workflow (sets it back to Draft). It can never switch a
	 * workflow on: activation goes through MarketingActivation and explicit owner approval.
	 */
	public static function set_managed_winback( bool $activate ): bool {
		global $wpdb;
		$st = self::status( 'winback' );
		if ( (int) $st['workflow'] < 1 ) { return ! $activate;
		}
		if ( $activate ) { return false;
		}
		$result = $wpdb->update(
			self::t( 'automations' ),
			array( 'status' => 'DRAFT', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ),
			array( 'id' => (int) $st['workflow'] )
		);
		return false !== $result;
	}
}
