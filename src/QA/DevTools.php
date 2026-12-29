<?php
/**
 * Developer QA tooling. These abilities create rollback-only fixtures, intercept mail and can
 * send test messages to administrators. They are for the plugin's own development and are
 * NOT part of the product a business owner runs, so they stay off unless explicitly enabled:
 *
 *   define( 'HVACB_DEV_TOOLS', true );   // wp-config.php
 *   or  update_option( 'hvacb_dev_tools', 1 );
 *
 * @package HVACB
 */

namespace HVACB\QA;

defined( 'ABSPATH' ) || exit;

final class DevTools {

	const OPTION = 'hvacb_dev_tools';

	public static function enabled(): bool {
		if ( defined( 'HVACB_DEV_TOOLS' ) ) {
			return (bool) HVACB_DEV_TOOLS;
		}
		return (bool) get_option( self::OPTION, 0 );
	}

	public static function register(): void {
		if ( ! self::enabled() ) {
			return;
		}
		PerfHarness::register();
		ReleasePreflight::register();
		ReleaseSourceSyntaxAudit::register();
		LiveGuestPrivacyAudit::register();
		EmailRequestNativeRegression::register();
		EmailEnquiryNativeRegression::register();
		EmailDeclinedNativeRegression::register();
		EmailRescheduledNativeRegression::register();
		EmailLivePreviewQA::register();
		PartialPaymentNativeRegression::register();
		BookingLifecycleGroup3ARegression::register();
		PlanNativeGroup4ARegression::register();
		AccountRewardsGroup4BRegression::register();
		AccountPostingGroup4B2Regression::register();
	}
}
