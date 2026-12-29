# HVACB architecture and operational invariants

**Source baseline:** HVACB **3.9.0** (17 November 2026). This document describes the plugin's implemented architecture and the invariants a change must preserve. It is not a live-site acceptance-test result. Update it whenever behavior, external contracts, tables, settings, hooks, permissions or delivery semantics change. For the product-level overview, see [`README.md`](README.md); for release notes, [`CHANGELOG.md`](CHANGELOG.md).

## 1. Architectural contract

HVACB is an **event-oriented WordPress service-operations layer**. A booking is the operational anchor; native provider systems remain authoritative for their own data. The source must preserve these boundaries:

| Domain | Source of truth | HVACB's responsibility |
| --- | --- | --- |
| Products, prices, taxes, purchases, refunds, native subscriptions | **FluentCart** | Resolve bookable variants, request native orders, link orders to bookings, reconcile financial events |
| Booking, confirmation, service fulfilment, quote decision, team allocation | **HVACB custom tables** | Validate, write lifecycle transitions, emit booking/quote events, enforce scheduling and scope |
| Points balance/ledger | **myCred**, integrated through HVACB ledger adapter | Determine eligibility, issue/redeem with unique references, return or reverse when source events unwind |
| Customer, CRM deal/owner, invoice mirroring | **Bit CRM**, where enabled | Queue writes/sync from booking/order snapshots; never use phone alone as proof of customer identity |
| Marketing contacts, confirmed subscription, campaigns, dynamic segments | **MailerPress / MailerPress Pro** | Record business intent, synchronize consent-aware customer facts, choose audience definitions, enforce owner approval; future owner-edited transactional designs require a separate binding contract |
| Operational messages, private attention state, plan entitlements, cases | **HVACB custom tables/settings** | Maintain email notice log, inbox/journal, opt-in push pipeline, plan-usage ledger and service cases |
| Outbound email transport (site configuration, not core domain data) | **WordPress `wp_mail()` and an optional SMTP/mail plugin** | HVACB owns eligible native messages; transport authentication, server acceptance and inbox delivery are distinct responsibilities |

**Do not mix dimensions:** `bookings.status` represents booking record success/cancellation/failure; `confirmation_status` represents acceptance; `fulfilment_status` represents progress; `payment_state` represents the reconciled native financial position. A service marked complete does not constitute a receipt, and a payment does not imply completion.

All amounts that affect billing must be computed/re-read server-side from FluentCart and handled in **currency minor units**. Browser cart amounts, reward previews, tax previews or quote previews are never financial authority. Never silently convert a customer's report of payment into a settled native order.

## 2. Boot, runtime, structure and deployment

- `hvacb.php`: plugin metadata **3.9.0**, WordPress header minimum **6.0**, PHP minimum **7.4**, duplicate-active-copy guard (`HVACB_VERSION`), constants and requirements. It registers `src/Core/Autoloader.php`, activation/deactivation hooks, and `Core/Plugin::boot` at `plugins_loaded` priority 20.
- `Core/Requirements::problems()` currently checks the PHP runtime minimum. Passing this check does **not** prove FluentCart, myCred, Bit CRM, MailerPress or gateway compatibility.
- `Core/Plugin::boot()` installs/ensures schemas and roles first; registers all-request event listeners, reconciliation, REST, storefront, notifications and background workers; and conditionally registers admin screens under `is_admin()`. **Read this class to identify actually registered behavior**; a class's presence alone is not activation.
- Primary code is namespaced `HVACB\...` in `src/`. Frontend/admin JavaScript and CSS live in `assets/`, storefront templates in `templates/storefront/`.
- `Database/Installer` uses `Database/Schema::tables()` and WordPress `dbDelta`; `Schema::VERSION` is **25** in this baseline. `Payments/PaymentSchema::ensure` and `Team/TeamSchema::ensure` add guarded extensions.
- Plugin activation is distinct from feature toggles and external readiness. Staging tests should verify dependency versions, migrations, gateways and scheduled tasks before enabling a live operational system.
- `uninstall.php` retains plugin data by default. Uninstall always removes HVACB's scheduled events. Only an owner-enabled `hvacb_delete_data_on_uninstall` additionally deletes the schema-listed HVACB tables, `hvacb_`-prefixed options and transients, `hvacb_`-prefixed user meta, and HVACB roles/capabilities; perform a database backup before destructive removal. FluentCart, myCred, Bit CRM and MailerPress data is never touched.
- `Core/Lifecycle::deactivate()` clears every scheduled event whose hook starts with `hvacb_` (recurring and one-off). Give any new cron hook that prefix and it needs no further cleanup code. Activation seeds `hvacb_points_digest_v1` (combined points email ON) with `add_option`, so an existing choice is never overwritten.
- `QA/DevTools` registers the developer QA abilities in `src/QA/` only when `HVACB_DEV_TOOLS` is defined true or the `hvacb_dev_tools` option is set. They are off on a normal installation (see §24).

### Main source map

| Source directories | Responsibilities |
| --- | --- |
| `Core/`, `Database/`, `Support/` | Lifecycle, WordPress roles, site/industry options, schema, currency, locking/rate limits and utilities |
| `Catalogue/`, `Storefront/`, `Frontend/` | FluentCart bookability, bundles, branded public site and booking form |
| `Booking/`, `Availability/`, `Team/`, `Rest/` | Booking/quote persistence, slot calculations, assignment, staff scopes and API endpoints |
| `Commerce/`, `Payments/` | Native order integration, financial reaction/reconciliation, payment choice, holds and payment-review controls |
| `Plans/` | Plans, entitlements, visit schedules, native subscription benefit grants and reminders |
| `Loyalty/`, `Growth/` | myCred, earning events, vouchers, redemptions, referrals, win-back and scratch-card presentation |
| `Integrations/BitCRM/`, `Marketing/` | CRM queue/gateways, MailerPress sync, smart audiences and marketing approval lifecycle |
| `Notifications/`, `Automation/` | Transactional mail, email catalogue, attention journal/inbox, push, timed/human workflows |
| `Reputation/`, `Identity/`, `Admin/` | Feedback/cases, verified customer identity and operator UI |

## 3. Business configuration and multi-industry behavior

`Core/BusinessConfiguration` stores the business feature flags in `hvacb_business_configuration`: `appointments`, `payments`, `crm`, `invoices`, `products`, `mailerpress`, `loyalty`, `plans`. The default is **on** for all listed flags except **plans**, which are off by default. Per-feature service settings and provider availability are additional gates. The configuration documents dependencies (notably CRM for invoices and MailerPress); inspect `BusinessConfiguration::enabled()` for the effective gate before executing an integration.

Supported industry terminology profiles include HVAC, electrician, plumbing, automotive, driving school, salon, pet services/clinic, legal, photography, pest control, moving, real estate, hotel, restaurant, café, retail and general business. `IndustryProfile`, `RegionProfile`, `TerminologyRegistry` and `BusinessContext` adapt words, marketing themes, business contact information and regional copy. **Industries share the core booking schema**; changing an industry does not change order ownership or automatically implement vertical-specific compliance.

Admin navigation is assembled by `Admin/Menu` and registered screen classes. Operational areas include Bookings, Dashboard, private Inbox, Messages & alerts, Booking catalogue, Team/My hours, Loyalty, Plans, Marketing, Reputation, Storefront, Booking rules, Payments, Business profile and Terminology. Subordinate tools include quote editing, payment review, booking details, service plans and reward management. Capabilities and enabled features determine visibility.

## 4. Persistence and authoritative state

The `src/Database/Schema.php` baseline returns **36 HVACB table suffixes** (with the site's `$wpdb->prefix` and `hvacb_`), grouped here for discovery:

| Area | Schema suffixes |
| --- | --- |
| Booking and order linkage | `bookings`, `booking_items`, `booking_activity`, `notice_log`, `order_links`, `order_operations`, `deal_line_map` |
| Quotations | `quotes`, `quote_events`, `quote_revisions` |
| Business and team | `businesses`, `staff`, `staff_schedule`, `staff_time_off` |
| Service plans | `plans`, `plan_services`, `entitlements`, `entitlement_ledger`, `entitlement_visits`, `visit_offers` |
| Growth and referrals | `referral_attributions`, `growth_events`, `growth_redemptions` |
| Reputation | `reputation_cases`, `reputation_case_history`, `reputation_events` |
| Attention and delivery | `notification_events`, `notification_threads`, `notification_thread_events`, `notification_decisions`, `notification_batches`, `notification_batch_events`, `notification_dispatches`, `notification_devices` |
| Service controls | `rate_limit_windows`, `crm_contact_index` |

Avoid editing stored native orders as if they were HVACB tables: purchase totals, tax, charges, refunds and subscription invoice truth belong to FluentCart. Do not issue raw points by editing HVACB records; myCred integration, immutable event keys and customer locking define safe points writes. `PaymentSchema` and `TeamSchema` may add booking/staff columns outside the baseline's initial snapshot; always read actual installed schema when planning migrations. The SQL names are **schema suffixes**, not independent provider tables.

Important records:

- Booking rows and booking-item snapshots are HVACB's service history. `BookingRepository` provides idempotency lookup, guarded transitions, customer-scoped queries and order-link joins.
- `order_links` associates one booking with its native order; order operations and reaction logic help prevent applying the same settlement/refund consequence twice.
- `notice_log` enforces per-booking/per-message claim-first dispatch. Its existence represents an attempted/claimed notice event, subject to specific failure retry logic described below.
- Entitlement ledgers and growth event IDs provide stable reversal and retry keys; replays must not duplicate grants, spent units, awards or deductions.
- `notification_*` tables separate immutable source event, thread, attention decision, prepared batch, dispatch and device subscription.

## 5. Booking creation and lifecycle

### Supported business flows

Customer booking, scheduled appointments, immediate/walk-in service, staff-assisted bookings on behalf of customers, enquiries with unpriced/estimated work, quotations, and quote-to-order conversion share common booking records. Staff entry is a permission-gated storefront mode (`hvacb_staff_booking`) and **not** permission inferred from visiting the public storefront. Online guests must verify their email with a one-time code to create a booking; staff entry has its own capability and customer-benefits constraints.

`Frontend/BookingForm` supplies the cart/booking sheet and read-only client config. `Catalogue/BookableCatalogue` and `LineResolver` translate actual FluentCart products/variations into bookable lines; the server checks live price and eligibility again. `Rest/BookingController::create` validates the request, identity, booking mode, payment choice and staff-entry rules, then hands control to `Booking/BookingService`.

**Authoritative booking service sequence (see `BookingService`):**

1. Validate the customer/request and replay an existing result on a repeated idempotency key.
2. Resolve bookable FluentCart lines again, rather than trusting browser prices or calculations.
3. Under the applicable staff/day slot lock, recheck availability and create a pending reservation.
4. For a priced, non-enquiry booking, apply eligible plan cover first, then points/rewards to the remainder, with customer locks and compensating rollback on failed order creation.
5. Create the native FluentCart order, link it, commit a `success` booking and emit `hvacb_booking_created`. Native tax, final total and payment settlement are subsequently synchronized from the native order.
6. An **enquiry** is a valid booking without a final order, points or plan consumption; it must be priced/authorized through the quote path before fulfilment.

Failed order creation must not strand spent points, consumed entitlements or an occupied slot. Payment/CRM follow-up errors must not invent a second order or misrepresent an already-created valid booking as failed. The code contains compensation, guarded transitions and reconciliation paths: preserve them.

### Lifecycle state machine

`Booking/LifecycleRules` is pure policy, and `Booking/BookingLifecycle` is the authenticated WordPress shell for permission checks, compare-and-set persistence and hook emission. Main actions:

| Action | Key condition/result |
| --- | --- |
| `confirm` | `requested` → `confirmed` for a successful booking |
| `begin` | confirmed, non-enquiry, not started → in progress |
| `complete` | confirmed, non-enquiry, not-started/in-progress → completed; service date cannot be future |
| `no_show` | confirmed scheduled visit whose end time has passed |
| `reschedule` | requested/confirmed scheduled visit, not started; new slot rechecked and event emitted |
| `decline` | requested and not started → cancelled/declined |
| `cancel` | active, not completed → cancelled; completed service needs correction/refund, not cancellation |

A test booking or failed/cancelled row cannot be advanced through the normal lifecycle. Human actions are scoped by `BookingLifecycle::may_manage` and `Core/AccessControl`; policy-driven decisions are separately authorized. Never bypass `LifecycleRules`, the compare-and-set update, or the event hook simply to make the screen show a new status.

## 6. Availability, assignment, booking timing

`AvailabilityService` loads staff weekly hours, time off, busy and held bookings; `ScheduleResolver`, `SlotEngine`, `Intervals`, `DailyLimit`, `StaffPicker` and `SlotLock` calculate collision-free slots with duration, buffers, step, daily limits and horizon. A slot shown in the browser must be **revalidated under lock at reservation time**. Team assignment is governed by `Team/Assignment` and pure `AssignmentRules`: modes include automatic eligibility, customer choice and a **shared/unassigned queue**; source and staff restrictions are tracked. Returning customers may be routed to their usual team member when enabled. Technicians are scoped to bookings they are authorized to see or take.

**One canonical minimum-notice setting**: **Team > Booking timing**, `hvacb_availability.min_notice` (minutes). This governs advance-booking slots and the `Automation/WorkflowBooking` timed-acceptance check; there is no second "min lead hours" option. **Technician backdating:** `hvacb_backdate_days`, default **7** days, filter `hvacb_staff_backdate_days`. Owner/manager settings and customer-facing flow must consume these same rules; avoid parallel timings.

## 7. Quotations and conversion

`Booking/QuoteDrafts`, `QuoteOptions`, `QuotePricing`, `QuotePolicy`, `QuoteFlow`, `QuoteOrders` and admin quote screens implement: enquiry → versioned draft → send → decision (approve, decline or changes requested) → approved native order. Quotes use an expiring, hashed token, version/revision checks, public decision URL and audit history. A customer-approved version is authoritative for the decision; **the exact approved lines/pricing must still be server-rechecked** before FluentCart order creation. Direct legacy enquiry conversion is retired in favor of an approved quote. Quotes are **not** native orders until converted; do not create an invoice or collect estimated payment as if the quote were settled.

Quote-specific notification hooks include `hvacb_quote_sent`, `hvacb_quote_approved`, `hvacb_quote_declined`, `hvacb_quote_changes_requested`, and `hvacb_quote_ordered`.

## 8. Commerce, payment, partial receipts and refunds

`Commerce/OrderAdapter` creates native FluentCart orders through the supported integration surface and maintains the booking link. `OrderReactions` observes FluentCart `order_created`, `order_paid`, `order_status_changed`, `order_refunded`, `order_updated` and reconciles linked orders in a **five-minute sweep**. `ReactionPlanner`, `ReactionRunner`, `SettlementRule` and supporting order-operation records make settlement, refund and cancel consequences replay-resistant.

`Payments/PaymentRules` defines modes: `online` (through a ready FluentCart gateway), `upi` (manual transfer), `bank` (manual transfer), `pay_at_visit`, and `none` for zero-due/enquiry. A paid booking that relies on offline native-order creation needs the requisite native FluentCart gateway enabled; no valid payment choice means fail closed. Manual booking UPI is **not** the same transaction path as the optional `Payments/Gateway/UpiManual` FluentCart storefront checkout gateway.

`PaymentChoice` validates and records the chosen method, presents instructions after booking (bank/UPI details are not pre-exposed in the public config), and accepts a restricted customer's **"I have paid" report** for manual methods. It is evidence to be reviewed, **not a settlement event**. `PaymentReview` is the authoritative permission-checked route for an owner/finance operator or narrowly authorized technician to attest a receipt. `PaymentWriter` records permitted offline receipts against FluentCart native financials; `SettlementRule` reads the native net balance.

**Payments and safety invariants:**

- Use final tax-inclusive native order totals, integer minor units and provider-authenticated events.
- `PartialPayments` computes shared deposit limits but native gateways may participate **only if** their existing-order payment flow can correctly collect a partial amount.
- `CustomCheckoutGuard` prevents FluentCart existing-order checkout from accidentally charging the **full** total of a part-paid order. It runs even if other HVACB features are disabled.
- `LateFailureShield` protects a settled Razorpay transaction from a stale later `payment.failed` webhook. It is compatibility-specific; test with actual installed gateway versions.
- `OnlineHold` creates a temporary slot-holding placeholder for pay-now attempts. It becomes a normal successful booking only on verified gateway settlement, or is released when the hold expires. The placeholder must not be treated as completed work or a standard `success` booking.
- `HoldSweep` expires appropriate unpaid UPI/bank or online holds on a five-minute schedule, with in-flight payment checks. Cancellation, expiry and refund paths share guarded reversal logic for spent rewards/points.
- `SubscriptionCollections` reads native renewal invoices; only a permitted finance role may attest money. No timer/customer button can mark a renewal paid.
- Never treat a late webhook, manual report, screenshot or customer-return page as the authority for settlement. Reconcile against the native order/transaction.

## 9. Plans, entitlements and subscriptions

`Plans/PlanService` owns plan definitions and service entitlements, with `PlanStore`, `EntitlementStore`, `EntitlementRules`, `PlanGrants` and an append-only entitlement ledger. Plan use is quoted server-side against the cart, service scope, date, available units and customer identity; it consumes units under a **plan-specific lock**. One booking/entitlement ledger key ensures replay safety. If a booking/order is cancelled before service or refunded under policy, units may be returned once; late cancellation, already-used plans and source refunds may require an operator decision.

`Plans/VisitService` supports scheduled visits in reminders mode. It creates expected visits for an active entitlement, associates the first open visit with actual consumption, reopens returned visits, records completion and recalculates unbooked dates on extensions. Scheduled visit nudges and team summaries are separate from automatic work completion.

`Plans/SubscriptionBenefits` listens to native FluentCart subscription activation/renewal/order events and grants eligible plan benefits **only after native payment/activation eligibility**, including explicit handling of renewal edge cases and refunds. Do not grant recurring entitlement merely because a recurring product appeared in the cart. `Plans/PlanMail` and `PlanEmail` provide plan activation, use, expiry and visit messages. Optional subscription reminders use **native renewal invoice dates/balances**; they do not charge, settle or alter native status. Feature readiness depends on the plans switch and appropriate FluentCart configuration.

## 10. Loyalty, rewards, referrals and growth

**Points:** `Loyalty/Services`, `MyCredLedger`, `PointsLedger`, `PointsSettler`, `PointsMath`, `RedemptionPipeline` and `Growth/GrowthEngine` connect completed/settled service events to myCred. The engine records unique earning-event IDs and may leave awards `pending_user` until a contact has a verified customer portal account. Order payment and service completion can arrive in either order; issuing points must depend on both where the rule requires it. Refunds reverse eligible points proportionally with stable references; points spending is separately locked and returned if order creation fails.

**Rewards:** `Growth/RewardsService` defines configured earning and redemption terms; `RewardIssuer` issues held vouchers, optionally subject to owner approval; `RewardApplier` applies fixed discounts or full-discount qualifying add-ons; `Loyalty/RewardPlan`, `UnifiedRuleStore` and `UnifiedRuleEngine` track first-booking, milestones and other opt-in rules. Rule IDs and historical award snapshots remain stable after an owner changes or retires an offer. Never retroactively issue newly enabled rules.

**Referrals:** `Growth/ReferralAttribution` uses a signed referral identity and one-per-email attribution enforcement. The friend/referrer benefit is tied to a **completed AND fully paid** qualifying booking. Sharing a link or simply registering is not proof. Unused attributions can be released after failed order creation; refunds and missing contact linkage have recovery/reconciliation paths.

**Win-back:** `Growth/WinBackEngine`, `WinBackEligibility`, `WinBackDelivery` and `WinBackRewardOptions` identify eligible lapsed customers and create native incentives, typically one per last completed-paid service cycle. MailerPress is triggered **only after a real reward exists**, and consent/booking suppression is rechecked before dispatch.

**Scratch cards:** `Loyalty/ScratchService` presents **pre-determined** earned awards, not a chance-based lottery. A scratch is a reveal/delivery format; do not duplicate the award when revealing it. Refunds/source loss invalidate unused benefits as specified by the issuing rule.

**Optional expiration:** `Loyalty/PointsExpiry` expires balances by inactivity only when the owner configures a period; merely having the module present does not enable expiry.

### Give a reward (manual gifts and adjustments)

- **Owner:** `Loyalty\RewardGrantService` (one path for every entry point), `RewardGrantPolicy` (pure rules, frozen terms, state machine), `RewardGrantRepository`, `RewardGrantSettings` (option `hvacb_gift_settings`), `Admin\GiveRewardPage`, `Notifications\RewardGiftMail`, scratch part in `Loyalty\ScratchService` (`issue_manual`, `run_release`).
- **Record:** table `reward_grants` is an orchestration and audit record. Points stay in the points ledger (reference `hvacb_manual_reward`, id = grant id) and vouchers in `growth_redemptions` (key `hvacb_gift_<grant_key>`). The grant never holds a balance. A gift's terms are frozen in `snapshot` and its fingerprint is `payload_hash`; the same confirmation key with different terms is refused.
- **States:** `reserved` (held for a customer with no verified account) -> `allocated` -> `issuing` -> `issued`; `needs_review` when the outcome is uncertain; `cancelled` only before delivery starts. Delivery runs under `CustomerLock`, checks the native reference first (myCred `has_entry`, redemption key, scratch `card_key`) and so is safe to repeat after a crash. Uncertain outcomes are never retried automatically.
- **Identity:** the recipient is resolved from the contact record and must be the verified portal account of that same contact (`PortalCustomer::for_email`). A held gift stores the email it was held for and is released only on `hvacb_email_verified` for that same email. Phone numbers and changed emails never bind a gift.
- **Delivery:** `immediate`, or `scratch`. A scratch gift creates a `source_type = 'manual'` card (`card_key = gift_<grant_key>`) with the frozen prize; nothing is paid until it is opened. At the deadline `ScratchService::run_release` (one-time event `hvacb_gift_release`, always registered) opens due manual cards; manual cards never expire.
- **Email:** separate from delivery (`notify_state`: not_requested, pending, sending, sent, failed). A failed or switched-off email never changes the gift. A scratch gift's email never names the prize.
- **Permissions:** `hvacb_issue_rewards` and `hvacb_adjust_points` are owner-tier capabilities. The owner may allow Manager to give rewards (`Permissions::manager_only()`, off by default, never Staff). Managers are limited by `manager_max_points`, `manager_max_value_minor` and `manager_daily`; the daily count is `reward_grant_counters`, raised by one conditional UPDATE. Only a user holding `hvacb_manage_team` can change gift settings, so a manager cannot raise their own limits. A free service needs the owner tier, a verified account and a service that still exists.
- **Adjust points:** `kind = adjust_points` in the same table, reference `hvacb_manual_adjust`, off by default (`adjust_enabled`). It never clamps: an amount above the balance is refused at review and again under the lock.
- **Hooks:** `hvacb_gift_retry`, `hvacb_gift_mail`, `hvacb_gift_release` (one-time events), `hvacb_gift_email` (filter), `hvacb_email_verified` (listener). Audit actions: gift_allocated, gift_reserved, gift_bound, gift_issued, gift_needs_review, gift_cancelled, gift_email_resent.

## 11. Bit CRM and customer identity

`Integrations/BitCRM/BitCRMService`, `BitCRMGateway`, `CRMQueue`, `CRMPostSync`, `InvoiceMirror`, `BitCRMOwnerGateway` and related rules translate booking/order/staff facts into CRM contacts, deals, ownership, notes and invoice-related records. Queue and retry semantics decouple operational booking success from transient CRM failures. Do not create duplicate orders because a CRM synchronization attempt failed. The CRM is generally a **write-side integration**, not a replacement for FluentCart customer/address truth.

Identity modules (`Identity/EmailIdentity`, `EmailIdentityRules`, `BookingCustomerLogin`, `VerifiedBookingPrefill`, `PortalCustomer`) centralize proof of customer email. Customer matching, saved address prefill, points and plan visibility require verified identity or appropriately scoped staff capability. **A shared/recycled phone number is not sufficient proof** to inherit an unrelated customer's private record. A booking OTP may create/access an eligible customer portal login but must never authenticate or elevate a staff, manager, owner or other privileged WordPress account. Verification-backed invoice hold/release is handled by `BookingMail::send_invoice` and `release_invoices`.

## 12. Transactional emails — current implementation

Native booking emails are built by HVACB, not by MailerPress. `Notifications/BookingEmail::build` creates transactional message content; `TransactionalLayout::wrap` applies the business's branded email layout; `BookingMail` sends normally through **`wp_mail`**. `hvacb_booking_email` can intercept the message for a different transport, and `hvacb_booking_event` advertises the eligible booking event to listeners/automations. `Notifications/EmailCatalogue` is a virtual, per-site catalogue and `EmailStudio` previews each message. An owner may additionally give a message an editable MailerPress **design**; the design changes only the content of the native send (see "Owner-editable email designs" below). Marketing campaigns and workflows belong to the separate Marketing subsystem.

Owner-facing customer-email control is under **HVACB > Marketing > Transactional Emails** (`page=hvacb-marketing&tab=transactional`), which renders `EmailStudio` and links to the existing notice settings (`hvacb_booking_emails`, `hvacb_booking_email_text`, `hvacb_account_emails` and plan-mail settings). **Messages & alerts** is the separate operational-attention/push area; legacy customer-email URLs redirect to the transactional screen. The owner can switch supported kinds and change supported wording; transactional emails use the business brand. The kinds defined by `BookingEmail::KINDS` are:

`enquiry_received`, `request_received`, `confirmed`, `declined`, `rescheduled`, `cancelled`, `reminder_24h`, `reminder_same_day`, `completed`, `points_earned`, `no_show`, `invoice`, `payment_received`, `payment_due`, `payment_failed`, `refunded`.

`no_show` is **off by default**. Other kinds have their respective enabled/eligibility gates. Customer/account/plan/subscription emails have their own modules and switches; do not treat the booking list as the entirety of possible emails.

**Withdraw.** `RewardGrantService::withdraw()` is owner-tier only and not tied to the Give a reward switch. Under the customer lock it moves the stored voucher `issued` to `void` by compare-and-set and writes a `withdrawn` marker (grant id, actor, time) into the voucher data; only then does the grant move `issued` to `withdrawn`. A voucher in any other state is refused as in use. If the second write is interrupted, repeating the action completes it because the marker names the grant. `RewardGrantPolicy::is_withdrawable()` limits it to delivered immediate voucher kinds with a `redemption:` reference. `withdraw_voucher()` extends this to any ready voucher: a gift-backed voucher (key `hvacb_gift_<grant_key>`) is routed through its gift so both records agree; otherwise `RewardGrantPolicy::voucher_withdraw_block()` refuses points-bought vouchers (they go through the reward-rejection flow that returns the points), scratch prizes and accountless rows, and the same compare-and-set voids it with a `withdrawn` marker (grant 0).

### BookingMail dispatch invariant

**All native booking mail sends must go through** `BookingMail::send( $kind, $booking, $suffix, $extra )` (with `on`/`on_id` and invoice helper wrappers). Sequence in the inspected implementation:

1. Check the owner's switch, valid non-sentinel email, non-test/non-failed status, and enquiry-specific allowed kinds.
2. Compute `kind[:suffix]`; `INSERT IGNORE` a claim in `hvacb_notice_log (booking_id, kind, sent_at)` **before** triggering downstream work. An already-claimed key skips **both** the email path and `hvacb_booking_event`.
3. Trigger `do_action( 'hvacb_booking_event', $kind, $email, $vars )` for listeners; attach owner custom text; build the message and branded HTML.
4. Apply `hvacb_booking_email` filter; an external sender may take over by returning a non-array value.
5. Otherwise `wp_mail` the HTML. If native `wp_mail` returns failure, delete the claim so a subsequent call may retry. **Because the automation hook fires before native delivery, a retry after native failure can reannounce the event**. Do not assert exactly-once *external* delivery or durable MailerPress job completion; downstream handlers require their own deduplication/reconciliation.

Customer-facing transactional emails (booking, payment, completion, reminders) **must not depend on a promotional marketing opt-in**. Invoice sending may intentionally be *held until customer email verification*; a held invoice is not a marketing consent requirement. `BookingMail::release_invoices` sends held invoices after `hvacb_email_verified`.

### Booking events and reminder timing

- `hvacb_booking_created` chooses `confirmed`, `request_received` or `enquiry_received` according to booking mode/state; `hvacb_booking_confirmed` can send confirmed; cancelled/declined, rescheduled, completed and no-show emit corresponding email kinds.
- `hvacb_order_settled` produces `payment_received`; `hvacb_payment_failed`, `hvacb_order_refunded`, `hvacb_points_posted` support their respective kinds.
- The hourly `hvacb_booking_reminders` sweep selects eligible upcoming confirmed work and payment balances. `BookingEmail::WINDOWS` defines `reminder_24h` and `reminder_same_day`; reminders require an eligible booking that existed before the window opened. Payment-due reminders are amount-specific and exclude unresolved payment-report reviews.

### Special staff entry: "service already done" (preserve)

A team-entered booking explicitly marked **service already done** sends **only the completion/thank-you email and invoice**. `Rest/BookingController` temporarily registers an `hvacb_booking_created` listener at **priority 10** that preclaims `enquiry_received`, `request_received` and `confirmed` (and `payment_received` for an entry marked fully paid) in `hvacb_notice_log`, **before** `BookingMail` acts at priority 50. The listener is removed once creation returns. Ordinary online bookings, scheduled appointments and walk-ins retain their normal events and MailerPress listening behavior. **SmartNotifications/in-app operator messages are not suppressed** by this email-only exception.

### Transactional catalogue and business terminology

- **Implemented:** `Notifications/EmailCatalogue::entries()` exposes **26 stable virtual notification definitions**: 16 `booking.*`, two `account.*`, seven `plan.*`, and one required protected `identity.verification`. Keys are deterministic and distinct from display labels. Each definition records feature availability, native on/off state, group, and whether a fictional preview is permitted. **No MailerPress campaign/template is cloned just for listing it**; unused or disabled definitions stay available in the catalogue, subject to the owner's feature flags.
- **Implemented:** `MarketingPage` renders `EmailStudio` at `page=hvacb-marketing&tab=transactional`. The `admin_post_hvacb_email_studio_preview` path uses `EmailCatalogue::compose()` and synthetic facts; a preview never sends an email. It currently uses `EmailStudioLayout`, whereas native booking mail uses `TransactionalLayout`. **Preview and send therefore do not yet use one identical effective design renderer.** The studio's proposed `bookings@<site-subdomain>` identity is informational, not SMTP/domain verification.
- **Implemented:** `Core/BusinessConfiguration`, `IndustryProfile` and `TerminologyRegistry` supply industry type, branding and owner-selected vocabulary. `EmailCatalogue::compose()` injects the resolved booking word. Some `BookingEmail::build()` body sentences remain generic (e.g., “appointment” / “booking”), so complete industry-aware sentences are **not yet guaranteed** across every message.
- **Preview sample data:** `EmailCatalogue::sample_facts()` carries the sample balance as `due` and the sample visit date as `due_date`; `compose()` maps `due_date` onto `due` only for plan messages, which read it as a date.
- **Implemented current event routing:** `BookingMail::register()` subscribes to committed HVACB booking/settlement hooks; `BookingEmail::kind_for_new()` selects the initial kind; `BookingMail::send()` validates flags/state, claims `hvacb_notice_log`, announces `hvacb_booking_event`, renders and applies `hvacb_booking_email`, then normally calls `wp_mail()`. `AccountMail`, `PlanMail`, `Identity/EmailIdentity`, `QuoteMail` and subscription-reminder paths have their own guards. A design is used only through the validated snapshot mechanism below.
- **Provider boundary:** FluentCart native email sends also reach `wp_mail()`; it separately owns authoritative order/financial facts. MailerPress 2.2 exposes eight native FluentCart workflow triggers (order created/paid/refunded/payment failed and subscription activated/renewed/canceled/expired). Trigger availability does not replace all native FluentCart notices. Assign exactly one sender per actual notification purpose, protect mandatory invoices/receipts/access notices and test suppression rather than globally disabling native email.
- **Transport boundary:** HVACB hands messages to WordPress `wp_mail()`. Authentication (SPF/DKIM/DMARC), provider acceptance and inbox delivery belong to the site's SMTP/mail plugin and are the operator's responsibility. An "accepted" transport log is not proof of inbox delivery.

### Partial-payment receipts

`Notifications/BookingPartialPaymentReceipt` listens to `hvacb_booking_partial_payment_recorded( $booking, $cumulative_paid_minor )`, which is emitted **after** an authoritative payment record exists (by `OrderReactions::reconcile` on a new, still-partial paid balance, and by `PaymentReview` after an accepted report or recorded receipt). It sends through `BookingMail::send( 'payment_received', … )` with the notice key `payment_received:partial:<cumulative_minor>`, so each new cumulative balance is announced once and the unsuffixed `payment_received` claim stays reserved for full settlement (`hvacb_order_settled`). A failed send is retried at most three times by cron, re-reading the booking each time. The mailer never records money.

### Combined points email

When `hvacb_points_digest_v1` is `{enabled:true, activated_at:<UTC>}`, `PointsDigestBridge` replaces the per-award points emails with one itemised message per completed, fully paid booking (notice key `points_earned:booking_summary_v1`). It waits for CRM sync, committed settlement and a 180-second quiet period, uses `PointsDigestPlanner` / `PointsDigestRenderer` / `PointsDigestWorkerPolicy`, sends through `BookingMail::send`, and retries with bounded back-off. Bookings completed before `activated_at` are never summarised. While it is enabled `BookingMail` does not register the per-award listener. The digest reads processed `growth_events`; it never awards points. Activation seeds this option ON for a new site.

### Account and plan mail idempotency

- `AccountMail` (welcome / profile bonus) claims once per site+user+kind with an atomic `add_option` (`hvacb_account_mail_once_<sha256>`) before its single `wp_mail`; the claim is released on failure and a bounded retry (`hvacb_account_reward_email_retry_v1`, 3 attempts) runs only while the growth event is still processed and the myCred credit exists. Non-positive awards are rejected.
- `PlanMail::mail_claim()` gives `activated`, `used` and `expired` the same atomic once-only claim (identity: entitlement, entitlement+booking, entitlement+expiry date). `expiring` and the visit notices are governed by their own scheduling state.

### Owner-editable email designs (MailerPress)

**Principle:** HVACB keeps deciding *whether, when and to whom* a message is sent. A design only changes *what the message looks like*. There is no MailerPress send, workflow or batch for transactional mail, and never a second sender.

1. **Stable keys.** Each message has a key such as `booking.confirmed` or `plan.visit_offer` (`EmailCatalogue`). `identity.verification` is protected and can never be designed.
2. **Per-site draft.** `EmailCatalogueEditor` maps key → that site's own MailerPress draft campaign in the option `hvacb_email_catalogue_edit_drafts_v1` and provides the "Edit in MailerPress" / "Prepare & edit" actions (Message Catalogue, and beside each switch on the customer-email settings). Campaign IDs are site data; none is hard-coded in the plugin.
3. **Validation.** A saved draft is checked: editor blocks and compiled HTML must agree; only the key's allow-listed `[[HVACB:…]]` text tokens may appear and never inside attributes or CSS; images and links must be same-site HTTPS; marketing merge tags and unsafe HTML are rejected; and the wording must be true for the event (for example a request acknowledgement may not claim confirmation or payment).
4. **Immutable snapshot.** A valid revision is stored as a SHA-256-addressed, non-autoloaded option and the key's binding points at it. Sending reads only the snapshot, never the mutable campaign. An invalid later save leaves the last good snapshot in force; with no snapshot the native message is sent.
5. **Publication policy.** `hvacb_email_auto_approval_v1` lists the keys whose valid saves publish automatically after a 120-second quiet period (a five-minute scan, `hvacb_email_design_revision_scan`, also catches subject-only changes). A key not listed is never auto-published. Publishing never sends an email.
6. **Rendering at send time.** Tokens are filled from the real event facts (`BookingMail::vars`, `AccountMail`, `PlanMail` facts) and HTML-escaped. Missing required facts fall back to the native message.

| Family | Keys | Module(s) | What the design may change |
| --- | --- | --- | --- |
| Confirmed | `booking.confirmed` | `EmailDesignBinding`, `EmailConfirmedAutoApproval` (options `hvacb_email_design_binding_v1`, `hvacb_email_design_approved_v1_<hash>`) | Whole message; calendar/WhatsApp extras and `.ics` are appended afterwards by `BookingMailExtras` |
| Request received | `booking.request_received` | `EmailRequestDesign`, `EmailDesignAutoApproval` (options `…_binding_v2`, `…_approved_v2_<hash>`) | Whole message |
| Enquiry received | `booking.enquiry_received` | `EmailEnquiryDesign` | Whole message |
| Status & reminders | `booking.declined`, `rescheduled`, `cancelled`, `completed`, `no_show`, `reminder_24h`, `reminder_same_day` | `EmailNativeNonFinancialDesign` with `EmailBookingLifecycleContract`, `EmailBookingReminderContract` | Whole message |
| Financial | `booking.invoice`, `payment_received`, `payment_due`, `payment_failed`, `refunded` | same engine + `EmailBookingFinancialContract` | **Introduction only**: the complete native financial record (lines, tax, totals, links) and, for invoices, the native subject are preserved |
| Loyalty | `booking.points_earned`, `account.welcome`, `account.profile_bonus` | same engine + `EmailLoyaltyDesignContract`, `EmailAccountRewardsDesign` | Introduction only; native points, balance and links preserved |
| Plans | seven `plan.*` keys | same engine + `EmailPlanDesignContract`, `EmailPlanDesignAdapter` | Introduction only; native units, dates and signed visit-offer links preserved |

The engine for the last four families stores bindings in `hvacb_email_native_design_bindings_v1` and snapshots in `hvacb_email_native_design_snapshot_v1_<hash>`. Filter priorities on `hvacb_booking_email`: designs at 100–115, the combined points digest at 999999, the points introduction after it at 1000001, `BookingMailExtras` at 999. Account and plan designs use the content-only filters `hvacb_account_reward_wrapped` and `hvacb_plan_email_wrapped`, which run before each sender's single `wp_mail`.

**AI authoring.** WordPress Abilities under `hvacb-email-design/*` (`get-authoring-context`, `list-notifications`, `inspect-notification`, `list-enabled-design-brief`, `get-editor-link`, `prepare-editor-draft`, plus per-key draft checks and audits) give a connected assistant the business terminology, branding, allowed fields and rules for each key without exposing customer records. Creating and publishing designs requires `manage_options` and `mailerpress_manage_campaigns`. A purpose-specific business-owner permission for this is not yet built.

**Known structural debt.** The three earliest keys (`confirmed`, `request_received`, `enquiry_received`) each have their own binding module and option names; the later 21 share one engine. Behaviour is equivalent, but folding the first three into the shared engine (with a one-time option move) would remove roughly 2,000 lines. `EmailDesignAdmin` and `EmailRequestDesignAdmin` still register manual approve/revert handlers whose on-screen panels were removed in favour of the Message Catalogue.

**New site.** A fresh installation has no drafts, no snapshots and no publication policy, so every message is the native HVACB design until the owner prepares one. Designs, snapshots and the policy are database records and survive plugin file updates; a plugin ZIP is not a backup of them.

## 13. Marketing, consent and authorization

`Marketing/MarketingSync` synchronizes consent-aware customer facts to MailerPress; it does **not** treat a booking itself as a subscription request. Contact upserts suppress MailerPress confirmation side effects unless the customer explicitly ticked the offers box. HVACB records consent intent and lets **MailerPress's confirmation link** decide the subscribed state. It must never mark an unconsenting customer subscribed. Tags are stable **semantic roles** (new/returning, scheduled/immediate, verified/pending, plan status), while service/category history is represented through fields rather than a tag explosion. All sync is gated by owner switches and provider availability.

`Marketing/AudienceEngine` owns business definitions and selection rules for smart audiences; **MailerPress Pro** owns dynamic segment records and membership evaluation. Synchronizing audiences is not marketing send permission.

`Marketing/MarketingPrograms` records **six owner-requested outcomes** (repeat bookings, win-back, VIP, reviews, promotions, referrals) and separately links execution workflows/campaigns. A request is a specification, not a send authorization. The persistent link is a validated program key → MailerPress **workflow ID + campaign ID** (optional segment IDs), and an existing enabled workflow is not eligible for initial linking. `MarketingActivation` requires explicit **owner approval** of the linked campaign/workflow and enforces pause/review states. Never auto-enable a campaign because an assistant created an audience, a workflow exists or an owner clicked a high-level goal. Suspended in-flight jobs may require human review. `CampaignBuilder` now only supplies shared email brand facts and the read-only status of a linked workflow (plus pausing the managed win-back workflow). HVACB has no campaign factory: campaigns are authored in MailerPress.

Promotional marketing opt-in and transactional service notices are independent. Win-back delivery additionally rechecks consent, incentive issuance and suppression when dispatching.

### AI/Claude marketing capability boundary and owner privileges

- **Implemented provider-neutral AI context:** `Marketing/CampaignFoundation` produces brand information, design-system rules, creative playbooks, drafts' guidance, readiness and validation for six marketing goals. `Marketing/MarketingAbilities` registers constrained WordPress Abilities API operations, including `get-brief`, `get-campaign-guide`, `get-creative-direction`, `validate-email-draft`, `review-creative-sequence`, `get-activation-readiness` and `preview-audience`. Where installed/connectors permit, ChatGPT and Claude can consume these without rewriting the plugin; merely having the abilities does not mean a complete AI campaign has been authored, saved, linked or approved.
- **Implemented segmentation:** `AudienceEngine::presets()` declares **18** built-in business-aware audience definitions, with optional owner-defined expansions. HVACB owns each audience's business meaning; MailerPress Pro segment records and query evaluation own membership. Sendable segments have explicit subscribed-contact gating; `MarketingSync` does not treat an ordinary booking as promotional consent.
- **Permissions are deliberately different:** `MarketingAbilities` exposes `link-program` with `manage_options` permission, and `MarketingPrograms`' REST program-link endpoint also requires `manage_options`. MailerPress uses dedicated `mailerpress_manage_templates`, `mailerpress_manage_campaigns` and `mailerpress_manage_automations` capabilities. The HVACB `hvacb_manage_campaigns` capability alone does not grant all of those. Owner self-service through AI needs a purpose-specific permission design, not an administrator role.
- **Marketing workflow execution:** MailerPress's `SendEmailStepHandler` resolves a `template_id` setting to an **automation campaign row**, renders context/merge tags, then calls the active MailerPress email provider. Transactional `BookingMail` does not use this workflow step today. Existing campaign/win-back drafts must be preserved, never silently activated or duplicated.
- **No-code target:** for the six currently registered marketing programs, ChatGPT/Claude should eventually prepare editable designs/workflows, link using authorized operations and hand activation to the owner's existing review process without source-code edits. Arbitrary *new campaign content* can be data-only; an entirely new HVACB managed program objective or event adapter may still require an explicit plugin feature release.

## 14. Smart Notifications, inbox and Web Push

The **Smart Notification Engine** observes authoritative booking, payment and quote events; it does not replace transactional mail or mutate booking/FluentCart/myCred financial state.

1. **Event capture (F1):** `SmartNotifications`, `DomainNotificationAdapters` and `NotificationJournal` record immutable, keyed source events in `notification_events`.
2. **Recipient and policy (F2):** `NotificationComposer`, `RecipientAccess`, `NotificationPolicy`, `NotificationThreads`, `NotificationDecisions` and related helpers create private conversations and decide urgency/batch/quiet-hours eligibility. The policy is deterministic and **does not send mail or push**.
3. **Preparation (F3):** `NotificationBatchProcessor` revalidates queued attention and safely prepares batches; it is not itself the delivery transport.
4. **Delivery:** `PushDeliveryWorker` optionally dispatches to opt-in browser devices through `PushTransport`/`PushCrypto` when HTTPS, keys, server support and owner settings are ready. Push acceptance by an external relay is **not proof of user receipt or reading**. `PushApi` manages authenticated subscription/preferences/revocation.
5. **Inbox:** `Rest/InboxRoutes`, `InboxQuery`, `InboxLanes` and `NotificationThreads` serve capability-checked thread lists, timelines, read/read-all, snooze and case status. Staff visibility must be scoped to their records.

`NotificationSettings` options include modes `balanced`, `quiet`, `detailed`, quiet hours (defaults **22:00–07:00**), digest hour (default **08:00**), optional team digest/push, subscription-reminder controls and engagement-pausing while service cases are open. These are **attention decisions**; they do not grant marketing consent or bypass permission checks.

**Shared email remains intentionally disabled:** `ExternalAttentionGate::evaluate( ..., 'email' )` fails closed with `no_shared_email_sender`; `EventRegistry::delivery_stage()` reports `in_app_only`. The Smart Notification Engine's event journal, customer/team thread projections and attention policy **are not a second customer email pipeline**. Existing BookingMail/PlanMail transactional paths continue separately. The Channels screen may show a configured email concept but cannot establish an actually delivered customer message.

## 15. Operational automation vs human decisions

`Automation/WorkflowPolicies` stores acceptance and service-start/complete modes in the existing `hvacb_booking` option, not a parallel workflow database. Supported modes: `automatic`, `one_tap`, `timed`, `manual`. Defaults are **immediate bookings: automatic**, **scheduled bookings: manual**, **service start/complete: manual**; configurable delays are separate from the **single** advance-notice option under Team.

`WorkflowBooking` schedules/rechecks acceptance; `WorkflowService` emits expected/progress attention but **does not silently write actual service completion**; `WorkflowPayment` raises payment-review tasks but cannot attest cash from a timer. `WorkflowActionLinks` provides expiring, single-use, user-authorized **POST attestation** for the appropriate human action; opening a link with GET should not change money or service state. `WorkflowEvents` writes staff-visible booking activity without duplicating an audit action on replay.

Always recheck current booking state, appointment/team availability, permission and native payment state **at the moment of action**, not when a link was generated or a timer scheduled.

## 16. Reputation, service recovery and owner trust

`Reputation/Feedback` manages the customer post-service feedback/review route and event tracking. External review destinations (for example Google) are separate services; an outbound click or form interaction is **not proof that a review was posted**. `Reputation/HybridBuilder`, `QuestionConfig`, `ChoiceLibrary`, `WritingStudio` and service context configure industry/service-specific questions and copy.

`Reputation/Cases` creates one authoritative **booking-linked service-resolution case**, supports internal history and owner/staff status actions, and prevents a technician from accessing another technician's private case. Creating a case does not create a new FluentCart order or Bit CRM deal. Marketing engagement may be suppressed while a case is open according to the notification/engagement policy.

## 17. Customer storefront, privacy and identity

`Storefront/Shell` enables `[hvacb_storefront]` with its own canvas/theme-independent presentation, navigation and business branding. `Storefront/Pages`, `Home`, `Data`, `Hours`, `Rewards`, `Brand`, `Settings` and other modules render service discovery, contact, opening hours, rewards and plan overview. Customer-specific account, balance and entitlement data must be fetched **after render**, over authenticated/verified APIs; public page HTML is intended to remain cache safe. `Storefront/MemberController` provides `GET hvacb/v1/storefront/me` for signed-in summaries.

Staff-assisted booking never implies permission to redeem a customer's plans, discounts or held rewards merely because staff know the phone or email. `Loyalty/StaffBenefits` supports owner-selected **customer-code** verification by default, or an explicit trusted-staff mode with audit. Authentication and member prefill must use the same identity boundary.

## 18. REST and external HTTP surface

The primary REST namespace is **`hvacb/v1`**, with route registration in `src/Rest`, `Notifications`, `Storefront`, `Marketing` and other modules. Representative implemented endpoints:

| Route(s) | Purpose / guard |
| --- | --- |
| `GET /staff`; `GET,POST /slots` | Availability and assignment; `AssignmentRoutes` deliberately overrides the base booking controller's routes for mode-aware behavior |
| `POST /bookings` | Create booking; must validate identity, availability, price, payment, rate limits and staff context |
| `POST /booking-tax-preview`, `/loyalty/booking-quote` | Display-only estimates; server recomputes on booking |
| `POST /booking-address-prefill`, `/customers/match` | Verified customer's FluentCart prefill and staff-only customer lookup; privacy gates matter |
| `POST /otp/send`, `/otp/verify` | Booking email-code challenge; rate limiting and privilege separation required |
| `/payments/report`, `/payments/online-handoff` | Customer manual-payment report and guarded native gateway handoff |
| `/plans/mine`, `/plans/options` | Verified/signed-in plan viewing and quoting |
| `/rewards/mine`, `/rewards/verified`, `/rewards/otp/*`, `/rewards/scratch/{id}/reveal*` | Scoped balance, redemption/scratch visibility and customer verification |
| `/inbox`, `/inbox/threads/{id}/read`, `/timeline`, `/snooze`, `/inbox/read-all`, `/inbox/cases/{id}/status` | Authenticated and capability-checked operator inbox/cases |
| `/notifications/preferences`, `/notifications/push/status`, `/notifications/push/devices*` | Authenticated push preferences, subscriptions and device removal |
| `GET /storefront/me`, `GET /marketing/prerequisites` | Private member summary and marketing readiness/approval visibility with their own checks |

This is a **map, not a complete generated OpenAPI specification**: additional routes are registered inside their modules and admin-post handlers. WordPress `permission_callback => __return_true` on a public endpoint means the **callback** must enforce its own rate limit, OTP, ownership, staff scope and privacy checks. Do not assume a public route is safe solely because it has input sanitization; abuse/IDOR testing is required. Do not expose actual contact details or order/benefit records to an unverified caller.

## 19. Important action hooks and consumers

| Hook | Typical producer/consumer significance |
| --- | --- |
| `hvacb_booking_created` | Booking committed; mail, CRM, assignment, notifications and other bounded follow-up |
| `hvacb_booking_enquiry` | New enquiry without a native financial order |
| `hvacb_booking_confirmed`, `hvacb_booking_started`, `hvacb_booking_completed` | State-machine outcomes; transactional mail, operational/workflow and reward/plan checks |
| `hvacb_booking_cancelled`, `hvacb_booking_no_show`, `hvacb_booking_rescheduled` | Cancellation, slot/reversal, customer notices and attention events |
| `hvacb_order_settled`, `hvacb_order_settlement_committed` | Native financial success reactions, pending rewards/referrals, entitlements and messages |
| `hvacb_order_refunded`, `hvacb_payment_failed` | Money reversal/failure consequences, service attention and benefit recovery |
| `hvacb_points_posted`, `hvacb_account_points_posted` | Booking and account loyalty consequences, customer message/scratch triggers |
| `hvacb_plan_granted`, `hvacb_plan_used`, `hvacb_plan_reversed`, `hvacb_plan_expired` | Plan notices, usage/visit scheduling and reversals |
| `hvacb_quote_sent`, `hvacb_quote_approved`, `hvacb_quote_declined`, `hvacb_quote_changes_requested`, `hvacb_quote_ordered` | Quote decision, customer follow-up and inbox |
| `hvacb_email_verified` | Verified identity; may release held invoices |
| `hvacb_booking_event` | BookingMail transactional notice announcement for integration listeners; **not** proof the email was delivered |
| `hvacb_needs_decision` | Raise human review rather than silently guessing about ambiguous money/service/referral state |

Handlers often run in multiple orderings and on retries. Consumers should be **idempotent**, reversible where appropriate and permission/identity-aware. Do not emit domain hooks before the underlying authoritative record is committed or let a follower write contradictory financial truth.

## 20. Cron, retry and reconciliation

Scheduled hooks (some conditional/feature-gated) include:

- `hvacb_order_sweep`: five-minute native order event reconciliation (`Commerce/OrderReactions`).
- `hvacb_payment_hold_sweep`: five-minute time-limited manual/online payment hold expiry (`Payments/HoldSweep`).
- `hvacb_booking_reminders`: hourly appointment/payment-due email selection (`Notifications/BookingMail`). Reminder wording is neutral about "today/tomorrow" and always shows the recorded site-local time.
- `hvacb_points_digest_send`, `hvacb_email_design_revision_scan` and the per-key design publish workers: combined points email and validated design publication.
- `hvacb_marketing_refresh`, `hvacb_marketing_daily`: consent-aware MailerPress contact/field sync (`Marketing/MarketingSync`).
- Plan visit/expiry, CRM retries, growth/referral recovery and win-back tasks are scheduled by their respective modules; inspect their registration and site scheduler when operating them.
- `hvacb_sne_prepare_attention`, `hvacb_sne_push_dispatch`: private attention preparation and optional push delivery; jobs may have provider/runtime prerequisites.

**WordPress WP-Cron depends on actual traffic or an external cron trigger**; the presence of a scheduled hook does not prove it ran. Monitor failures and idempotency when payment webhooks, scheduled jobs and human actions race. Keep retries bounded and operator-visible when ambiguity cannot be resolved automatically.

- Gifts: one-time events `hvacb_gift_retry` (bounded batch of due gifts, rescheduled only while work remains), `hvacb_gift_mail` (optional gift email, at most 3 automatic tries) and `hvacb_gift_release` (opens due scratch gifts). None is recurring.

## 21. Key WordPress options/settings index

| Setting | Ownership / note |
| --- | --- |
| `hvacb_business_configuration` | Business feature flags; plans default off |
| `hvacb_booking` | Booking rules, configured acceptance and service workflow modes |
| `hvacb_availability` | Scheduling (`min_notice` in minutes, limits, buffers, horizon) |
| `hvacb_backdate_days` | Technician backdate allowance, default 7, filter-supported |
| `hvacb_payments` | Manual/payment-choice configuration and hold settings |
| `hvacb_booking_emails`, `hvacb_booking_email_text` | Booking notice switches and owner custom wording |
| `hvacb_account_emails`, `hvacb_account_email_text` | Account transactional messages |
| `hvacb_notification_settings` | Attention modes, quiet hours, optional push/digests/reminders |
| `hvacb_marketing_switches` | MailerPress contact/offers switches |
| `hvacb_smart_audiences_v1` and related registry/status | Owner-defined audience rules and linked Pro segments |
| `hvacb_marketing_program_requests_v1`, `hvacb_marketing_program_executions_v1` | Requested business outcome vs connected assets |
| `hvacb_marketing_activation_approvals_v1` | Explicit authorization to activate a linked marketing workflow |
| `hvacb_schema_version`, extension schema versions | Installation/version checks, not financial source of truth |
| `hvacb_delete_data_on_uninstall` | Destructive uninstall toggle; normally off |
| `hvacb_points_digest_v1` | Combined points email switch and UTC activation cutoff |
| `hvacb_email_catalogue_edit_drafts_v1`, `hvacb_email_auto_approval_v1`, design binding/snapshot options | Per-site email designs (see §12) |
| `hvacb_dev_tools` | Enables developer QA abilities; absent on a normal site |

This is a curated list of **important** options, not a complete settings registry. Search each class's `OPTION`, `get_option()` and `update_option()` before renaming or migrating a setting; some modules have distinct data stores and custom tables.

- `hvacb_gift_settings` (Give a reward switches, default validity and reveal days, Adjust points switch, manager limits).

## 22. Permissions, security and reliability invariants

1. **Least privilege:** use `Core/AccessControl`, role guard, booking-scoped staff checks and explicit owner-only capabilities; avoid elevating a technician through OTP, referral, payment, customer-match or notification APIs.
2. **No identity leakage:** email verification/customer session (or explicit trusted staff capability) must precede access to points, plans, addresses, invoice copies, held rewards and other private data. Phone-only matches are informational, not authorization.
3. **Financial source of truth:** use FluentCart order/tax/transaction status; preserve the partial-charge guard and late-failure shield; never settle a payment from a browser statement, timer or event that was not reconciled.
4. **State transitions:** centralize booking state rules and write with concurrency guards. Never infer service completion from a notification, a scheduled expected-progress event or a paid order.
5. **Atomicity and replay:** keep booking slot locks/idempotency keys, plan and points/customer locks, durable unique event keys, versioned quote approvals, exact-once *local* notice claims and compensating rollback when provider order creation fails.
6. **Consent:** customer marketing subscription requires explicit customer request and MailerPress confirmation; marketing campaign sending needs distinct owner approval; transactional service notifications remain eligible without promotional consent.
7. **Notification semantics:** private journal/inbox is not email or push; a dispatch attempt is not human read; owner switches and recipient permissions must be checked at dispatch time.
8. **Provider changes:** FluentCart, MailerPress, Bit CRM, myCred and gateway APIs evolve; run integration tests with installed versions, especially order/checkout hooks, webhooks, CRM mapping and subscription renewals.
9. **Privacy/retention:** review contact identities, booking addresses, signed tokens/IP hashes, push subscriptions and logs under applicable privacy requirements before expanding data collection. Uninstall/retention behavior must be explicit.
10. **Operational observability:** make repeated failures, queue backlog, ambiguous refunds and unresolved reviews visible; do not claim delivery or grant success based solely on staging a task.

### Email design update-safety

**Implemented today:** WordPress options and MailerPress's own database tables store owner settings, segment records, templates, campaigns and workflow data independently of the HVACB plugin's PHP files. The ordinary code-update operation should leave those records intact; this is not a guarantee against destructive uninstall, database restore or unsafe migration. `uninstall.php` normally retains data but may delete it when `hvacb_delete_data_on_uninstall` is intentionally enabled.

**Rule:** no business owner or AI assistant should ever need to edit files under `wp-content/plugins/hvacb/` to design, revise or select an email for a supported key. Designs, snapshots, the publication policy, notification switches and terminology are database records that a plugin file update must leave untouched. New default wording may ship in code but must never overwrite an owner's design. A new event type, a new merge field or a new delivery contract still requires a plugin release.

**Documentation release hygiene:** edits made to `README.md` or `ARCHITECTURE.md` on a deployed installation are **plugin files** and may themselves be overwritten by the next plugin package. Copy approved revisions back to the canonical source repository and include them in the next distribution. Distinguish documentation of *implemented* behavior from the proposed contract above. A plugin update that implements the contract must update both files and migration/acceptance notes in the same release.

## 23. Developer change checklist and acceptance scenarios

When changing **booking logic**: validate online guest OTP, public vs staff modes, no-staff/shared assignment, reschedule under slot lock, quote approval versioning, booking replay, plan/points compensation, staff scope and `service already done` mail suppression.

When changing **payments/commerce**: test zero-cost plans, manual UPI/bank/pay-at-visit, "I have paid" review, partial/deposit, online gateway handoff, abandoned holds, double webhooks, late failure after settlement, native refunds, renewal invoices and cancelled/part-paid checkout protections.

When changing **loyalty/plans**: test payment-before-completion and completion-before-payment, first booking, milestone history, refunded rewards, points expiry, scratch reveal, entitlement return, late cancel, used-plan refund and native subscription renewal/reversal.

When changing **marketing/notifications**: test opt-in vs not opted-in, marketing requested but unapproved, owner-customized campaign, consent suppression, native transactional email send failure/retry, duplicate notice claims, quiet hours, no Web Push keys, device revocation, read/snooze visibility and open service-case engagement pause.

When changing **schema/integrations**: stage backup and migrations, provider schema compatibility, end-to-end CRM retry, customer identity collisions, capability checks, WP-Cron, PHP lint/static analysis and regression tests. The `composer.json` scripts `lint`, `cs`, `stan` are starting points, not substitutes for runtime tests.

**Source navigation:** `src/Core/Plugin.php` (registration), `src/Database/Schema.php` (storage), `src/Booking/BookingService.php` and `Booking/LifecycleRules.php` (booking), `src/Commerce/OrderReactions.php` and `src/Payments/` (money), `src/Plans/PlanService.php` (entitlements), `src/Growth/` and `src/Loyalty/` (rewards), `src/Notifications/BookingMail.php` and `src/Marketing/` (communications and consent), `src/Rest/` (public/private API), `src/Notifications/` and `src/Reputation/` (attention and service recovery).

## 24. Developer QA tooling

`src/QA/` holds administrator-only WordPress Abilities (`hvacb-release-qa/*`) used while developing the plugin: rollback-only native regressions that insert synthetic `.invalid` fixtures inside a database transaction, intercept `pre_wp_mail`, exercise the real senders/lifecycle and roll back; read-only preflights and privacy probes; a PHP source parse audit; and a synthetic preview sender. `QA/DevTools::register()` loads them only when `HVACB_DEV_TOOLS` is true or the `hvacb_dev_tools` option is set, as are the `send-controlled-test` and `run-native-regression` abilities in `EmailAuthoringContext`. Read-only contract smoke checks that live beside the code they check (for example `email-financial-contract-smoke`) stay available to administrators.

Rules for QA code: never send to a real customer; intercept mail; wrap fixtures in a transaction and verify zero rows remain; never hard-code a site's booking, order or campaign IDs; never write money, points or entitlements outside a rolled-back transaction.

## 25. Admin interface

- **Shell:** `Admin/Shell`, `ShellRules`, `AdminTheme`, `assets/css/admin-shell.css` give business roles a branded sidebar (business logo/name, sections Today / Customers / Catalogue / Grow / Set up) and a quiet top bar. Administrators can switch to the technical WordPress view.
- **Design system:** `assets/css/hvacb-ui.css` is enqueued by `Admin/Menu::design_system()` at priority 999, after every per-screen stylesheet. It defines the `--ui-*` tokens, restyles WordPress primitives inside `.wrap.hvacb-admin` (headings, `.button`, fields, `.widefat` tables, `.notice`, `.nav-tab-wrapper`) and maps the older class families (`hvbr-`, `hvm-`, `hmes-`, `hvmp-`, `hvacb-audience-`, `hvacb-rep-`, `hvacb-bl-`) onto the same card, tab, badge and button styles. It also re-points the legacy variables (`--hv-*`, `--b-*`, `--hvm-*`, `--hvq-*`, `--studio-*`).
- **Rules for a new or changed screen:** wrap it in `<div class="wrap hvacb-admin">`; start with `.hvacb-page-head > h1` and a `.hvacb-sub` line; use `.nav-tab-wrapper`/`.nav-tab` for sections; `.hvacb-card` for groups; `.button-primary` for the one main action and `.button` for the rest; `.hvacb-badge--success|warning|danger|info` for status; the `hvui-*` helpers for tiles, grids and checklists. Do not add inline styles, new colour values, gradients or another tab style.
- **Wording:** on-screen text never names the underlying order, points, customer-record or email products. Say what the thing is (order, payment, product, points, customer record, pipeline, marketing list, email designer). `error_log` lines and WordPress Ability descriptions may use the real names.
- **Checking a change:** a local WordPress on SQLite with only HVACB active renders every admin screen; screenshot each screen after a styling change.

---

**Maintenance rule:** If a code change introduces a new event, table, route, capability, owner switch, payment behavior, customer communication, privacy implication or external integration contract, update this document **in the same change** and add a line to `CHANGELOG.md`. Describe current behaviour here; keep test evidence and site-specific journals out of the plugin package.

---

# Request cost and the deferred-hook pattern (3.12.0)

## Why `Plugin::boot()` looks the way it does

`boot()` runs at `plugins_loaded` priority 20 on every request — a logged-in admin screen, a
REST call, a cron run, and a visitor loading a page that has nothing to do with bookings.
Before 3.12.0 it called 95 register methods, which caused PHP to load 76 class files,
819.7 KB and 15,797 lines on all of them.

Modules fall into two groups:

**Modules whose `register()` does real work** — reads an option, schedules cron, builds a table,
computes something — are still called as `::register()`. They have to run.

**Modules whose `register()` only added hooks** have those `add_action`/`add_filter` calls made
directly in `boot()` instead. The hook, callback, priority and argument count are identical,
and they are registered at the same point in the boot sequence, so firing order does not
change. What changes is that PHP loads the class file only when the hook actually fires. A REST
controller loads on a REST request, a booking-email design loads while a booking email is being
built, a FluentCart guard loads when FluentCart runs that action.

That took the every-request figure to 58 classes and 624.2 KB.

### Two rules for anyone editing this

1. **Do not "tidy" a deferred `add_action` back into a `::register()` call.** It reads as
   inconsistent, and that inconsistency is the point. Converting them back puts ~200 KB of PHP
   on every request.

2. **The class-name strings carry no leading backslash.** WordPress derives a hook callback's
   identity from that string, and `__CLASS__` — what the modules themselves passed — has none.
   Writing `'\HVACB\Rest\BookingController'` registers a callback that works but that
   `has_filter()` and `remove_filter()` cannot find under its real name, and that a stray
   `::register()` call would duplicate so it fires twice. The plugin's own `fix-smoke` QA
   ability catches exactly this, via `completion_filter_registered`.

### What this does and does not buy

On a host with OPcache the compiled bytecode is already in shared memory, so skipping file
compiles saves little: measured on the development site it was about 55 KB of peak memory and
no separable change in wall time. The gain is on hosts with OPcache off or with a small
OPcache shared between many sites, which is the shared-hosting case this targets. It also
reduces the plugin's OPcache footprint. Do not quote it as a measured speed-up.

The `register()` methods on deferred modules are left in place. Nothing calls them, and they
document each module's own hook table next to the code it belongs to.

## Schema guards

`Installer::maybe_install()`, `PaymentSchema::ensure()`, `TeamSchema::ensure()` and
`Database\IndexUpgrade::ensure()` all run on every request and all cost one autoloaded option
read once their work is done.

`IndexUpgrade` exists because `dbDelta` is unreliable at adding a new `KEY` to a table that
already exists. The canonical definition still lives in `Schema::tables()` for fresh installs;
`IndexUpgrade` checks `SHOW INDEX` and issues the `ALTER` itself so an upgraded site is not
silently left without an index it needs. Add future index-only changes there as well as to
`Schema`, and bump `IndexUpgrade::VERSION`.

## Assets

`Support\Assets::url()` and `::version()` decide which file a browser gets. Every JS and CSS
file in `assets/` has a minified sibling (`booking.js` → `booking.min.js`). The built file is
used except when `SCRIPT_DEBUG` is on, when no build exists, or when the source is newer than
the build — that last check means editing a source file on the server wins instead of being
silently shadowed by a stale minified copy. Every enqueue in the plugin routes through it, so
there is one place to change this policy.

When you edit an asset, rebuild its sibling (terser `--compress`, no identifier mangling;
clean-css `-O1`) or delete the `.min` file. Either is safe; the mtime guard covers the gap.

## Measuring this yourself

`QA\PerfHarness`, behind the dev-tools gate, seeds marked synthetic bookings
(`bookings.source = 'perfseed'`), times the real sweep and dashboard queries with `EXPLAIN`
flags, and deletes exactly what it created. It writes with bulk SQL and fires no booking hooks,
so seeding triggers no email, CRM sync, loyalty posting or notification. Every performance
number quoted in this release came from it.

## Single booking page and its optional features (3.14.0)

**Layout (final: the approved lavender Claude Design canvas "HVACB Single Booking Page - Design"; this supersedes the blue-mockup description that follows). Order: header (Bookings link, name, chips, ref and booked-by, primary action, Reschedule, More), job strip (Service, Service date, Customer's address, Technician), Customer journey card, coloured next-step banner, then main column (Work and items, Payment, Loyalty and plan, Customer feedback, Photos, Next service, Internal notes, History) and a 340px rail (Customer, Technician, Customer history, Admin details fold). Styling is `assets/css/booking-page.css`, light only, selectors prefixed `.hvacb-bp.hvacb-bp.hvacb-bp` to outrank hvacb-ui.css. Only look and placement changed; every handler, nonce and capability is unchanged.** Earlier description: `BookingPage::render()` draws a sticky header (name, badges, sub-line from `BookingStrip::booked_by`, main action), banners, jump links, `BookingNextStep` (next step + journey), then the wide column: `BookingJob`, services and parts (`BookingPanels::items_card` with the single "Add item" panel from `ExistingOrderEditor::workspace()`), the quotation (enquiries), payment, loyalty, the optional satisfaction/photos/next-service cards, notes and activity; and the rail: customer (Call, WhatsApp, Email), technician, earlier bookings and, for managers, `BookingPanels::manager_cards` (location and billing, customer record, policies). One stylesheet, `assets/css/booking-page.css`, light with system dark. Removed: `BookingDetail::render`, `next_step`, `workspace_nav`, `lines_card`, `appointment_card`, `actions_card`, `benefits_card`, `customer_card`; `BookingStrip::job_strip`; the three separate add-work folds. All handlers, nonces and capabilities are unchanged.

**Page composition.** `Admin\Bookings\BookingPage::render()` draws header (`BookingStrip::booked_by`), notices, `BookingPanels::next_step`, then a two-column grid. Main column: `job_card` (= `BookingStrip::job_strip` + reschedule fold), `Satisfaction::card`, `BookingPhotos::card`, `BookingReturnCard::render`, work/items, loyalty, payment, notes, history. Side rail: customer card, `BookingStrip::earlier`, technician card, admin details. All forms post to the single endpoint `BookingActions::handle` (`admin-post.php?action=hvacb_booking_action`), which checks the nonce `hvacb_booking_<id>_<do>`, the capability `hvacb_manage_bookings` and `Scope::can_see` before any case in its `switch`.

**New actions in `BookingActions`:** `satisfaction`, `photo_add`, `photo_delete`, `photo_view` (GET, streams a file and exits), `return_set`. Each is covered by the same nonce, capability and scope checks. `photo_delete` and `return_set` additionally refuse team-member logins.

**Switches.** `hvacb_booking['satisfaction_enabled']` and `['photos_enabled']`, written by `BookingRulesPage::save()` through its `switches()` list and read by `Satisfaction::enabled()` and `BookingPhotos::enabled()`. Both default to off. The next-service card has no switch: it draws only when a service on the booking has a return cycle.

**Satisfaction (`Reputation\Satisfaction`).** Codes are `hash_hmac('sha256', 'hvacb-satisfaction|<id>|<reference>|ok|issue', wp_salt('auth'))` reduced to six digits; nothing is stored. The answer is a single row in `hvacb_booking_activity` (`dedupe_key = satisfaction:<id>`, event type `booking_satisfaction_satisfied|not_satisfied|no_response`); wrong tries are rows `satisfaction_try:<id>:<n>` (limit 5). `not_satisfied` calls `Cases::submit` (best effort). Email: `BookingMail::send()` adds `$vars['sat']` for kind `completed` after `hvacb_booking_event` has fired (so automations never get it); `BookingEmail::build()` renders `satisfaction_block()`, and `send()` injects the same block after the `hvacb_booking_email` filter if an owner-approved design replaced the text.

**Photos (`Admin\Bookings\BookingPhotos`).** Files live in `uploads/hvacb-private/bookings/<id>/<kind>-<unix time>-<8 hex>.jpg` with `.htaccess` (deny all) and `index.php` in `hvacb-private/`. No table: the name encodes kind and time; add and remove are logged through `WorkflowEvents::log`. `ingest()` verifies the file with `getimagesize` (JPEG, PNG, WebP; at most 60 megapixels, 8 MB), straightens it from EXIF orientation, resizes to 1600 px with `wp_get_image_editor`, and saves a new JPEG. Limits: 24 photos per booking, 6 per upload.

**Next service (`Marketing\ServiceReturn`, `Admin\Bookings\BookingReturnCard`).** Return cycles are the existing `AudienceEngine::config()['cycles']`. An owner or manager override is one `hvacb_booking_activity` row (`dedupe_key = return:<booking>:<product>`, event type `booking_return_off` or `booking_return_date`, message holds the date). `AudienceEngine::customer_fields()` records which booking supplied each product's latest completed visit (`$completed_by`) and applies the override when computing `due_service_ids`, `overdue_service_ids` and `next_service_due_date`.

**Tests used.** Temporary single-purpose plugins (removed afterwards) registered abilities that rendered pages as a role, exercised the three features against demo bookings, and cleaned up what they created.


## All Bookings list (`admin.php?page=hvacb`)

One validated filter array drives the list, the tab counts, the totals line and the CSV export, so they always agree.

- `Booking\BookingFilters` sanitizes request keys (view, s, staff, as, pay, dt, dp, dm, df, dto, st, src, mode, pr, q, ev, svc, od, bal, per_page) and rebuilds URLs with `to_query()`. Unknown values are dropped.
- `Booking\BookingViews` holds the view labels, the promoted tabs, the "More views" groups, the SQL for each view and the whitelisted `ORDER BY`.
- `Booking\BookingListQuery` runs `rows()`, `counts()`, `summary()` and `service_options()`. Every value goes through a placeholder. The caller's scope (`staff_id`, `shared`) is applied last, so no filter or URL can widen it. Test bookings are always excluded. Street address search is for owners and managers only.
- `Booking\BookingRowActions` is pure logic: from a booking, its quote, its order link and the viewer's rights it returns the one primary action, the ⋯ menu and a sub-line. It uses `NextStep::key()`, so the list and the booking page agree on what happens next.
- `Admin\Bookings\BookingsRequest` reads the request (and remembers rows per page in user meta `hvacb_bookings_per_page`), builds the scope and the query, and builds list URLs.
- `Admin\Bookings\BookingsTable` (a `WP_List_Table`) is markup only. `BookingsPage` draws the needs-attention strip, tabs, toolbar, filter chips and totals. `BookingsTools` handles CSV export (re-sanitizes the request, pages 100 rows at a time, capped at 5,000) and bulk confirm.
- Row actions run through the existing `BookingActions::link()` handler (per-booking nonce). A request carrying `back=list` returns to the list with the notice. Anything needing more than one click opens the booking at the right section.
- Assign: the popover's field and button point at one stand-alone form (`#hvacb-assign-form`, printed in the footer), because the table sits inside the bulk form and forms cannot nest.
- Privacy: a team member sees the full address, and the Directions link, only on a booking assigned to them. On any other booking they see city and postal code only.
- Totals count only live bookings (not cancelled, declined or estimate-only); the excluded number is shown. A business uses one currency.
- Assets load on the list screen only: `assets/css/bookings-list.css` (every rule scoped under `.hvacb-bl`) and `assets/js/bookings-list.js` (bulk bar, row click, confirm prompts, popover placement).


## All Bookings list: layouts (3.14.0, 27 Nov 2026)

One markup, three layouts, all in `assets/css/bookings-list.css` (every rule scoped to `.hvacb-bl`; it loads on the list screen only, and `assets/js/bookings-list.js` carries the behaviour).

- **1321px and wider:** the table. The header tick box (`thead .column-cb`) and the row tick boxes (`tbody th.check-column`) share one padding and margin so they line up.
- **783-1320px (tablet):** every row is a card, two cards per row. **782px and below (phone):** one card per row.
- **Card order** (set by `display:contents` on the cells plus `order`): number and created time with the total on the same line; status and payment badges; customer name; Call button (the phone number itself) with WhatsApp and Directions beside it; address; services with a "Show all" pill; appointment date and time with the Today or Overdue flag; team (owner and manager view); pay line; next-step hint; one full-width action button, with a "..." button only when `BookingRowActions` returns a menu.
- **Specificity:** legacy card rules in `admin-mobile.css` (782px and below) and `admin-shell.css` (783-1320px) still load and use `!important`. The list card rules therefore use the prefix `html body .wrap.hvacb-admin .hvacb-bl.hvacb-bl-card` and `!important` where the legacy rule is important. Removing the legacy bookings-list sections from those two files is a separate cleanup.
- **Phone filters:** `BookingsPage::toolbar()` prints one form (`#hvacb-filters-form`). On a computer its fields sit in one row; on a phone they live in a bottom sheet (`.hvacb-bl-sheet`) opened by the Filters button, with Reset and Apply filters in the sheet footer.
- **Privacy:** `BookingsTable::can_see_address()` decides whether the full address and the Directions link are printed; a team member gets the area only on a booking that is not theirs.
- **Popovers:** service lists, menus and assign pickers are `details` elements; the script places them with fixed positioning so no table or scroll box clips them. In card mode the services list opens inside the card instead.


### All Bookings cards: highlight and shadow (3.14.0, 27 Nov 2026, later)

- Cards (783-1320px and below) get a gradient edge (`border-box` background layer) and a lifted shadow. The block is appended at the end of `bookings-list.css`.
- Service, appointment and address are soft lavender panels with an icon, in that order (`order` 8, 9, 10). The full address is shown by printing the first address span's `title` (which already holds line 1, line 2, city and postal code) through `:before{content:attr(title)}`; the visible line spans are hidden in card mode. A team member who may not see the address gets the area-only title and the "Full address shows once the booking is yours" note, unchanged.
- Single booking page, pinned action bar: `admin-shell.js` copies the real height of `#hvacb-tabbar` into `--hvacb-tabbar-h` on `<html>` (load, resize, orientation change, `ResizeObserver`); `booking-page.css` places the action bar at `bottom:var(--hvacb-tabbar-h, 64px + safe area)`. The fixed 64px in `admin-mobile.css` and `admin-shell.css` is overridden there.


### All Bookings desktop table header (27 Nov 2026, later)

Three older rules fought the new list stylesheet and are now overridden at the end of `bookings-list.css`: `admin.min.css` sets `thead th` to 11.5px `!important` (plain labels were 11.5px, sortable labels 13px); WordPress renders the row tick box in `td.check-column` (the earlier rule targeted `th`, so row boxes sat 8px left of the header box); the primary column's sort link was `display:block`, 3px lower than the others. Header and row tick boxes now share x, and every label is 13px on one centre line. Remove the legacy `admin.min.css` bookings rules in the cleanup pass, then these overrides can be simplified.


### Service reminder timing: one setting per service (29 Nov 2026)

- **Where it is set.** HVACB > Booking catalogue, column "Remind again after" (No reminder, 1, 3, 6, 9, 12 months, 2 years; a value saved earlier that is not in the list is kept as its own choice). Products with only recurring options show "Not applicable". Nothing is pre-filled: a service with no value has no reminder.
- **Where it is stored.** `Marketing\ServiceCycles` writes the existing `cycles` map (product id => days) in the `hvacb_smart_audiences_v1` option, the same place `AudienceEngine::customer_fields()`, `ServiceReturn::rows()` (booking page Next service card) and the repeat-service audiences already read. No new option, no copy. `CataloguePage::handle()` sends only the services that showed the choice, so others keep their value.
- **Per booking.** `ServiceReturn` (unchanged) lets an owner or manager move the date or turn the reminder off for one visit; the catalogue value is the default each booking starts from.
- **Smart Audiences (Marketing > Audiences > Customize definitions).** The old per-service days list was removed from `SmartAudiencesPage`; it now states how many services have a time set and links to the catalogue. `SmartAudiencesPage::save()` passes the stored cycles through `AudienceEngine::save()` so saving audiences never changes them.
- **Not done yet:** linking the "your service is due" email to the repeat-bookings program (still no workflow or campaign linked; the program was requested on 7 Nov 2026 and is Needs setup). Sending stays off until the owner approves and activates it in Marketing.


### Next service card when no reminder time is set (29 Nov 2026)

`BookingReturnCard::render()` used to draw nothing when `ServiceReturn::rows()` was empty, which is also the case when no service has a `cycles` entry, so owners could not see the per-booking option on a fresh site. It now calls `render_unset()` for a completed, real visit (same conditions as `ServiceReturn::rows()`): a card listing the visit's services, saying no reminder time is set, with a link to the catalogue for managers. No per-booking override is offered there, because overrides apply to a service that has a cycle. Styling: `.hvacb-bp-return-row.is-none` in `booking-page.css`. No schema, option or handler change. Intervals themselves are set in the catalogue (`Marketing\ServiceCycles`).


## Customer engagement: campaign cards and lifecycle emails (2 Dec 2026)

The Promotional campaigns tab (`CampaignsView`) lists every program in `MarketingPrograms::definitions()`. Each program is one MailerPress workflow with exactly one email, approved by the owner. Saving a card only records a request; nothing sends until the owner gives the three confirmations (`MarketingActivation`).

**Safe workflow shape (unchanged).** `EngagementCoordinator::safe_mailerpress_path()` accepts only TRIGGER (custom hook) -> CONDITION (`mp_subscription_status == subscribed`) -> ACTION `send_email`, authored by a user with `manage_options`, with one enabled workflow per hook.

**Programs and the code that fires them**

| Program | Hook (`mailerpress_custom_hvacb_...`) | Fired by |
|---|---|---|
| winback | `winback_ready` | `EngagementCoordinator` |
| referrals | `referral_qualified` | `EngagementCoordinator` |
| vip | `vip_recognised` | `VipRecognition`, on `hvacb_marketing_refresh` priority 20 |
| promotions | `promotion_offer` | `PromotionOffer`, on `hvacb_marketing_refresh` priority 25; once per customer per offer id (`hvacb_promotion_offer_id_v1`) |
| welcome | `welcome_new` | `LifecycleEmails`, daily scan |
| first_thanks | `first_booking_thanks` | `LifecycleEmails`, daily scan |
| second_nudge | `second_booking_nudge` | `LifecycleEmails`, daily scan |
| anniversary | `first_visit_anniversary` | `LifecycleEmails`, daily scan |

`repeat_bookings` and `reviews` are retired from the owner's list (`EngagementNeedsYou::RETIRED`); the service reminder and review follow-up do those jobs without marketing consent.

**Lifecycle cards.** `LifecycleRules` (pure, unit tested) decides who is due: Welcome for contacts that joined in the last 7 days, never the existing list; thank-you 1 to 7 days after the only visit; second-booking nudge 30 to 60 days after the only visit with no upcoming booking; anniversary on the first-booking date and the next 7 days (29 February counts on 28 February in other years). Each window is a range so a missed scan day still reaches the customer. `LifecycleEmails` joins `EngagementScanner` through the `hvacb_engagement_scan_sources` filter, only while the card is live. It reads subscribed MailerPress contacts in id order (batches of 50, resumable cursor), then passes each due customer through `EngagementTriggers::decide()` (requested, workflow approved and live, verified, subscribed, no open complaint, not already sent). The ledger key (`EngagementLedger::claim`, a unique key in `hvacb_booking_activity`) is claimed before the event fires, so a retry can only miss an email, never send two.

**Registry.** `EngagementTriggers::$programs` holds the hook suffix for each registry program. `ActivationReadiness::workflow()` reads the lifecycle hooks from it. The hooks for winback, referrals, vip and promotions are class constants.

**Known limits**
- `MarketingSync::refresh()` (used by "Sync now" and the nightly `daily()` pass) does not fire `hvacb_marketing_refresh`; only `MarketingSync::schedule()` does, after booking, points, verification and plan events. VIP and Promotions therefore run on those events, not on the nightly pass.
- Each MailerPress workflow's send step must name its own campaign in `template_id`. A workflow pointed at another campaign sends that campaign's email.
- The lifecycle cards show no audience count, because who is due depends on each customer's dates.
- Not built: One-off cards (new service announcement, occasions), and a per-card preview inside the panel.


## Update 2 Dec 2026 (evening): lifecycle emails, one-off cards, Customer emails layout

- **Lifecycle emails are built and prepared (all Off).** Welcome (workflow 5, campaign 32), thank-you after first visit (6, 33), second-visit nudge (7, 34) and first-visit anniversary (8, 35). Each workflow is custom trigger -> subscribed check -> one send step whose `settings.template_id` is its own campaign. They fire from `LifecycleEmails` on the daily `EngagementScanner` pass through the hooks `hvacb_welcome_new`, `hvacb_first_booking_thanks`, `hvacb_second_booking_nudge` and `hvacb_first_visit_anniversary`. The owner approves each in Promotional campaigns; nothing sends before that.
- **Linking rules (MarketingPrograms::link).** The program must already be requested, the workflow must be DRAFT, and neither the workflow nor the campaign may belong to another program. Editing a live workflow pauses its program and needs owner re-approval.
- **VIP recognition verified end to end** (workflow 3, email log 16). A paused program does not fire; resume it before testing.
- **One-off cards are still NOT built.** `service_announcement` and `occasions` are defined in `MarketingPrograms::definitions()` but are not in the `EngagementTriggers` registry, so they cannot be switched on. They need an owner-picked date source and an adapter, which is a separate piece of work.
- **Customer emails tab** no longer caps its width at 1200px, so the list and the preview fill the screen. Other Customer engagement tabs keep their 1200px cap.

### Lifecycle programs are live and verified (2 Dec 2026, dummy data)

Workflows 3 (VIP) and 5-8 were approved through Promotional campaigns and are ENABLED, alongside win-back, referrals and promotions. The daily scan (`hvacb_engagement_daily`) was run against the dummy customer with its dates moved into each window: second-visit nudge, welcome, first-visit thanks and anniversary each sent exactly one correct email (MailerPress email logs 17-20) and the dates were then restored. Windows: welcome joined within 7 days; thanks 1-7 days after the only visit; nudge 30-60 days after it with no upcoming booking; anniversary on the first-booking date and the following 7 days. Editing or re-saving a live workflow pauses its program, so re-approve after any workflow change.


## One-off programs and legacy removal (2 Dec 2026)
- `service_announcement` and `occasions` are one-off programs: the owner picks a day (option `hvacb_one_off_dates_v1`, `OneOffDates`), and `LifecycleEmails` sends once in a 2-day window, keyed by contact and send date. No date means no send.
- Prepared emails: campaigns 36 (service announcement) and 37 (occasion greeting), workflows 9 and 10 (custom trigger, subscribed check, send step). Campaigns carry `automation_id` and `step_id`.
- The legacy Smart Audiences screen is removed. `SmartAudiencesPage` now holds form handlers only; its controls live on Customer groups (`CustomerGroupsView`). The `advanced` and `audiences` tabs redirect to `intelligence`.


## Customer emails: sample and test sends (2 Dec 2026)

- `Notifications\EmailSampleMail::compose( $key )` is the one place that builds a sample email from fictional details. `send( $key )` mails it to the signed-in person's own address only (capability `hvacb_manage_campaigns`, one per email per person per minute, through `wp_mail`). It never reads or changes a booking or customer.
- `CustomerEmailsView::handle_test()` uses `EmailTestSend` for emails the design engine supports (`EmailNativeNonFinancialDesign::supports()`) and `EmailSampleMail` for every other available email that has a preview (enquiry received, request received, confirmed). The sign-in code email is protected and has no test.
- Test mail is sent by `wp_mail`, so it does not appear in the MailerPress email log.

## Occasions, service announcement and per-send tags (3 Dec 2026)

- `OccasionRules` (pure) decides which occasions are due: yearly or one-time, a 2-day catch-up window, 29 Feb kept on 28 Feb in other years. `OccasionCalendar` stores them in option `hvacb_occasions_v1` (max 24) and renders the screen.
- `OneOffDates` keeps the chosen service (`hvacb_announcement_v1`) and the day. The service name comes from `BookableCatalogue`, never typed text.
- `LifecycleEmails::scan` builds one job per message today and fires `do_action( $hook, $email, $data )`. The workflow trigger needs `parameter_2_type = custom`. `$data` is `array( key => array( 'value' => scalar ) )`.
- MailerPress fills only plain `{{key}}` tags from that data (it skips `custom_data`). `EmailPreflight::SEND_TAGS` lists the four allowed: service_name, service_note, occasion_name, occasion_greeting.
- The send ledger key for an occasion includes `o<id>`.
- Reminders (service, review, renewal) appear in Customer emails via `CustomerEmailsView::extras()`; their controls post to `EngagementControls`.


## Customer engagement UI layer

The three Customer engagement tabs share one stylesheet (`assets/css/hvacb-engagement.css`) and one script (`assets/js/hvacb-engagement.js`), enqueued by `MarketingPage::assets()` on every tab. Views emit `hve-*` classes only. `Marketing\EngagementTheme` decides which colour family (blue, purple, gold, rose, apricot, slate) an email category or campaign uses. A detail pane marked `data-hve-region` is swapped by fetching the same URL, so there is no separate endpoint and no new write path. Forms inside it are the server's own forms and still post to `admin-post.php`.


## Customer email designs (5 Dec 2026)

**Pipeline.** Pure builders produce the facts. `EmailCopy` holds copy and spec, `EmailKit` holds layout. The fragment goes through `TransactionalLayout::wrap`, the design filters and `EmailRecordMerge::tidy`, then `wp_mail`.

**Design modes.** `replace`: the design owns subject and body. `intro`: the design is the visual top and the native record follows it intact.

**Editable design.** The block tree JSON lives in `wp_mailerpress_campaigns.content_html`. The compiled HTML is in option `mailerpress_batch_{id}_html`. Approved designs are immutable snapshots (`hvacb_email_native_design_snapshot_v1_{hash}`); the current pointer and history are in `hvacb_email_native_design_bindings_v1`.

**Seeding.** `EmailDesignSeed` (hooked from `EmailPlanDesignAdapter::register()` and `EmailRecordMerge::ensure()`) runs once when option `hvacb_design_seed_pending` is set ({run:1, dry:bool, keys?:[...]}). `specs()` defines the 24 keys. Each design is built with `EmailKit::tree` and `EmailKit::html`, checked by `EmailNativeNonFinancialDesign::validate`, then saved. Result: `hvacb_design_seed_result`.

**Approval.** `EmailRevisionPolicy` (mode approve) and `hvacb_email_auto_approval_v1`. Detection runs on cron `hvacb_email_design_revision_scan`, which schedules `hvacb_email_nonfinancial_auto_worker_v1` per key after the quiet period. Per-key results are in `hvacb_email_nonfinancial_status_v1_{key}`. The validator accepts only the original Media Library URL for images, with alt text.

**Logo.** Source order in `Brand::get()`: `hvacb_business_logo_id`, then FluentCart `store_logo`, then the theme custom logo. `CampaignBuilder::brand()` supplies name, logo (full-size attachment URL), `logo_ratio`, phone, address, website and colour. `EmailKit::header_section()` picks the display width from the ratio. The logo URL is baked into each design at build time, so a logo change needs a re-seed. Improvement for later: rebuild automatically when `hvacb_business_logo_id` changes.

**FluentCart logo format.** `fluent_cart_store_settings.store_logo` is an array `{id (string), url, title}`. `BusinessProfilePage::push_to_store()` writes that shape; a bare URL breaks FluentCart's picker.

## Service profiles (`src/Profiles`)

`ProfileTypes` (industry presets) and `ProfileRules` are pure. `ProfileStore` is the only code touching the two tables, so storage can be swapped. `ProfileService` captures booking choices and creates profiles on completion only. `Profiles` wires hooks and REST without changing the booking engine. Product-to-unit mapping is by product and variation id (option `hvacb_profiles`). A profile belongs to one email.


## Loyalty Challenges (`src/Challenges`, schema 30)

Off until the owner enables it (`hvacb_challenges_enabled`) and activates a challenge (`hvacb_challenges_live`); while off, every order-event callback returns on one option read.

- Pure rules (no WordPress): `ChallengeSchedule` (windows, DST-safe grace), `ChallengeEligibility` (per-order verdict qualified/excluded/review), `ChallengeSelection` (deterministic, one win per customer, no rollover), `ChallengeConfig` (validates owner input, reuses `RewardGrantPolicy` for prizes), `NameMask`, `RoundState`.
- `ChallengeStore`: all persistence; transitions are compare-and-set; inserts are repeat-safe through unique keys (`round_key`, `round_order`, `round_contact`, `alloc_key`, `round_slot`).
- `ChallengeEngine`: records order evidence from `hvacb_booking_financials_updated`, `hvacb_order_settled`, `hvacb_booking_completed/cancelled/no_show`, `hvacb_order_refunded`; one-time `hvacb_challenge_tick` creates rounds, advances them by the clock, finalizes (conditional-UPDATE lease, snapshot digest check), then hands each frozen slot to `RewardGrantService::allocate_challenge_reward`, sends results notices, and closes rounds. Re-schedules itself only while work is waiting.
- Settlement time is not stored natively, so the first time an order is seen fully paid is recorded; only orders created after activation count.
- Rewards are ordinary gifts (`source_type = challenge`, key from the slot). The gift switch must be on; if it is off, prizes wait.
- Customer side: `ChallengeResults` (shortcode `[hvacb_challenge_results]`, REST `challenges/mine`, `challenges/name-choice`). Owner side: `Admin\ChallengesPage` (Challenges tab in the Loyalty hub). Mail: `Notifications\ChallengeResultsMail` (one per customer per round, claimed pending to sending in one update, re-checks the address at send time).
- Lock order: round lease first (a conditional UPDATE, nothing held), customer lock later inside the gift service. No mail is sent while a lease is being written.
