# HVACB

**HVACB** is a WordPress plugin for service-business operations: a branded storefront, customer and staff-assisted booking, scheduling, quotations, orders and payments, recurring and prepaid service plans, loyalty and referrals, customer communications, marketing coordination, team operations, and reputation management.

**Version 3.13.2.** This describes code present in the plugin, not a promise that every feature is enabled or every integration is configured at a particular installation. See [`ARCHITECTURE.md`](ARCHITECTURE.md) for data ownership, workflows, invariants, hooks, routes and safeguards, and [`CHANGELOG.md`](CHANGELOG.md) for release notes.

## Running on shared hosting

HVACB is built to run on an ordinary shared plan — roughly 128 MB of PHP memory, a 30 second
request limit, limited PHP workers and a shared MariaDB. It requires no Redis, Memcached, root
access, VPS or external job worker, and `Support\Cache` is written so that a persistent object
cache is used if the host has one and simply not needed if it does not.

Two things are worth doing on any constrained host, and only one of them is in the plugin:

- **In the plugin (3.12.0).** `hvacb_order_links` now carries the indexes the five-minute
  background sweeps need; the sweeps themselves are all `LIMIT`-bounded and idempotent;
  modules whose only job is to register a hook no longer load their class file on requests
  where that hook cannot fire; and frontend JavaScript and CSS ship minified.
- **On the host (your side).** Set `DISABLE_WP_CRON` and drive `wp-cron.php` from a real cron
  entry every five minutes. By default WordPress fires scheduled work from visitor page loads,
  which is both unreliable on a quiet site and wasteful on a busy one. HVACB runs six jobs on a
  five-minute schedule, so this matters here.

`SHARED_HOSTING_DEPLOYMENT.md` has the exact settings, verification queries, how to run the
built-in load harness against your own data, and how to roll back.

## How the system fits together

HVACB orchestrates a **booking** from customer request through service, payment, and follow-up. It intentionally delegates specific records to existing WordPress products:

| System | Main responsibility |
| --- | --- |
| **HVACB** | Booking and team state, appointment availability, quotes, entitlement use, service progress, business-specific rewards and notifications |
| **FluentCart** | Product variants, native orders, tax, payments, refunds, receipts/invoice totals and subscriptions |
| **myCred** | Authoritative loyalty-points ledger; HVACB provides earning, redemption and reversal rules |
| **Bit CRM** | CRM contacts, deals/ownership and invoice-related synchronization, via queue/gateways |
| **MailerPress / Pro** | Marketing contacts, consent confirmation, campaigns, automations and optional dynamic audience segments |

A paid order does **not** automatically mean service was completed. A completed service does **not** automatically mean payment was received. HVACB tracks those separately and reacts to authoritative events.

## Main features

- **Storefront and catalogue:** configurable branded storefront (`[hvacb_storefront]`), services and bookable FluentCart variants, bundles, business hours and contact links; customer rewards and plans are loaded privately after page render.
- **Booking:** customer-facing cart and multi-step sheet; scheduled appointments, immediate/walk-in service, enquiries without final prices, staff-assisted entry, configurable service locations, server-validated prices/taxes, online email verification, and booking confirmation extras including calendar/WhatsApp when configured.
- **Scheduling and team:** weekly availability, time off, buffers, daily limits, minimum notice, slot locks, staff/service eligibility, assignment modes (including a shared queue), staff-scoped booking access and owner-controlled customer benefits verification.
- **Service lifecycle:** request/confirmation, start, completion, no-show, reschedule, cancel/decline; human and policy-driven approvals with permission and availability checks. Bookings, payments and fulfilment are separate state dimensions.
- **Quotes:** enquiry-to-quotation workflow with draft/revision history, customer decision links, quote options and one-way conversion of an approved, revalidated quote into a native FluentCart order.
- **Orders and payments:** online FluentCart gateway handoff where ready; manual UPI, bank transfer and pay-at-visit choices; payment evidence review; deposits and partial-payment protections; unpaid-hold expiry; refund/settlement reconciliation; optional manual UPI gateway for FluentCart checkout.
- **Plans and subscriptions:** defined service plans, entitlement grants/consumption/reversal, optional recurring subscription benefits, scheduled plan visits, expiry/renewal notices and owner-managed exceptions.
- **Loyalty and growth:** myCred-based points, point spending, held vouchers, first-booking and milestone rewards, referrals, win-back rewards, deterministic scratch-card presentation, expiry and source-refund recovery.
- **CRM:** Bit CRM contact/deal ownership and invoice-mirror coordination through asynchronous, retryable sync; verified-email-based customer matching and safeguards against phone-only contact takeover.
- **Marketing:** MailerPress contact synchronization with explicit offers opt-in, tagged customer attributes, MailerPress Pro smart audiences and owner-authorized marketing-program request/approval/activation controls. A business selecting a marketing goal does **not** automatically authorize sending.
- **Customer communications:** branded transactional booking, payment, quote, account and plan emails, owner settings/copy, scheduled reminders, and hooks for alternative delivery. Marketing opt-in is not required for transactional mail.
- **Messages and alerts:** a private operator inbox and timelines, unread/snooze controls, configurable quiet hours and optional opt-in browser Web Push with device and transport readiness checks.
- **Reputation:** post-service feedback/review flows, question templates, service-resolution cases, customer-request tracking and scoped staff handling.
- **Service profiles:** for HVAC (ACs), Automotive (vehicles) and Pet Services (pets). The booking sheet asks which unit only when it matters, staff check or correct it on the booking, the profile is saved when the job is completed, and next-service dates are tracked per unit. Owners and managers can record a warranty per unit and job. Dates such as insurance expiry are listed for follow-up, with optional email reminders, and the owner chooses whether plan visits are shared or kept to one unit. Owners choose which services ask (Service profiles, linked from the Booking catalogue). Push alerts to the team stay generic and never name a unit.
- **My account:** `[hvacb_storefront view="account"]` gives customers emailed-code sign-in, bookings, book again, rewards, plans, saved units and their own details. The booking flow itself offers no sign-in or account option.
- **Industry adaptation:** business profile and country settings, configurable terminology and industry-tailored copy for service businesses; the underlying data model stays shared.

Each area depends on business switches, enabled providers, user capabilities, and the particular service/order state. There is no guarantee all features are active by default; **plans are off by default** in the business feature configuration.

## Give a reward

Owners can give a customer a gift from the customer's ledger (Loyalty > History > pick a customer > Give a reward), from a booking, from a Reputation case ("Make it right"), or find the customer from the Loyalty overview. A gift can be points, a fixed or percentage voucher, a reward from the list, or a free service. Every gift needs a reason and is reviewed before it is given. It can arrive straight away or as a scratch card that opens by itself after a number of days. A customer with no account yet has the gift held until they verify their email. Managers can be allowed to give rewards under Permissions, within limits the owner sets. "Adjust points" (off by default, owner only) takes points back with a written reason. "Withdraw reward" (owner only) takes back a given voucher or reward that has not been used yet, with a written reason; one already on a booking or used cannot be withdrawn, and the customer sees "Withdrawn by the business" in their statement. The same action is on the customer page for any other unused voucher (earned or gifted); one the customer bought with points, or a scratch prize, is refused. See ARCHITECTURE section 10 for the design.

## Key operator areas

WordPress admin includes **All Bookings / My bookings**, Dashboard, Inbox, Messages & alerts, Booking catalogue, Team / My hours, Loyalty, Plans, Marketing, Reputation, Storefront, Booking rules, Payments, Business profile and Terminology. Screens and actions are capability-gated; menu visibility varies by role and feature readiness. Booking detail, quote management, payments-to-check and other contextual tools are registered from their individual classes.

A typical onboarding sequence is to configure the business and terminology; confirm FluentCart products, currency and payment methods; set up staff schedules and booking rules; enable optional CRM, loyalty, plans and marketing; then test a complete booking, payment, communication and refund journey on staging.

## Runtime and integrations

- WordPress **6.0+** per the plugin header; PHP **7.4+** per `hvacb.php` and `composer.json`.
- Required-at-runtime behavior is checked by `src/Core/Requirements.php`; that check currently covers PHP version, **not** a full version matrix of the external integrations.
- FluentCart, myCred, Bit CRM, MailerPress and payment-provider integrations are feature-dependent; the plugin includes defensive readiness checks but must be tested against the installed versions.
- Web Push requires HTTPS, valid device opt-in and a ready server/transport. `composer.json` suggests `minishlink/web-push` for supported deployments; do not assume push works until the readiness screen reports it.
- The code contains compatibility-specific handling for FluentCart/Razorpay edge cases. Recheck these guards whenever providers are upgraded.

## Customer emails and email design

**Who does what.** HVACB decides whether, when and to whom a service email is sent, and builds a standard branded message for it. MailerPress / Pro owns marketing contacts, segments, campaigns and workflows. WordPress `wp_mail()` (and whatever SMTP plugin the site uses) delivers.

| Screen | What the owner does there |
| --- | --- |
| **Marketing → Transactional Emails** | Message Catalogue of the 26 service messages (16 booking, 2 account/loyalty, 7 plan, 1 protected sign-in code): switch them on or off, change wording, preview, and **Edit in MailerPress** to give a message its own design |
| **Marketing → Grow Your Business** | Request one of six marketing outcomes (repeat bookings, win-back, VIP, reviews, promotions, referrals). Requesting a goal is **not** permission to send |
| **Marketing → Customer Intelligence** | Eighteen built-in audiences and customer thresholds; MailerPress Pro evaluates the segments |
| **Messages & alerts** | Team inbox, quiet hours, digest and optional browser push. This is staff attention, not customer email |

**Own designs without code.** For any message except the protected sign-in code, the owner (or an AI assistant connected through WordPress Abilities) can open that message's MailerPress draft and design it with normal MailerPress blocks. When the saved design passes HVACB's checks (only approved fields, safe same-site images and links, wording that is true for the event) it is published automatically after a short quiet period and used for future sends. If a design is missing or fails a check, the standard HVACB message is sent instead, so a customer never receives a broken or misleading email. For invoices, payments, refunds, points and plans the design is an introduction placed above the real figures, which always come from the actual records.

A new installation starts with the standard messages for everything; designs are optional. Designs live in the site's database (and MailerPress), not in the plugin folder, so plugin updates do not remove them. Back up the database and uploads to protect them.

**Points emails.** By default a customer receives one combined, itemised points email per completed and fully paid booking, rather than one email per award.

**Part payments.** When a part payment is recorded, the customer receives a receipt showing payments to date and the remaining balance; the normal payment-received email follows on full settlement.

**Marketing safety.** A booking never subscribes a customer to marketing. Offers require the customer's explicit opt-in and MailerPress confirmation, and a marketing program sends only after the owner approves the linked MailerPress campaign and workflow.

## Booking emails and timing: important behavior

Transactional booking messages are built by **HVACB** (`Notifications/BookingEmail.php`, `BookingMail.php`, `TransactionalLayout.php`) and normally sent through WordPress `wp_mail`, with an intercepting filter and an `hvacb_booking_event` hook for automation integrations. They are never MailerPress campaigns or workflows, even when a MailerPress design supplies the content. Owners enable/disable message kinds and edit wording from **Marketing → Transactional Emails**. **Messages & alerts** remains the separate operator-notification area. Emails use the business brand.

**Special staff entry — “service already done”:** send only the completion/thank-you email and invoice for that entry; suppress the new-booking messages and (for fully paid entry) the ordinary payment-received message. Normal online bookings, walk-ins and appointments keep their own events. Internal Smart Notifications are not suppressed by this special email rule.

**Booking timing:** set minimum advance notice under **Team > Booking timing**, stored as `hvacb_availability.min_notice` in minutes; scheduled acceptance policy uses this same value. The technician back-date allowance is `hvacb_backdate_days` (default 7), filter `hvacb_staff_backdate_days`. Do not introduce a competing “minimum lead hours” setting.

## Source layout

```text
hvacb.php                    Plugin header, requirement check, bootstrap
src/Core/                    Access, business configuration, boot, roles
src/Database/                Installer and custom-table definitions
src/Catalogue/, Storefront/, Frontend/
                             Catalogue, branded pages and booking interface
src/Booking/, Availability/, Team/, Rest/
                             Booking, quotes, slots, assignment and API
src/Commerce/, Payments/     Native FluentCart integration and payment safety
src/Plans/                   Plans, entitlements and subscriptions
src/Loyalty/, Growth/        Points, rewards, referrals, win-back
src/Integrations/BitCRM/     CRM gateways and asynchronous synchronization
src/Marketing/               MailerPress, audiences, owner approval
src/Notifications/, Automation/
                             Transactional email, inbox, push, workflows
src/Reputation/, Identity/, Support/
                             Feedback/cases, identity and shared utilities
src/Admin/                  Admin screens and operations
src/QA/                     Developer QA abilities (off unless HVACB_DEV_TOOLS is enabled)
templates/storefront/        Frontend page templates
assets/css/, assets/js/      Presentation and frontend/admin behavior
```

## Development and verification

- `hvacb.php` boots `Core/Plugin.php` on `plugins_loaded`; module `register()` methods attach WordPress actions, REST routes and background jobs. Inspect that boot file before assuming a class is active.
- `Database/Schema.php` is the baseline custom-table definition (`Schema::VERSION = 25`). `PaymentSchema` and `TeamSchema` add guarded schema extensions.
- REST API namespace: `hvacb/v1`. External routes require checking callback-level authentication, verification, nonce and rate-limit behavior, not just route registration.
- Composer development scripts include `composer lint`, `composer cs` and `composer stan` (with development dependencies installed). These are code checks, not a substitute for integration or payment acceptance testing.
- **Do not edit live financial records directly.** Validate booking-to-order, payment/refund, plan/points rollback, OTP permissions and scheduled jobs on staging before deploying changes.
- Deactivating clears all HVACB scheduled jobs and keeps data. Uninstall normally **retains data**; deleting plugin tables, options, user meta and roles is conditional on the owner option `hvacb_delete_data_on_uninstall`. Back up before any destructive uninstall.
- Developer QA abilities (`hvacb-release-qa/*`) are off by default. Enable them on a development site with `define( 'HVACB_DEV_TOOLS', true );` or the `hvacb_dev_tools` option. Do not enable them on a customer's site.

## Documentation policy

Read **`ARCHITECTURE.md` before changing workflows**. Update both files when features, owner settings, storage, events, permissions or third-party contracts change. `README.md` is the feature/onboarding overview; `ARCHITECTURE.md` is the technical map and set of invariants. Both describe current behaviour only: keep test logs and site-specific notes out of the plugin package. Neither document replaces source code, provider documentation or staging tests.

## The booking page: optional features (3.14.0)

Open any booking from All Bookings. The top of the page shows the service, the service date, the customer's address (with Open map and Copy) and the technician. Under the customer card, "3rd booking, 2 earlier" opens that customer's earlier bookings.

Two extras can be switched on under **Booking rules > Other rules**; both are off until you turn them on.

- **Satisfaction code.** When a job is marked complete, the customer's email includes two 6-digit codes, one for satisfied and one for not satisfied. Ask the customer for a code and enter it on the booking's *Customer satisfaction* card. A "not satisfied" code opens a service case for follow-up. Your team cannot see the codes. If the customer gives no code, choose *Customer did not respond*.
- **Before and after photos.** Add photos from the booking page (camera or gallery on a phone). They are private to your team, shrunk when added, and only an owner or manager can remove them.

The **Next service** card appears on a completed booking when a service on it has a return cycle (set under Marketing > Smart audiences). It shows when the customer is due again. An owner or manager can move the date or turn the reminder off for that visit. The reminder email itself is sent by the "Get more repeat bookings" program in Marketing, which you switch on and approve there.


## All Bookings

The list shows what needs attention first: a strip with counts (needs approval, payment to review, collect payment, to assign), then tabs (All, Needs approval, Today, Upcoming, Payment to review, Collect payment, Completed, and More views). Search covers booking ID, name, phone, email, service and (for owners and managers) address. Filter by team member, payment, date (created, appointment or completed) and more; active filters show as chips you can remove. Sort by booking, customer, appointment, payment or total. Rows per page (10, 20, 50, 100) is remembered per user.

Each row has one next-step button (Confirm, Assign, Collect, Review payment and so on) and a ⋯ menu. Team members never see assignment, cancellation or payment actions, and see a booking's full address only when it is assigned to them. Bulk Confirm and CSV export (all matches, or only the selected rows) are available; the totals line under the list covers every booking the filters match, not just the page.


### All Bookings on a phone or iPad

On a phone or iPad each booking is a card with the number and total, status and payment, the customer's number as a wide Call button (with WhatsApp and Directions), the address, the services, the date, and one action button. Filters open from a Filters button at the top. A team member sees the area only, not the full address, on bookings that are not theirs yet.


**Cards on a phone or iPad (update):** each booking card has a soft gradient edge and shadow so it stands out from the page. The service ordered, the appointment date and time, and the full address are shown in lightly shaded panels with a small icon. A team member sees only the area on a booking that is not theirs, with the note that the full address appears once the booking is theirs. On the booking page, the pinned action button now sits directly on top of the bottom tab bar with no gap.


### Next service reminder (29 Nov 2026)

Each service in the Booking catalogue has a **Remind again after** setting (No reminder, 1, 3, 6, 9, 12 months, 2 years). It is the one place the interval is set; the booking page's Next service card, the repeat-service audiences and the repeat-service reminder email all read it. Nothing is set by default. On a completed booking the Next service card shows each service's due date with **Change date** and **Turn off** for that visit (owners and managers). If none of the services on a completed visit has a reminder time, the card still appears and says so, with a link to the catalogue. Sending the reminder email stays off until the owner approves it in Marketing.


## Customer engagement: promotional campaigns

Customer engagement (`HVACB > Customer engagement`) has three tabs: Customer emails, Customer groups and Promotional campaigns.

- **Customer emails.** The emails a customer gets because of something they did. Turn one off or on from its More menu. Renewal reminder settings sit in the closed "Advanced settings and delivery checks" section.
- **Promotional campaigns.** Each campaign is one email sent by MailerPress to customers who agreed to offers. Ticking a campaign is a request, not permission to send. It goes live only after the owner ticks three confirmations (email approved, test email viewed, sender checked).

Campaigns available: Bring back old customers, Reward your best customers, Promote services and offers, Encourage customer referrals, Welcome new customers, Thank customers after their first booking, Invite a second booking, and Celebrate one year as a customer.

Every campaign checks, immediately before sending, that the customer is verified and subscribed, has no open complaint, and has not already had that email. The service reminder and review follow-up are separate and do not need marketing consent.

See ARCHITECTURE.md ("Customer engagement: campaign cards and lifecycle emails") for how each campaign is triggered.


## Lifecycle emails (2 Dec 2026)

Customer engagement now offers four prepared lifecycle emails, all switched Off until the owner approves them: a welcome, a thank-you after the first visit, a nudge towards a second visit, and a first-visit anniversary. Each goes only to customers who are subscribed and verified, once per customer, and carries unsubscribe and manage-preferences links. "Announce a new service" and "Seasonal and holiday messages" appear as cards but are not ready to switch on yet. The Customer emails tab now uses the full width of the screen.


## Customer engagement updates (2 Dec 2026)
- **Customer groups** now holds everything that used to live on the Smart Audiences screen: the group table, the rules form, adding your own group by service or category, the Advanced AND/OR builder, and the sync controls.
- **Announce a new service** and **Seasonal and holiday messages** are one-off campaigns. Pick the day on the card; nothing is sent until you do, and each goes out once, on that day, to customers who agreed to offers.


## Testing a customer email

Open Customer engagement, then Customer emails, pick an email and press "Send me a test". A sample with made-up details is sent to your own address only. You can test one email once a minute. The sign-in code email cannot be tested.

## Customer engagement: occasions and reminders

Promotional campaigns now has a yearly occasions calendar (New Year, a festival with its exact day) and an Announce a new service card with a service picker. Customer emails lists the service, review and renewal reminders with preview, test and on/off. Saving never sends anything; a campaign only sends after its three confirmations.


### Customer engagement screens

Styles live in `assets/css/hvacb-engagement.css` (scoped to `.hvacb-eng`) and behaviour in `assets/js/hvacb-engagement.js`. Colour families are chosen in `src/Marketing/EngagementTheme.php`.


## Customer email designs

All 24 customer emails (booking, payment, account, plan and loyalty) come as editable MailerPress designs with one clear button each. Edit them in MailerPress; a changed design is checked and then goes live after a short wait, and an invalid one falls back to the standard email.

**Business logo.** Set it once under HVACB > Business profile. It is used in emails, on invoices and in the store settings. Use a transparent PNG for the cleanest look; a wide wordmark is shown at about 210px wide. The logo is built into each email design when the design is created, so after changing the logo ask for the designs to be rebuilt.


## Challenges (off by default)

Loyalty > Challenges (owner only). Switch Challenges on, make a draft, check the first three rounds, tick the confirmations and activate. Prizes need Give a reward to be on. To show customers their results, place the shortcode `[hvacb_challenge_results]` on a page for signed-in customers. Legal review of the public masked names and the results email is the owner's responsibility before enabling a challenge.
