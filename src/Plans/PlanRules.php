<?php
namespace HVACB\Plans;

defined( 'ABSPATH' ) || defined( 'HVACB_TESTING' ) || exit;

/**
 * Pure: what a plan template is, how a posted form is cleaned, and how long a grant lasts.
 * Money is in minor units. A held entitlement keeps a snapshot of these rules, so editing a plan
 * later never changes what customers already hold.
 */
final class PlanRules {
	const VALIDITY = array( 'days', 'months', 'none' );
	const START    = array( 'on_grant', 'on_first_use' );
	const COVER    = array( 'full', 'percent' );
	const UNUSED   = array( 'expire', 'rollover' );

	public static function defaults() {
		return array(
			'name' => '', 'slug' => '', 'active' => 1, 'unit_label' => '', 'quantity' => 1,
			'validity_mode' => 'months', 'validity_value' => 12, 'start_mode' => 'on_grant',
			'cover_mode' => 'full', 'cover_value' => 100, 'max_cover_minor' => 0,
			'unused_policy' => 'expire', 'rollover_cap' => 0,
			'late_cancel_return' => 1, 'late_cancel_hours' => 0, 'renewal_notice_days' => 30,
			// Existing plans keep their original one-time grant by default.
			'subscription_benefits' => 'initial_only',
			'visits' => VisitRules::defaults(),
			'redeem' => RedeemRules::defaults(),
		);
	}

	private static function pick( $v, array $allowed, $fallback ) {
		return in_array( $v, $allowed, true ) ? $v : $fallback;
	}

	private static function clamp( $v, $min, $max ) {
		return max( $min, min( $max, (int) $v ) );
	}

	public static function text( $v, $max ) {
		$v = trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $v ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
	}

	public static function slug( $name ) {
		$s = trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $name ) ), '-' );
		return substr( '' === $s ? 'plan' : $s, 0, 60 );
	}

	/** @return array|null null when there is no usable name */
	public static function sanitize( array $in ) {
		$d    = self::defaults();
		$name = self::text( $in['name'] ?? '', 80 );
		if ( '' === $name ) {
			return null;
		}
		$mode  = self::pick( $in['validity_mode'] ?? $d['validity_mode'], self::VALIDITY, $d['validity_mode'] );
		$max_v = 'days' === $mode ? 3650 : 120;
		$cover = self::pick( $in['cover_mode'] ?? $d['cover_mode'], self::COVER, $d['cover_mode'] );
		$unused = self::pick( $in['unused_policy'] ?? $d['unused_policy'], self::UNUSED, $d['unused_policy'] );
		return array(
			'name'                => $name,
			'slug'                => self::slug( $in['slug'] ?? $name ),
			'active'              => empty( $in['active'] ) ? 0 : 1,
			'unit_label'          => self::text( $in['unit_label'] ?? '', 30 ),
			'quantity'            => self::clamp( $in['quantity'] ?? 1, 1, 999 ),
			'validity_mode'       => $mode,
			'validity_value'      => 'none' === $mode ? 0 : self::clamp( $in['validity_value'] ?? $d['validity_value'], 1, $max_v ),
			'start_mode'          => self::pick( $in['start_mode'] ?? $d['start_mode'], self::START, $d['start_mode'] ),
			'cover_mode'          => $cover,
			'cover_value'         => 'percent' === $cover ? self::clamp( $in['cover_value'] ?? 100, 1, 100 ) : 100,
			'max_cover_minor'     => max( 0, (int) ( $in['max_cover_minor'] ?? 0 ) ),
			'unused_policy'       => $unused,
			'rollover_cap'        => 'rollover' === $unused ? self::clamp( $in['rollover_cap'] ?? 0, 0, 999 ) : 0,
			'late_cancel_return'  => empty( $in['late_cancel_return'] ) ? 0 : 1,
			'late_cancel_hours'   => self::clamp( $in['late_cancel_hours'] ?? 0, 0, 720 ),
			'renewal_notice_days' => self::clamp( $in['renewal_notice_days'] ?? 0, 0, 365 ),
			'subscription_benefits' => self::pick( $in['subscription_benefits'] ?? 'initial_only', array( 'initial_only', 'each_paid_cycle' ), 'initial_only' ),
			'visits'              => VisitRules::sanitize( $in['visits'] ?? array() ),
			'redeem'              => RedeemRules::sanitize( $in['redeem'] ?? array() ),
		);
	}

	/** The rules a held entitlement carries. */
	public static function snapshot( array $plan ) {
		$keep = array( 'name', 'unit_label', 'quantity', 'validity_mode', 'validity_value', 'start_mode', 'cover_mode', 'cover_value', 'max_cover_minor', 'unused_policy', 'rollover_cap', 'late_cancel_return', 'late_cancel_hours', 'renewal_notice_days', 'subscription_benefits', 'visits', 'redeem' );
		$out  = array();
		foreach ( $keep as $k ) {
			$out[ $k ] = $plan[ $k ] ?? self::defaults()[ $k ] ?? null;
		}
		return $out;
	}

	/** Last day of validity ("Y-m-d"), or null for "never expires". Months clamp to month end (31 Jan + 1 month = 28/29 Feb). */
	public static function expiry( $start_ymd, $mode, $value ) {
		if ( 'none' === $mode || (int) $value < 1 ) {
			return null;
		}
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $start_ymd, new \DateTimeZone( 'UTC' ) );
		if ( ! $d ) {
			return null;
		}
		if ( 'days' === $mode ) {
			return $d->modify( '+' . (int) $value . ' days' )->format( 'Y-m-d' );
		}
		$day   = (int) $d->format( 'j' );
		$first = $d->modify( 'first day of this month' )->modify( '+' . (int) $value . ' months' );
		$last  = (int) $first->format( 't' );
		return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), min( $day, $last ) )->format( 'Y-m-d' );
	}

	/** Plain-language cautions for the builder; none of them block saving. */
	public static function cautions( array $plan, $has_use_scope, $has_grant ) {
		$out = array();
		if ( ! $has_use_scope ) {
			$out[] = 'no_use_scope';
		}
		if ( ! $has_grant ) {
			$out[] = 'no_grant';
		}
		if ( 'days' === $plan['validity_mode'] && (int) $plan['validity_value'] > 1825 ) {
			$out[] = 'long_validity';
		}
		if ( 'months' === $plan['validity_mode'] && (int) $plan['validity_value'] > 60 ) {
			$out[] = 'long_validity';
		}
		return $out;
	}
}
