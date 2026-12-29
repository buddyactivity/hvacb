<?php
namespace HVACB\Storefront;

use HVACB\Core\TerminologyRegistry;
use HVACB\Growth\RewardsService;
use HVACB\Loyalty\Services;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** Connects the rewards wording (RewardsCopy) to the saved loyalty rules and the member's myCred balance. Hidden when loyalty is off. */
final class Rewards {
	private static $banner = null;

	public static function enabled(): bool {
		return RewardsService::enabled();
	}

	private static function ctx(): array {
		return array(
			'point'         => static function ( $n ) { return strtolower( RewardsService::point_label( (int) $n ) ); },
			'booking'       => strtolower( TerminologyRegistry::singular( 'booking' ) ),
			'unit'          => TerminologyRegistry::singular( 'plan_unit' ),
			'money'         => static function ( $major ) { return Currency::show( (int) round( (float) $major * ( 10 ** Currency::decimals() ) ) ); },
			'redeem_on'     => RewardsService::balance_redeem_enabled(),
			'example_spend' => (float) apply_filters( 'hvacb_storefront_reward_example_spend', 1000 ),
		);
	}

	public static function banner(): array {
		if ( ! self::enabled() ) {
			return array( 'enabled' => false, 'slides' => array(), 'rules' => array(), 'point_value' => '' );
		}
		return self::$banner ?? ( self::$banner = RewardsCopy::banner( RewardsService::configuration(), self::ctx() ) );
	}

	/** The home page rewards slider: earning, visit milestones, Order Booster, spending and the free first service. */
	public static function slides( array $catalog ): array {
		return self::enabled() ? RewardSlides::build( RewardsService::configuration(), self::ctx(), $catalog ) : array();
	}

	public static function guest_card(): ?array {
		return self::enabled() ? RewardsCopy::guest_card( RewardsService::configuration(), self::ctx() ) : null;
	}

	/** Visit rewards from the switched-on offer rules, for the Rewards page. */
	public static function visit_ladder(): array {
		return self::enabled() ? RewardsCopy::visit_ladder( \HVACB\Loyalty\UnifiedRuleStore::all(), RewardsService::configuration(), self::ctx() ) : array();
	}

	public static function rule_cards( array $banner ): array {
		return RewardsCopy::rule_cards( $banner );
	}

	/** Points a purchase of this many minor units earns, or null (loyalty off, or a flat number per booking). */
	public static function earn_for( $minor ) {
		if ( ! self::enabled() ) {
			return null;
		}
		return RewardsCopy::earn_for( RewardsService::configuration(), (int) $minor / ( 10 ** Currency::decimals() ) );
	}

	public static function earn_pct() {
		return self::enabled() ? RewardsCopy::earn_pct( RewardsService::configuration() ) : null;
	}

	/** Figures for the signed-in customer, or null. Called from the member endpoint only, so public pages stay cacheable. */
	public static function member( $user_id ): ?array {
		if ( ! self::enabled() || ! $user_id || ! \HVACB\Loyalty\MyCredLedger::available() ) {
			return null;
		}
		return RewardsCopy::member( RewardsService::configuration(), self::ctx(), Services::ledger()->balance( (int) $user_id ) );
	}

	public static function pointword(): string {
		return strtolower( RewardsService::point_label( 2 ) );
	}
}
