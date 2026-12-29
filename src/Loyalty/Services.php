<?php
namespace HVACB\Loyalty;

use HVACB\Growth\GrowthEngine;
use HVACB\Growth\GrowthEventRepository;
use HVACB\Growth\CustomerDirectory;
use HVACB\Growth\RedemptionStore;
use HVACB\Growth\RewardIssuer;
use HVACB\Support\Currency;

defined( 'ABSPATH' ) || exit;

/** Builds the loyalty objects once per request. Plain wiring, no container library. */
final class Services {
	private static $cache = array();

	private static function once( $key, callable $make ) {
		return self::$cache[ $key ] ?? ( self::$cache[ $key ] = $make() );
	}

	public static function ledger() {
		return self::once( 'ledger', function () {
			return new MyCredLedger();
		} );
	}

	public static function issuer() {
		return self::once( 'issuer', function () {
			return new RewardIssuer( self::ledger(), new RedemptionStore(), CustomerLock::runner(), Currency::decimals() );
		} );
	}

	/** The Give a Reward service (gifts from the business). */
	public static function grants() {
		return self::once( 'grants', function () {
			return new RewardGrantService( self::ledger(), self::issuer(), new RewardGrantRepository(), new RedemptionStore(), CustomerLock::runner() );
		} );
	}

	public static function engine() {
		return self::once( 'engine', function () {
			return new GrowthEngine( self::ledger(), new GrowthEventRepository(), new CustomerDirectory() );
		} );
	}

	/** Hooks that connect the pieces. Called once from the plugin boot. */
	public static function register() {
		MyCredHardening::register();
		ScratchService::register_refund_checks();
		if ( ! \HVACB\Growth\RewardsService::enabled() ) {
			return;
		}
		GrowthEngine::register( self::engine() );
		UnifiedRuleEngine::register();
		ScratchService::register();
		add_action( 'wp_enqueue_scripts', function () {
			// The rewards page must load the secure email-OTP scratch UI for guests too.
			if ( ! \HVACB\Storefront\Shell::owns_request() ) { return;
			}
			$file = dirname( __DIR__, 2 ) . '/assets/js/scratch.js';
			wp_enqueue_script( 'hvacb-scratch', plugins_url( 'assets/js/scratch.js', dirname( __DIR__, 2 ) . '/hvacb.php' ), array(), file_exists( $file ) ? (string) filemtime( $file ) : '1', true );
		} );
		add_action( 'hvacb_milestone_reward_ready', function ( $contact_id, $user_id, $reward_key, $event_key ) {
			self::issuer()->grant( $contact_id, $user_id, (array) \HVACB\Growth\RewardsService::configuration()['rewards'], $reward_key, $event_key );
		}, 10, 4 );
	}

	public static function pipeline() {
		return self::once( 'pipeline', function () {
			return new RedemptionPipeline( self::ledger(), CustomerLock::runner() );
		} );
	}
}
