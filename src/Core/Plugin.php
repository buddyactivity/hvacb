<?php
/**
 * Single entry point. Modules register themselves here; admin-only modules load only in the admin.
 *
 * @package HVACB
 */

namespace HVACB\Core;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot(): void {
		load_plugin_textdomain( 'hvacb', false, dirname( plugin_basename( HVACB_FILE ) ) . '/languages' );
		\HVACB\Database\Installer::maybe_install();
		add_action( 'init', array( 'HVACB\Core\Upgrade', 'maybe_run' ), 99 );
		\HVACB\Payments\PaymentSchema::ensure();
		\HVACB\Team\TeamSchema::ensure();
		\HVACB\Database\IndexUpgrade::ensure();

		// Roles and access first: everything else asks AccessControl.
		AccessControl::boot();
		RoleGuard::boot();
		// Staff see only the CRM contacts, deals and invoices they own (Bit CRM itself only checks "logged in").
		\HVACB\Integrations\BitCRM\CRMRecordAccess::boot();

		// Behaviour that must run on every request (events, cron, background jobs).
		//
		// Where a module's register() did nothing but add hooks, those add_action/add_filter
		// calls are made directly here instead. The hook, callback, priority and argument count
		// are unchanged, and they are still registered at this same point in boot, so firing
		// order is identical -- but PHP only loads the class file when the hook actually fires.
		// That keeps REST controllers, email designs and FluentCart guards off an ordinary page
		// load. Do not replace these with ::register() calls to "tidy up": that would put ~180 KB
		// of PHP back on every request. A module whose register() does any real work (reads an
		// option, schedules cron, builds a table) is still called as ::register() below.
		//
		// The class names below carry NO leading backslash. WordPress derives a hook callback's
		// identity from that string, and __CLASS__ -- what the modules themselves passed -- has
		// no leading backslash, so adding one would register a callback that has_filter() and
		// remove_filter() cannot find under its real name, and that a stray ::register() call
		// would silently duplicate. The plugin's own fix-smoke QA check catches exactly that.
		\HVACB\Loyalty\Services::register();
		// Give a Reward retry job: a one-time event, scheduled only while a gift is waiting. The class loads only when it fires.
		add_action( 'hvacb_gift_retry', array( 'HVACB\Loyalty\RewardGrantService', 'process_due' ) );
		if ( '1' === (string) get_option( 'hvacb_challenges_enabled', '0' ) ) {
			\HVACB\Challenges\ChallengeResults::register();
		}
		// Challenges (off by default). Each callback returns on one option read until an owner activates a challenge.
		add_action( 'hvacb_challenge_tick', array( 'HVACB\Challenges\ChallengeEngine', 'tick' ) );
		add_action( 'hvacb_booking_financials_updated', array( 'HVACB\Challenges\ChallengeEngine', 'on_booking' ), 20 );
		add_action( 'hvacb_order_settled', array( 'HVACB\Challenges\ChallengeEngine', 'on_booking' ), 20 );
		add_action( 'hvacb_booking_completed', array( 'HVACB\Challenges\ChallengeEngine', 'on_booking' ), 20 );
		add_action( 'hvacb_booking_cancelled', array( 'HVACB\Challenges\ChallengeEngine', 'on_booking' ), 20 );
		add_action( 'hvacb_booking_no_show', array( 'HVACB\Challenges\ChallengeEngine', 'on_booking' ), 20 );
		add_action( 'hvacb_order_refunded', array( 'HVACB\Challenges\ChallengeEngine', 'on_refund' ), 20, 3 );
		add_action( 'hvacb_gift_mail', array( 'HVACB\Notifications\RewardGiftMail', 'run' ) );
		add_action( 'hvacb_email_verified', array( 'HVACB\Loyalty\RewardGrantService', 'on_email_verified' ) );
		\HVACB\Admin\GrowthBoosterLifecycle::register();
		\HVACB\Growth\ReferralAttribution::register();
		\HVACB\Growth\WinBackEngine::register();
		\HVACB\Growth\WinBackDelivery::register();
		add_action( 'rest_api_init', array( 'HVACB\Loyalty\StaffRedemptionAuth', 'routes' ) );
		\HVACB\Growth\RewardReturnRecovery::register();
		\HVACB\Commerce\OrderReactions::register();
		\HVACB\Commerce\BookingOrderCompletion::register();
		// Guard only linked HVACB service orders, never unrelated FluentCart digital sales.
		add_filter( 'fluent_cart/order_status/auto_complete_digital_order', array( 'HVACB\Commerce\BookingDigitalCompletionGuard', 'filter' ), 10, 2 );
		\HVACB\Integrations\BitCRM\CRMPostSync::register();
		\HVACB\Automation\WorkflowBooking::register();
		\HVACB\Automation\WorkflowActionLinks::register();
		\HVACB\Automation\WorkflowPayment::register();
		\HVACB\Automation\WorkflowService::register();
		\HVACB\Integrations\BitCRM\CRMQueue::register();
		\HVACB\Commerce\InvoiceNumbering::register();
		\HVACB\Plans\PlanGrants::register();
		add_action( 'fluent_cart/register_payment_methods', array( 'HVACB\Payments\Registrar', 'add' ) );
		// Refuses FluentCart's existing-order checkout on a part-paid order,
		// which would charge the full order total. The callback is registered on every
		// request: that checkout is reachable from FluentCart's own customer portal with
		// only the order hash, so it is not gated by any HVACB feature flag.
		add_action( 'fluent_cart_action_custom_checkout', array( 'HVACB\Payments\CustomCheckoutGuard', 'guard' ), 1, 1 );
		// Keeps a late Razorpay "payment failed" webhook (an earlier retry
		// attempt) from rewriting an already-settled transaction to failed.
		// Inert unless that webhook fires; a no-op for every other request.
		\HVACB\Payments\LateFailureShield::register();
		// A booking's payment page lists only online providers (the customer already chose how to pay on the booking form).
		\HVACB\Payments\CheckoutGatewayFilter::register();
		\HVACB\Payments\HoldSweep::register();
		\HVACB\Booking\QuoteFlow::register();
		add_action( 'rest_api_init', array( 'HVACB\Rest\BookingController', 'routes' ) );
		// Who does a booking: mode-aware /staff and /slots, booking-form wording. Registers after BookingController so its routes win.
		\HVACB\Team\TeamModule::register();
		add_action( 'rest_api_init', array( 'HVACB\Rest\PaymentController', 'routes' ) );
		add_action( 'rest_api_init', array( 'HVACB\Rest\PlanController', 'routes' ) );
		add_action( 'rest_api_init', array( 'HVACB\Rest\RewardsController', 'routes' ) );
		// The read-only points ledger for one customer (Bit CRM contact page panel). REST is not an admin request.
		add_action( 'rest_api_init', array( 'HVACB\Rest\LedgerController', 'routes' ) );
		// The Inbox screen's own endpoints. REST is not an admin request, so these
		// register here rather than inside the admin block below.
		add_action( 'rest_api_init', array( 'HVACB\Rest\InboxRoutes', 'routes' ) );
		// The Owner Dashboard's date-range figures (read-only). REST is not an admin request.
		add_action( 'rest_api_init', array( 'HVACB\Analytics\DashboardApi', 'routes' ) );
		\HVACB\Storefront\Shell::boot();
		// The Business Owner's access to the store and email designer must also apply to REST and background requests, not only wp-admin pages.
		if ( class_exists( '\HVACB\Admin\OwnerBridge' ) ) { \HVACB\Admin\OwnerBridge::register(); }
		\HVACB\Identity\EmailIdentity::register();
		\HVACB\Marketing\MarketingSync::register();
		\HVACB\Marketing\EngagementCoordinator::register();
		\HVACB\Marketing\MarketingPrograms::register();
		\HVACB\Marketing\MarketingActivation::register();
		\HVACB\Marketing\MarketingAbilities::register();
		// M1 authoring contract is read-only; approved snapshots only replace native booking HTML.
		\HVACB\Notifications\EmailAuthoringContext::register();
		// Group 1: read-only provider-neutral discovery for all native email keys.
		add_action( 'wp_abilities_api_init', array( 'HVACB\Notifications\EmailDefinitionDiscovery', 'register_abilities' ), 12 );
		// Message catalogue Edit/Prepare links and AI-ready selected transactional/marketing brief.
		\HVACB\Notifications\EmailCatalogueEditor::register();
		// Connector/REST requests are not is_admin(): register request-design Abilities globally.
		\HVACB\Notifications\EmailRequestDesignAdmin::register_connector_abilities();
		// Site-owner delegated, key-scoped automatic snapshot quality gate; no independent sends.
		\HVACB\Notifications\EmailDesignAutoApproval::register();
		// Confirmed save/revision worker: audited M1 native adapter and immutable snapshots only.
		\HVACB\Notifications\EmailConfirmedAutoApproval::register();
		// Group 2: owner-gated MailerPress request-received draft/approval tools (no sending).
		\HVACB\Notifications\EmailRequestDesignAdmin::register();
		add_filter( 'hvacb_booking_email', array( 'HVACB\Notifications\EmailDesignBinding', 'filter_booking' ), 100, 4 );
		// Independent immutable request-received design; native booking mail retains dispatch.
		add_filter( 'hvacb_booking_email', array( 'HVACB\Notifications\EmailRequestDesign', 'filter_booking' ), 105, 4 );
		// Site-local enquiry design replaces only native enquiry content, never sending rules.
		\HVACB\Notifications\EmailEnquiryDesign::register();
		// Audited client-owned nonfinancial booking design adapter; initial event declined.
		\HVACB\Notifications\EmailNativeNonFinancialDesign::register();
		\HVACB\Notifications\EmailRevisionPolicy::register();
		\HVACB\Notifications\EmailDesignPackage::register();
		\HVACB\Notifications\EmailHealth::register();
		// Combined points email: one itemised message per booking when hvacb_points_digest_v1 is enabled.
		\HVACB\Notifications\PointsDigestBridge::register();
		\HVACB\Notifications\BookingMail::register();
		// Group 2: native exact-once partial receipts under existing payment_received design.
		\HVACB\Notifications\BookingPartialPaymentReceipt::register();
		// Calendar and WhatsApp links (and the .ics attachment) on booking emails.
		add_filter( 'hvacb_booking_email', array( 'HVACB\Notifications\BookingMailExtras', 'filter' ), 999, 3 );
		add_action( 'hvacb_quote_ordered', array( 'HVACB\Notifications\QuoteMail', 'order_created' ), 40, 3 );
		\HVACB\Notifications\AccountMail::register();
		// Smart Notification Engine F1: durable private inbox only; no delivery.
		\HVACB\Notifications\SmartNotifications::register();
		\HVACB\Notifications\SubscriptionLifecycle::register();
		\HVACB\Notifications\SubscriptionReminders::register();
		add_filter( 'hvacb_booking_email', array( 'HVACB\Reputation\Feedback', 'completed_email' ), 40, 3 );
		add_action( 'template_redirect', array( 'HVACB\Reputation\Feedback', 'page' ), 1 );
		add_action( 'admin_post_nopriv_hvacb_reputation_event', array( 'HVACB\Reputation\Feedback', 'track' ) );
		add_action( 'admin_post_hvacb_reputation_event', array( 'HVACB\Reputation\Feedback', 'track' ) );
		\HVACB\Notifications\DomainNotificationAdapters::register();
		\HVACB\Notifications\NotificationBatchProcessor::register();
		add_action( 'rest_api_init', array( 'HVACB\Notifications\PushApi', 'routes' ) );
		\HVACB\Notifications\PushPWA::register();
		// The guided "get alerts on this phone" prompt for the team, and the proof alert.
		add_action( 'rest_api_init', array( 'HVACB\Notifications\TeamAlerts', 'routes' ) );
		add_action( 'admin_enqueue_scripts', array( 'HVACB\Notifications\TeamAlerts', 'enqueue' ) );
		add_action( 'admin_footer', array( 'HVACB\Notifications\TeamAlerts', 'footer' ) );
		add_filter( 'auth_cookie_expiration', array( 'HVACB\Notifications\TeamAlerts', 'sign_in_length' ), 20, 3 );
		\HVACB\Notifications\PushDeliveryWorker::register();
		\HVACB\Admin\LoginBranding::register();
		\HVACB\Core\TeamChrome::register();
		\HVACB\Core\TeamApp::register();
		\HVACB\Storefront\PortalBar::register();

		// Developer QA abilities: off unless HVACB_DEV_TOOLS or the hvacb_dev_tools option is set.
		\HVACB\QA\DevTools::register();

		// Exposes FluentCart's native bundle-mapping card on the product editor. Registering the
		// callback by name cannot fail, and the class only loads if FluentCart runs this filter,
		// so the try/catch this line used to need has gone with it.
		add_filter( 'fluent_cart/admin_app_data', array( 'HVACB\Admin\NativeBundleMapper', 'expose_bundle_ui' ), 999 );

		if ( is_admin() ) {
			\HVACB\Admin\Menu::register(); // top-level menu first; screens below attach to it
			\HVACB\Admin\DashboardPage::register();
			\HVACB\Admin\BusinessProfilePage::register();
			\HVACB\Admin\TerminologyPage::register();
			\HVACB\Admin\RewardsHubPage::register();
			\HVACB\Admin\GiveRewardPage::register();
			\HVACB\Admin\ChallengesPage::register();
			// The Points ledger button and panel on the Bit CRM contact page.
			\HVACB\Admin\ContactLedgerPanel::register();
			\HVACB\Admin\StorefrontPage::register();
			\HVACB\Admin\CataloguePage::register();
			\HVACB\Admin\Bookings\QuoteAdmin::register();
			\HVACB\Admin\Bookings\ExistingOrderEditor::register();
			\HVACB\Admin\Bookings\OrderConnectionReview::register();
			\HVACB\Admin\Bookings\BookingNotes::register();
			\HVACB\Admin\BookingRulesPage::register();
			\HVACB\Admin\PaymentsPage::register();
			\HVACB\Admin\PaymentsToCheckPage::register();
			// Messages & alerts also answers the old Email status address.
			\HVACB\Admin\NotificationsPage::register();
			\HVACB\Admin\NotificationInboxPage::register();
			\HVACB\Admin\PlansPage::register();
			\HVACB\Admin\TeamPage::register();
			\HVACB\Admin\MyHoursPage::register();
			\HVACB\Admin\SmartAudiencesPage::register();
			\HVACB\Admin\MarketingPage::register();
			\HVACB\Notifications\EmailDesignAdmin::register();
			\HVACB\Admin\ReputationPage::register();
			\HVACB\Admin\Shell::register();
			\HVACB\Admin\PluginChrome::register();
		}
	}
}
