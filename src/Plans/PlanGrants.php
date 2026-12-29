<?php
namespace HVACB\Plans;

use HVACB\Catalogue\BookableCatalogue;
use HVACB\Core\TerminologyRegistry;

defined( 'ABSPATH' ) || exit;

/** Wires the plan engine to the rest of the plugin: order events, the nightly job and the storefront. */
final class PlanGrants {
	const DAILY = 'hvacb_plans_daily';
	/** Storefront look of each plan (photo and "Most popular" flag), kept apart from the plan rules: plan id => array. */
	const DISPLAY_OPTION = 'hvacb_plan_display';

	public static function register(): void {
		add_action( 'hvacb_order_settled', array( __CLASS__, 'on_settled' ), 25, 1 );
		add_action( 'hvacb_booking_cancelled', array( __CLASS__, 'on_cancelled' ), 10, 1 );
		add_action( self::DAILY, array( PlanService::class, 'expire_due' ) );
		add_action( self::DAILY, array( PlanMail::class, 'send_notices' ), 20 );
		PlanMail::register();
		VisitService::register();
		add_action( 'hvacb_order_refunded', array( __CLASS__, 'on_refunded' ), 10, 3 );
		SubscriptionBenefits::register();
		PlanCrm::register();
		add_filter( 'hvacb_storefront_plans', array( __CLASS__, 'storefront_plans' ) );
		add_filter( 'hvacb_storefront_member_plans', array( __CLASS__, 'member_plans' ), 10, 2 );
		if ( PlanService::enabled() && ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( strtotime( 'tomorrow 02:15' ), 'daily', self::DAILY );
		}
	}

	/** A settled booking grants the plans its services sell. */
	public static function on_settled( $s ): void {
		if ( is_array( $s ) && ! empty( $s['booking_id'] ) ) {
			SubscriptionBenefits::initial_or_regular( (int) $s['booking_id'], (int) ( $s['order_id'] ?? 0 ), (int) ( $s['paid_minor'] ?? 0 ) );
		}
	}

	public static function on_refunded( $booking_id, $refunded = 0, $full = false ): void {
		if ( $full ) {
			PlanService::on_full_refund( (int) $booking_id );
		}
	}

	public static function on_cancelled( $booking ): void {
		if ( is_array( $booking ) && ! empty( $booking['id'] ) ) {
			PlanService::reverse( (int) $booking['id'] );
		}
	}

	/** "12 months", "30 days" or '' for a plan that does not expire. */
	public static function validity_label( array $rules ): string {
		$n = (int) ( $rules['validity_value'] ?? 0 );
		if ( 'none' === ( $rules['validity_mode'] ?? '' ) || $n < 1 ) {
			return '';
		}
		/* translators: %d: number of days or months */
		return 'days' === $rules['validity_mode'] ? sprintf( _n( '%d day', '%d days', $n, 'hvacb' ), $n ) : sprintf( _n( '%d month', '%d months', $n, 'hvacb' ), $n );
	}

	/** The storefront look of one plan: photo, "Most popular" flag, and whether its sale product is kept out of the services list. */
	public static function display( int $plan_id ): array {
		$all = get_option( self::DISPLAY_OPTION, array() );
		$row = is_array( $all ) && isset( $all[ $plan_id ] ) && is_array( $all[ $plan_id ] ) ? $all[ $plan_id ] : array();
		return array(
			'image_id'     => isset( $row['image_id'] ) ? absint( $row['image_id'] ) : 0,
			'popular'      => ! empty( $row['popular'] ),
			'hide_service' => ! empty( $row['hide_service'] ),
		);
	}

	/** Product ids sold by plans ticked "Don't show this product in the services list". */
	public static function hidden_service_ids(): array {
		$ids = array();
		foreach ( PlanStore::all() as $plan ) {
			if ( ! self::display( (int) $plan['id'] )['hide_service'] ) {
				continue;
			}
			foreach ( PlanStore::scope( $plan['id'], 'grant' ) as $row ) {
				$ids[] = (int) $row['ref_id'];
			}
		}
		return $ids;
	}

	/** Saves the storefront look of a plan. An empty look removes the entry. */
	public static function save_display( int $plan_id, int $image_id, bool $popular, bool $hide_service = false ): void {
		if ( $plan_id < 1 ) {
			return;
		}
		$all   = get_option( self::DISPLAY_OPTION, array() );
		$all   = is_array( $all ) ? $all : array();
		$image = $image_id > 0 && wp_attachment_is_image( $image_id ) ? $image_id : 0;
		if ( $image || $popular || $hide_service ) {
			$all[ $plan_id ] = array(
				'image_id'     => $image,
				'popular'      => $popular,
				'hide_service' => $hide_service,
			);
		} else {
			unset( $all[ $plan_id ] );
		}
		update_option( self::DISPLAY_OPTION, $all, false );
	}

	/** Plans for sale on Home: each active plan whose granting services can be added to the cart. */
	public static function storefront_plans( $plans ) {
		if ( ! PlanService::enabled() ) {
			return $plans;
		}
		$products = BookableCatalogue::by_id();
		foreach ( PlanStore::all( true ) as $plan ) {
			$options = array();
			foreach ( PlanStore::scope( $plan['id'], 'grant' ) as $row ) {
				if ( isset( $products[ (int) $row['ref_id'] ] ) && $products[ (int) $row['ref_id'] ]['bookable'] ) {
					$options[] = $products[ (int) $row['ref_id'] ];
				}
			}
			if ( ! $options ) {
				continue;
			}
			$prices = array_column( $options, 'price' );
			$unit   = '' !== $plan['unit_label'] ? $plan['unit_label'] : TerminologyRegistry::singular( 'plan_unit' );
			$look   = self::display( (int) $plan['id'] );
			$image  = $look['image_id'] ? (string) wp_get_attachment_image_url( $look['image_id'], 'large' ) : '';
			$plans[] = array(
				'name'        => $plan['name'],
				'tag'         => $look['popular'] ? __( 'Most Popular', 'hvacb' ) : '',
				'image'       => $image,
				'options'     => $options,
				'quantity'    => $plan['quantity'],
				'unit'        => $unit,
				'unit_plural' => '' !== $plan['unit_label'] ? $plan['unit_label'] : TerminologyRegistry::plural( 'plan_unit' ),
				'validity'    => self::validity_label( $plan ),
				'price'       => min( $prices ),
				'from'        => count( array_unique( $prices ) ) > 1,
			);
		}
		return $plans;
	}

	/** The signed-in customer's plans for the sidebar card. */
	public static function member_plans( $plans, $user ) {
		if ( ! PlanService::enabled() || ! $user || ! $user->user_email ) {
			return $plans;
		}
		$today = new \DateTimeImmutable( PlanService::today() );
		foreach ( PlanService::customer_views( $user->user_email, (int) $user->ID ) as $v ) {
			if ( ! $v['usable'] ) {
				continue;
			}
			$days = $v['expires_on'] ? (int) $today->diff( new \DateTimeImmutable( $v['expires_on'] ) )->format( '%r%a' ) : null;
			$next    = VisitRules::is_scheduled( $v['rules']['visits'] ?? array() ) ? VisitService::next_for( (int) $v['id'] ) : null;
			$plans[] = array(
				'name' => (string) ( $v['rules']['name'] ?? '' ), 'left' => (string) $v['balance'],
				'granted' => (string) $v['granted_units'], 'expires_on' => (string) $v['expires_on'], 'days_left' => $days,
				'next_due' => $next ? $next['due'] : '', 'overdue' => $next ? $next['overdue'] : false,
			);
		}
		return $plans;
	}
}
