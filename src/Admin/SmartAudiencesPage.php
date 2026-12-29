<?php
namespace HVACB\Admin;

use HVACB\Marketing\AudienceEngine;
use HVACB\Marketing\MarketingSync;

defined( 'ABSPATH' ) || exit;

/**
 * Form handlers for the group controls on Customer engagement > Customer groups.
 * The screen itself lives in HVACB\Marketing\CustomerGroupsView; this class only
 * validates and saves what those forms post, then sends the owner back there.
 */
final class SmartAudiencesPage {
	const NONCE = 'hvacb_audiences_manage';

	public static function register(): void {
		add_action( 'admin_post_hvacb_audience_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_hvacb_audience_add_facet', array( __CLASS__, 'add_facet' ) );
		add_action( 'admin_post_hvacb_audience_create_custom', array( __CLASS__, 'create_custom' ) );
		add_action( 'admin_post_hvacb_audience_remove', array( __CLASS__, 'remove' ) );
		add_action( 'admin_post_hvacb_audience_refresh', array( __CLASS__, 'refresh_contacts' ) );
	}

	private static function guard(): void {
		if ( ! current_user_can( 'hvacb_manage_campaigns' ) ) { wp_die( esc_html__( 'Not allowed.', 'hvacb' ), '', 403 );
		}
		check_admin_referer( self::NONCE );
	}

	private static function url( string $note = '' ): string {
		$args = array( 'page' => MarketingPage::PAGE, 'tab' => 'intelligence' );
		if ( $note ) { $args['audience_note'] = sanitize_key( $note );
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	private static function back( string $note ): void {
		wp_safe_redirect( self::url( $note ) );
		exit;
	}

	public static function save(): void {
		self::guard();
		// The "remind again after" time for each service is set on the Booking catalogue, not here, so keep it as it is.
		$post           = wp_unslash( $_POST );
		$post['cycles'] = AudienceEngine::config()['cycles'];
		AudienceEngine::save( $post );
		$result = AudienceEngine::sync();
		delete_transient( \HVACB\Marketing\CustomerGroupsView::CACHE );
		self::back( ! empty( $result['failed'] ) ? 'sync_failed' : 'saved' );
	}

	public static function add_facet(): void {
		self::guard();
		$kind = sanitize_key( (string) ( $_POST['kind'] ?? '' ) );
		$id = absint( $_POST['facet_id'] ?? 0 );
		$available = 'category' === $kind ? AudienceEngine::categories() : ( 'service' === $kind ? AudienceEngine::products() : array() );
		if ( $id < 1 || ! isset( $available[ $id ] ) ) { self::back( 'invalid' );
		}
		$key = $kind . '_' . $id;
		$c = AudienceEngine::config();
		$c['facets'] = array_values( array_unique( array_merge( (array) $c['facets'], array( $key ) ) ) );
		$c['enabled'] = array_values( array_unique( array_merge( (array) $c['enabled'], array( $key ) ) ) );
		update_option( AudienceEngine::OPTION, $c, false );
		$result = AudienceEngine::sync();
		self::back( ! empty( $result['failed'] ) ? 'sync_failed' : 'added' );
	}

	public static function create_custom(): void {
		self::guard();
		$name = trim( sanitize_text_field( (string) wp_unslash( $_POST['audience_name'] ?? '' ) ) );
		if ( '' === $name || ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) > 80 ) { self::back( 'invalid' );
		}
		$input = wp_unslash( (array) ( $_POST['rules'] ?? array() ) );
		$rules = array();
		foreach ( array_slice( $input, 0, 4 ) as $row ) {
			if ( ! is_array( $row ) ) { continue;
			}
			$has_value = '' !== trim( (string) ( $row['value'] ?? '' ) );
			if ( ! $has_value ) {
				if ( ! empty( $row['field'] ) ) { self::back( 'invalid' );
				}
				continue;
			}
			$valid = AudienceEngine::custom_rule( $row );
			if ( ! $valid ) { self::back( 'invalid' );
			}
			$rules[] = $valid;
		}
		if ( ! $rules ) { self::back( 'invalid' );
		}
		$c = AudienceEngine::config();
		$key = 'custom_' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 16 );
		$c['custom'][ $key ] = array( 'name' => $name, 'rules' => $rules,
			'operator' => 'OR' === (string) ( $_POST['combine'] ?? '' ) ? 'OR' : 'AND' );
		$c['enabled'][] = $key;
		$c['enabled'] = array_values( array_unique( $c['enabled'] ) );
		update_option( AudienceEngine::OPTION, $c, false );
		$result = AudienceEngine::sync();
		self::back( ! empty( $result['failed'] ) ? 'sync_failed' : 'added' );
	}

	public static function remove(): void {
		self::guard();
		$key = sanitize_key( (string) ( $_POST['audience_key'] ?? '' ) );
		$c = AudienceEngine::config();
		if ( isset( $c['custom'][ $key ] ) ) { unset( $c['custom'][ $key ] );
		}
		$c['facets'] = array_values( array_diff( (array) $c['facets'], array( $key ) ) );
		$c['enabled'] = array_values( array_diff( (array) $c['enabled'], array( $key ) ) );
		update_option( AudienceEngine::OPTION, $c, false );
		self::back( 'removed' );
	}

	/** Explicit data refresh only: never imports a test booking or subscribes an unconsenting customer. */
	public static function refresh_contacts(): void {
		self::guard();
		if ( ! MarketingSync::active() ) { self::back( 'unavailable' );
		}
		global $wpdb;
		$emails = $wpdb->get_col( "SELECT DISTINCT customer_email FROM {$wpdb->prefix}hvacb_bookings
			WHERE is_test=0 AND status='success' AND customer_email<>'' ORDER BY customer_email LIMIT 200" ) ?: array();
		$n = 0;
		foreach ( $emails as $email ) {
			if ( ! is_email( $email ) || \HVACB\Booking\BookingRules::is_sentinel( $email ) ) { continue;
			}
			if ( $n < 30 ) { MarketingSync::refresh( $email );
			} else { MarketingSync::schedule( $email );
			}
			$n++;
		}
		self::back( 'refreshed' );
	}
}
