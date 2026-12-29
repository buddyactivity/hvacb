<?php
/**
 * One registration point for the modules added after Plugin::boot() was written.
 *
 * This exists so a new module needs one line here rather than an edit to
 * Plugin.php, where a dropped line would silently switch a feature off. Fold
 * these into Plugin::boot() the next time that file is edited from a checkout,
 * and delete this class.
 *
 * @package HVACB
 */

namespace HVACB\Core;

use HVACB\Marketing\CustomerEmailsView;
use HVACB\Marketing\EngagementAbilities;
use HVACB\Marketing\EngagementControls;
use HVACB\Marketing\EngagementNeedsYou;
use HVACB\Marketing\EngagementScanner;
use HVACB\Marketing\LifecycleEmails;
use HVACB\Marketing\OneOffDates;
use HVACB\Marketing\PromotionOffer;
use HVACB\Marketing\ReviewNudges;
use HVACB\Marketing\ServiceDueReminders;
use HVACB\Marketing\ServiceReminderOptOut;
use HVACB\Marketing\VipRecognition;
use HVACB\Notifications\EmailTestSend;

defined( 'ABSPATH' ) || exit;

final class Modules {

    public static function register(): void {
        EngagementScanner::register();
        EngagementAbilities::register();
        EmailTestSend::register();
        ServiceDueReminders::register();
        ReviewNudges::register();
        ServiceReminderOptOut::register();
        EngagementNeedsYou::register();
        EngagementControls::register();
        CustomerEmailsView::register();
        VipRecognition::register();
        PromotionOffer::register();
        LifecycleEmails::register();
        OneOffDates::register();
        \HVACB\Marketing\OccasionCalendar::register();
        \HVACB\Account\Account::register();
        \HVACB\Profiles\Profiles::register();
        // Names the plugins HVACB integrates with when one is missing. Not a crash guard --
        // every integration is already guarded -- but without it a site with no store reports
        // only "The store is unavailable" and an empty storefront, naming nothing.
        Dependencies::register();
        // Platform brand (HVACB or Gatiy): logo, icons, and the administrator screen that chooses it.
        PlatformBrand::register();
        \HVACB\Admin\PlatformBrandPage::register();
        // No admin page of its own: MarketingPage renders EngagementPanel on the
        // "Grow your business" tab, so engagement has one home, not two.
    }
}
