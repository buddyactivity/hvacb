## 3.15.8 — 29 Dec 2026

- Maintenance release. Adds `AGENTS.md`, which documents the release process and what breaks if it is skipped (a source archive has no `vendor/`, and only a published release carrying `hvacb.zip` produces an update). No change to plugin behaviour.

## 3.15.7 — 29 Dec 2026

- An update is now offered only when a GitHub release has been published. plugin-update-checker tries three strategies in order for a `main` release branch — the latest release, then the highest-numbered tag, then the branch itself, which simply reads the `Version:` header off `main`. A tag pushed without a release, or a plain commit that bumps the header, was therefore offered as an update, and it came from the source archive, which carries no `vendor/`. The detection list is now restricted to the release strategy, so no release means no update rather than a fall-through to something never published.
- The release-asset check added in 3.15.5 stays. The two guard different things: this one decides which reference is considered at all, that one decides what may be downloaded, and a release can still carry no usable zip.

## 3.15.6 — 29 Dec 2026

- HVACB now names the plugins it works with when one of them is missing, instead of leaving the owner to guess. Switching FluentCart, myCred, MailerPress and Bit CRM off together was tested on a live site and HVACB did not fail: every integration is guarded, so there was never a fatal error to fix. What there was instead was silence — the Payments screen said only "The store is unavailable", booking submission was blocked with no explanation, and the storefront rendered an empty page, none of which name a plugin or say what to do.
- Missing FluentCart is reported on every admin screen, because bookings cannot be taken without it: a booking is stored as a store order. Missing myCred, MailerPress or Bit CRM is reported only on HVACB screens and the plugins list, each saying which single feature is switched off, because a site may have gone without them deliberately.
- Each entry carries an Activate link when the plugin is already installed, an Install link when it is not, and no link at all when the current user may not do either.

## 3.15.5 — 29 Dec 2026

- An update is now refused unless it is a GitHub release asset. plugin-update-checker is told to *prefer* release assets, and with that preference it falls back silently to GitHub's generated source archive when a release carries no matching asset. That archive has no `vendor/`, so taking it would delete the update checker and the site would never see another version — what happened between 3.15.2 and 3.15.3. A release published without its zip now offers nothing instead of breaking every site that takes it.
- A copy with no `vendor/` directory now says so, in an admin notice shown to anyone who can update plugins, with a link to the latest release. Previously such a copy worked perfectly and simply never mentioned an update again, so the state was invisible.

## 3.15.4 — 29 Dec 2026

- No functional change. Published to confirm the GitHub update path keeps working after an update has been applied, which 3.15.3 could not prove on its own: 3.15.3 was installed over a build that still carried the old settings, so this is the first release reached from one that updates from a release asset.

## 3.15.3 — 29 Dec 2026

- Updates now install the zip attached to each GitHub release rather than GitHub's generated source archive. The archive is built from the repository, where `vendor/` is not committed, so updating through it would have removed the update checker and left a plugin that could no longer see its own updates. No other behaviour changed: this release exists to exercise the update path end to end.

## 3.15.2 — 29 Dec 2026

- Fixed: the build downloaded from a GitHub Actions run was a zip containing a zip, which WordPress rejects with "No valid plugins were found". `actions/upload-artifact` zips whatever it is handed and it was handed the finished `hvacb.zip`; it now receives the staged directory, so GitHub's own zipping produces the installable layout with `hvacb/` at the top level. Release assets were never affected, because GitHub serves them exactly as uploaded.
- Fixed: `composer cs` could not run on a fresh clone. phpcs's `installed_paths` is persisted by `dealerdirect/phpcodesniffer-composer-installer`, which does it by invoking phpcs during `composer install` -- at which point the update checker's `index.php` is already in Composer's `autoload.files` and exits, so the config file was never written while the installer still reported success. A machine that installed before the update checker was added kept a working config and saw nothing wrong; a clean checkout had every external standard missing. The phpcs and phpcbf wrappers now pass `installed_paths` per run.
- `cs-gate` reports the command, exit code and both output streams when phpcs produces no report, instead of discarding them and suggesting you run phpcs yourself.

## 3.15.1 — 29 Dec 2026

- Updates now come from this plugin's own GitHub repository instead of WordPress.org, through `wpboilerplate/wpb-updater-checker-github` (release branch `main`). `hvacb.php` loads `vendor/autoload.php` and registers the checker; the release zip ships a `--no-dev` `vendor/`, so the three runtime packages are present and the tooling is not.
- The package imports `YahnisElsts\PluginUpdateChecker\v5\PucFactory` but pins plugin-update-checker to `dev-master`, which ships only `v6` and `v6p0`. The class it calls does not exist, so its `admin_init` hook would have been a fatal error on every wp-admin request. `hvacb.php` aliases the v6 factory to the v5 name; the arguments and the three methods the package uses are identical. Remove the alias once the package imports a version it actually installs.
- `vendor/autoload.php` now exits unless `ABSPATH` is defined, because the package guards its autoloaded `index.php` with `defined( 'ABSPATH' ) || exit;`. PHP_CodeSniffer loads that autoloader itself, so `composer cs` and `composer stan` both died silently with no output and exit status 0. Both now run through thin wrappers (`tools/phpcs-shim.php`, `tools/phpcbf-shim.php`, `tools/phpstan-shim.php`) that define the constant and then include the real binary. A wrapper rather than `-d auto_prepend_file=`, which is `PHP_INI_PERDIR` and is honoured by the PHP used locally but not by the one GitHub Actions installs.
- Loading `vendor/autoload.php` is guarded by `is_readable()`, so a plain checkout of the repository (where `vendor/` is not committed) still activates.

## 3.15.0 — 29 Dec 2026

- Loyalty Challenges (schema 30, OFF by default): the owner defines a visit or spend challenge (one-off, daily, weekly, monthly, quarterly or yearly; local-midnight windows, grace days after the round ends). Winners are chosen once, by a frozen, repeatable rule (top customers, first to qualify, everyone who reaches a target, or everyone who qualifies) and paid as ordinary reward gifts. Orders placed before activation never count; refunded, cancelled, test, plan and unpaid orders do not qualify; ambiguous orders wait for the owner. A customer who did not win sees a private "Results are out" status, never an empty scratch card. Winners are listed with partly hidden names (for example Pr**a S**); each customer can opt out. Winners get the gift email; everyone else who qualified gets one informational notice (owner approves it per challenge when activating). Tables `challenges`, `challenge_rounds`, `challenge_orders`, `challenge_entries`, `challenge_allocations`. New capability `hvacb_manage_challenges` (owner tier). One-time cron event `hvacb_challenge_tick`; no recurring job. Not included: scratch-style prize reveal, random draws, service filters, per-order weighting, standalone orders, automatic withdrawal after a post-result refund.

- Give a reward (schema 29): the owner can give a customer points, a fixed-amount or capped-percentage voucher, a reward from the reward list, or a free service (verified accounts only), from the customer's ledger, the booking page, the Reputation case screen and the Loyalty overview. Every gift needs a reason, shows a review step, uses one confirmation key and never gives twice. Tables `reward_grants` (gift record, never a balance) and `reward_grant_counters` (gifts per person per day).
- Withdraw reward (no schema change): the owner can take back a given voucher or reward that is still unused, with a written reason. The voucher moves from ready to void in one compare-and-set, so a booking that takes it at the same moment either wins (it cannot then be withdrawn) or loses. A new gift state `withdrawn` is final. The customer statement shows "Withdrawn by the business"; a withdrawn gift is never emailed. Points are taken back with Adjust points, scratch cards are not covered.
- Withdraw any unused voucher (no schema change): the owner can take back any ready-to-use voucher a customer holds, whichever rule issued it (milestone, Order Booster, Win-back, referral, gift), from "Rewards this customer can still use" on the customer page. A voucher the customer bought with points and a scratch prize are refused. The rule's own record is untouched, so a milestone is not paid again.
- Gifts can be emailed (optional, one logical send per gift, explicit audited resend, no marketing consent implied) or sent as a scratch card that opens by itself at a deadline (default 30 days; vouchers count their validity from the day they are actually given). Nothing names the prize before a card is opened.
- A customer without a verified account can have a gift held for up to 180 days. It is released only when the same email address is verified and the account belongs to the same customer record.
- Adjust points: owner-only, off by default, always with a written reason; rejects an amount above the customer's balance; shown to the customer as "Adjustment by the business". Vouchers are not touched.
- Managers can be allowed to give rewards under Permissions (off by default, Manager only). The owner sets the most points, most voucher value and gifts per day; the daily count is taken with a single conditional UPDATE. A manager cannot give a free service, use Adjust points or change these limits.
- New capabilities `hvacb_issue_rewards` and `hvacb_adjust_points` (owner tier). New points references `hvacb_manual_reward` and `hvacb_manual_adjust`, shown in the statement as "Gift from the business" and "Adjustment by the business".
- New one-time cron events only when needed: `hvacb_gift_retry`, `hvacb_gift_mail`, `hvacb_gift_release`. No recurring job is added.

- Service profiles: new setting for plan visits, shared across a customer's units (default) or kept to one unit. Applies to customer bookings; staff are not limited.
- Service profiles: date fields (manufacturer warranty; insurance and emissions test; vaccination), a "Dates coming up" list for the owner, and optional customer email reminders (off by default).
- Fixed: a customer booking can set only the unit fields the booking sheet asks.

- Warranty per saved unit and job (schema 28): owners and managers add what is covered and until when on the booking page. Technicians see a running warranty on later bookings for that unit; customers see it in My account. It counts only once the job is completed.

- My account page (`[hvacb_storefront view="account"]`): emailed-code sign-in, bookings, book again, rewards, plans, saved units and own details.
- Service profiles for HVAC (AC), Automotive (vehicle) and Pet Services (pet). Tables `service_profiles` and `profile_visits` (schema 27). Settings and search are linked from the Booking catalogue.
- Booking sheet asks which unit a service is for only when it matters. Staff confirm or correct it on the booking page. Profiles are created when a job is completed.
- "Next service" is worked out per saved unit.
- Fixed: the service-due reminder email did not show the service name or dates.


### Service profiles: follow-up
- Several saved units due together now go out as one service reminder.
- Booking emails, calendar entries and the WhatsApp details name the saved unit.
- Fixed: service options are keyed by 'id', so the size per option reaches booking and settings.
- Fixed: My account shows the service date for walk-in jobs, takes the customer's name from their booking instead of "Customer", and has less space under the title.
- Fixed: the unit question numbers units only when the same option is booked more than once.

## 5 Dec 2026 - Customer emails: 24 editable designs, logo handling

- Added: `Notifications\EmailKit` (shared layout kit: header, status pill, headline, details card, one button, help line, footer) and `Notifications\EmailDesignSeed`, an owner-triggered one-off seeder (option `hvacb_design_seed_pending`, result in `hvacb_design_seed_result`). It builds all 24 supported customer emails as editable MailerPress block designs and validates each one before saving. The enquiry email is not part of the set.
- Added: auto-approval policy `hvacb_email_auto_approval_v1.enabled` is on. A rebuilt design is checked by the validator, waits out the quiet period, then goes live; invalid designs fall back to the standard email.
- Fixed: the business logo was drawn at a fixed 64px, so a wide wordmark was unreadable. `CampaignBuilder::brand()` now returns `logo_ratio` (width / height) and the original Media Library file URL; `EmailKit::header_section()` sizes the logo by ratio (210px for wide wordmarks, 170, 110, 64 for square marks).
- Fixed: Business profile saved FluentCart's `store_logo` as a bare URL, which left FluentCart's Store Logo picker with a broken image. `BusinessProfilePage::push_to_store()` now writes FluentCart's own format (`id`, `url`, `title`).
- Note: the logo is built into each design when it is created. After changing the business logo, run the seeder again so the designs pick it up. A transparent PNG is best; a logo with a solid grey background shows as a grey box on white emails.
- Not yet built: hero image, manage/reschedule page, balance "Pay now" button. Real-inbox tests (Gmail, Outlook, Apple Mail, dark mode) are still to do.

## 3 Dec 2026 - Customer engagement UX pass

- Promotional campaigns: a live campaign no longer shows "Before you can turn it on"; zero counts read "No one right now".
- Customer emails: the service reminder, review follow-up and subscription renewal reminder now sit in one "Reminders and follow-ups" group with preview, test and on/off. Delivery check moved out of Advanced to a link under the list.
- Announce a new service: pick a service from the Booking catalogue and a day; the email names it.
- Seasonal and holiday messages: a yearly occasions calendar (add, change, turn off, remove; New Year and Christmas one-tap). A moving-date festival is added with its exact day and shows "Needs a new day" once it passes.
- EmailPreflight now allows four named per-send tags (service_name, service_note, occasion_name, occasion_greeting) because MailerPress fills only plain tags for custom-hook data.
- Send ledger key includes the occasion, so a customer can get several occasions on the same day.

# HVACB changelog

## 2 Dec 2026 - Customer emails: layout and test sends

- Changed: the Customer emails tab no longer has a "More" menu. The On/Off state and a single "Turn off" / "Turn on" button sit at the top right of each email. "Edit this email" and "Send me a test" sit together under the preview.
- Added: `Notifications\EmailSampleMail`. Every customer email that can be previewed now has "Send me a test", including Enquiry received, Request received and Confirmed. The test goes only to the signed-in person's own address, uses sample details, carries a "Test email" notice, and is limited to one per email per minute.
- Unchanged: emails the design engine already tests still use `EmailTestSend`. The sign-in code email stays plain and has no test.
- Verified: integrity 43/43, debug log clean, test sent for Confirmed, Request received and Enquiry received.

# HVACB changelog

## 2 Dec 2026 - Customer engagement

### Customer groups tab absorbs Smart Audiences
- The Customer groups tab now holds everything the old Smart Audiences screen did: the six rules are editable under "How the groups are decided", "Add your own group" adds a service or category group, "Advanced: build your own audience" (AND / OR, up to three rules) sits in a closed fold, and "Connection and refresh" (sync health, refresh) is a second closed fold. Groups the owner adds also appear in the table, with a Remove button.
- The "Recommended groups" check marks and the "01 / 02 / 03" step labels are gone. Saving keeps the groups already saved in the email tool unchanged (the form posts them as hidden values).
- Forms post to the `SmartAudiencesPage` handlers (validation and sync unchanged). Notices show on the tab through `audience_note`.
- Removed: the legacy Smart Audiences screen. `SmartAudiencesPage` now holds form handlers only, and the `advanced` and `audiences` tab addresses open Customer groups.
- Verified: save from the browser shows "Saved"; integrity 43/43; tests 105 passed.

### One-off campaign cards
- "Announce a new service" and "Seasonal and holiday messages" can be switched on. The owner picks a day on the card (new `OneOffDates`, option `hvacb_one_off_dates_v1`). The daily scan sends once on that day, and for two days after if a run was missed, to subscribed HVACB customers. No day means nothing is sent.
- `LifecycleRules` has a `send_on` rule for both cards; `EngagementTriggers` has hooks `service_announcement` and `occasion_greeting`.
- Each card has a prepared email and a MailerPress workflow (campaigns 36 and 37, workflows 9 and 10), linked and approved. The "Who it goes to" box shows a plain line for cards with no named group.
- Tests: 105 passed. Integrity 43/43.

### Lifecycle campaigns, offers and VIP
- Added: four lifecycle campaigns on the Promotional campaigns tab (Welcome, thank-you after the first booking, second-booking nudge, anniversary of the first booking), decided by `LifecycleRules` and fired by `LifecycleEmails` through the shared daily scan.
- Added (MailerPress, not plugin code): workflows 5-8 and campaigns 32-35 for those four emails.
- Verified: each of the four sends once through the daily scan, and VIP recognition and promotions send end to end (dummy data only).
- Added: "Promote services and offers" now runs through `PromotionOffer`, one offer email per customer per offer id.
- Added: "Reward your best customers" runs through `VipRecognition`.
- Added: Customer emails tab. "Turn this email off/on" in the More menu, renewal reminder settings inside a closed "Advanced settings and delivery checks" section. The "change the wording" and "edit the design" panels were removed from that section. The tab fills the screen instead of stopping at 1200px.
- Changed: `MarketingPrograms::definitions()`, `EngagementTriggers`, `ActivationReadiness` and `Modules` know the four new programs; the older Programs screen has icons for them.
- Fixed: the Special offer, Thank-you and Refer-a-friend MailerPress workflows each send their own campaign instead of the win-back email.
- Retired: `repeat_bookings` and `reviews` no longer appear in the owner's "what needs me" list.

## 3.14.0 — 27 Nov 2026

- All Bookings desktop table header fixed on the live page: the header tick box and the row tick boxes now share one left edge, and every header label is the same size (13px) on one centre line. Three older rules were fighting the new stylesheet: `admin.min.css` forced header cells to 11.5px `!important` (plain labels were smaller than sortable ones), the row tick box is a `td.check-column` while the earlier fix targeted `th` (row boxes sat 8px left of the header box), and the Booking column's sort link was `display:block` (label 3px low). Overrides are appended to `bookings-list.css`; they can be simplified once the legacy list rules are removed. Look only; no handler, permission, query or schema change.

- All Bookings cards (phone and iPad) now stand out and carry the key facts: each card has a soft gradient edge and a lifted shadow; the service ordered, the appointment date and time, and the full address (street, area, city, postal code) are shown in lightly shaded panels with a small icon, in that order. A team member still sees only the area on bookings that are not theirs, with the note that the full address shows once the booking is theirs. Single booking page: the pinned action bar now sits directly on the bottom tab bar; `admin-shell.js` copies the tab bar's real height into `--hvacb-tabbar-h` and `booking-page.css` uses it instead of the fixed 64px (which left a gap on some devices). Look and placement only; no handler, permission, query or schema change.

- All Bookings list rebuilt for phones and iPad to match the approved mobile design (`bookings-list.css` and `bookings-list.js` rewritten as single scoped files; `BookingsTable` and `BookingsPage` markup updated). On phones (up to 782px) and tablets (783-1320px) every booking is a card: number and total, status and payment badges, customer name, a wide Call button showing the number with WhatsApp and Directions beside it, the address, the services (with a "Show all" pill), date and time with a Today or Overdue flag, the pay line, and one full-width action button, with a "..." only when the booking has more actions. Tablets show two cards per row. On phones the filters sit in a bottom sheet behind one Filters button (same form, same fields). Pagination, rows per page and totals are sized for touch. A team member sees only the area (no street address, no Directions button) on bookings that are not theirs, with a note saying the full address shows once the booking is yours. The WordPress Screen Options panel is no longer hidden on this screen. Layout and markup only; no handler, permission, query or schema change.

- Booking page History rewritten for the business owner (new `BookingHistory` class): closed until opened, newest first, plain words with the person's name ("Confirmed by Meera", "₹1,000.00 received (UPI), by Ravi") instead of "user #1". Customer-record sync, order plumbing, email hand-off and the "technical details" list are no longer shown. Booking page header/address/email layout fixes.

- Single booking page restyled to match the approved lavender design exactly (colours, type sizes, placement): job strip, journey card, next-step banner, soft payment tiles, History newest first, "Admin details" fold. Card titles now match the design (Work and items, Customer feedback, Internal notes, History). Look and placement only; no feature or handler changed. Removed the stale `booking-page.min.css`.

- Booking page layout rebuilt to the approved design: sticky header with sub-line, Next step strip with the journey, Job card, one "Add item" panel (catalogue, one-off, quantity) over the existing add-work handler, Call/WhatsApp/Email buttons, technician, location, customer record and policies cards, Activity timeline, new stylesheet with light and dark. Legacy methods and the old stylesheet layers removed.

Single booking page redesign, plus three optional new features. No schema change (still version 26). Every existing action, form, nonce and permission on the booking page is unchanged.

### Single booking page (`admin.php?page=hvacb&booking=<id>`)
- **Clearer layout.** A job strip at the top shows the service, the service date in large type, the customer's address (with *Open map* and *Copy*) or "At our location", and the technician. The booked date is quiet text. Repeated details were removed: the old "Full appointment details" fold and the separate location card are gone.
- **Booked by line.** "Booked online by the customer", "Booked by <name> (team)", "Entered by the team" or "Walk-in customer", with the date.
- **Customer history.** "3rd booking, 2 earlier" opens a list of that customer's earlier bookings (only those the viewer may see), each linking to its own page.
- **Calm styling.** One heading colour, soft non-teal buttons, a plain bold *Bookings* back link.
- New `Admin\Bookings\BookingStrip`; `BookingPage` and `BookingPanels` reorganised.

### Optional features (each off by default, switched on under Booking rules > Other rules)
- **Satisfaction code** (`satisfaction_enabled`). The service-completed email carries two 6-digit codes, satisfied and not satisfied. The technician enters the one the customer gives on a *Customer satisfaction* card. Codes are derived (HMAC of booking and site secret), never stored, never shown to staff and never passed to automations. One answer per booking, five wrong tries, "Customer did not respond" option. *Not satisfied* opens a service case through `Reputation\Cases`; neither answer affects review invitations or points. New `Reputation\Satisfaction`; answers are rows in the booking history.
- **Before and after photos** (`photos_enabled`). Private photos on a real booking, up to 24, 8 MB each (JPEG, PNG, WebP). Stored in `uploads/hvacb-private/bookings/<id>/` behind a deny-all rule and served only through the booking endpoint after capability, nonce and booking-scope checks. Each upload is verified as an image, straightened, shrunk to 1600 px and re-saved as JPEG (location data removed). Owners and managers can remove photos; team members can add. New `Admin\Bookings\BookingPhotos`.
- **Next service card.** On a completed booking, shows when each service with a return cycle is due again, whether the customer already rebooked, and whether the repeat-service reminder is on. Owners and managers can move the due date, turn the reminder off, or reset. The change is one booking-history row read by `AudienceEngine::customer_fields()`, so the repeat-service audience follows it. The card draws nothing when no service has a return cycle. New `Marketing\ServiceReturn` and `Admin\Bookings\BookingReturnCard`.

### Known and unchanged
- `BookingDetail::appointment_card()` is no longer called by the booking page. It was left in place to avoid rewriting a 62 KB file in this change; remove it with the next edit to that file.
- Not yet checked on a physical phone or iPad; checked by rendering pages as owner and manager and by test tools only.
- Sending the repeat-service reminder still needs the program switched on and approved under Marketing.

## 3.13.2 — 23 Nov 2026

Maintenance and reliability. No feature changes, no schema change (still version 26), and the
3.12.0 deferred-loading optimizations are untouched.

**Business identity now agrees across reads and writes.** `BusinessContext::business_id()`
returned 0 when the `hvacb_business_id` option was missing, while 29 other call sites, every
`business_id` column default and `SlotLock` all resolved the same situation to 1. Reads
therefore disagreed with writes: `AudienceEngine` filtered bookings on 0 against rows holding
1 and matched nothing, and `Reputation\Cases` rejected every case for the same reason. The
accessor now answers 1, matching the rest of the codebase; the new `BusinessContext::configured()`
carries the "no business chosen yet" question that the 0 used to answer, so
`BusinessContext::get()` and the `RecipientAccess` guards behave exactly as before.

- `BookingRepository::create()` now writes `business_id` on each booking item, inherited from
  the parent booking, instead of leaving the column to its `DEFAULT 1`. `replace_items()`
  already did this.
- `BookingService::create()` now stamps `business_id` on the booking itself, so there is a real
  value for lines, quotes and notices to inherit.
- `TeamStore::save()` now stamps `business_id` on a new team member, which
  `Reputation\Cases` looks members up by.
- `SlotLock` is deliberately unchanged: the business id is part of its advisory-lock name, and
  changing how that is resolved would let requests on old and new lock names run concurrently
  during a deploy. Its existing expression already resolves to the same value.

**Transaction failures no longer leave a transaction open.** `BookingRepository::create()` and
`replace_items()` returned on a failed `COMMIT` without a `ROLLBACK`, leaving the connection
inside a transaction for the rest of the request. Both now roll back. A failed `COMMIT` is
reported as an *uncertain* outcome rather than a definite failure, because the server may have
committed before the connection dropped; the error carries `outcome => unknown` and the row id
so a caller can check instead of retrying. The unique `idempotency_key` continues to be what
makes a client retry safe.

**Unit tests.** New `tests/` suite: 212 tests, 490 assertions, run with `composer test` or
`php tests/run.php`. Plain PHP — no Composer install, no network, no WordPress. Covers the
booking state machine, `Money`, `SettlementRule`, `PaymentRules`, `RedeemRules`, `CoverMath`,
`AssignmentRules`, `CrmRules`, `BookingRules` and `PhoneNormalizer`, plus the booking write
path against a recording `$wpdb` stub.

**Smaller fixes**

- `BookingRepository::replace_items()` read `$item['variant_id']` unguarded, emitting a PHP
  warning and storing 0 where `create()` correctly stores `null` on a nullable column. Found
  by the new tests.
- `StorefrontPage::render()` guards its dynamic `tab_*` dispatch with `method_exists()`. The
  tab key was already whitelisted, so this is not a security fix; it turns a future
  maintenance slip into a visible notice rather than a fatal error on a live admin screen.
- The two empty `catch` blocks in `Reputation\Cases` now say why they are empty.
- `tools/lint.php` also covers `tests/`.

**Documentation.** The 3.13.1 audit's REST-route finding was wrong and is corrected in
`REMAINING_IMPROVEMENTS.md`: `AssignmentRoutes` does pass `$override` for `/slots`, and
`BookingController::slots()` is called by `AssignmentRoutes::slots()` rather than being
unreachable. No route code was changed.

## 3.13.1 — 22 Nov 2026

Fixes defects in 3.13.0's own quality tooling, found by external review. No plugin behaviour
changed; `Core/Plugin.php`, `Schema.php`, `IndexUpgrade.php` and `Support/Assets.php` remain
untouched.

### The tooling was broken in ways that mattered
- **`composer lint` could not fail.** The script ended `| grep -v 'No syntax errors' || true`.
  The pipe discarded php's exit status and `|| true` discarded what was left: a file with a
  syntax error produced exit code 0. Reproduced, then replaced with `tools/lint.php`, which
  exits 1 on any parse failure. Verified in both directions.
- **The gate claimed to be clean and was not.** `CODING_STANDARDS.md` said `composer cs` "must
  be clean" while phpcs reported 651 errors. New `tools/cs-gate.php` compares against
  `.phpcs-baseline.json` and fails only on violations NEW since the baseline, so the gate is
  both passable and meaningful. Verified by injecting a deliberate violation (fails, exit 1)
  and removing it (passes, exit 0). Baseline recorded at **172 errors across 69 files**, down
  from 651 after two reviewed false-positive sniff families moved to warning level with their
  reasons stated in the ruleset.
- **`SOURCE_AUDIT_COMPLETE.csv` recorded 0 errors for every file.** The generator compared
  phpcs's `Type` column against `'ERROR'` while phpcs emits `'error'`, so every finding was
  counted as a warning. Regenerated; it now matches the gate exactly.

### The brace-equivalence proof was overstated
3.13.0 claimed that comparing brace-stripped token streams proved the program unchanged. It
does not. These have identical brace-stripped streams and different control flow:

```php
if ( $a ) foo(); bar();        // original
if ( $a ) { foo(); bar(); }    // not equivalent
```

The claim has been withdrawn and replaced with a second check that closes the gap: for every
control structure that was unbraced before, confirm the new braces enclose exactly that body
and nothing more. Both checks now ship as `tools/verify-brace-pass.php`.

Run against the 3.13.0 brace commit: 242 files, token equivalence **pass**, 2,686
originally-unbraced bodies examined, **0 misplaced**. The pass was in fact behaviour-preserving
— but 3.13.0 had not actually shown it.

### Code
- `Marketing/MarketingSync.php` — the four silent `catch ( \Throwable $e ) {}` blocks now
  state why swallowing is safe in each case (MailerPress absent or on a different schema;
  nothing written, or idempotent work retried on the next sync). Comments only.

### Added
- `.github/workflows/quality.yml` — runs `composer lint` on PHP **7.4, 8.1 and 8.3**, which is
  the only real evidence of 7.4 compatibility, plus the gate, PHPStan, ESLint and a check that
  no `.min` asset is stale.
- `tools/lint.php`, `tools/cs-gate.php`, `tools/verify-brace-pass.php`, `.phpcs-baseline.json`.

### Known and unchanged
- 2,357 lines still have a statement on the opening-brace line. A pass with
  `Squiz.ControlStructures.ControlSignature` was attempted and **reverted**: it inserted a
  newline between `:` and `?>` in alternative-syntax templates, which changes emitted HTML,
  and left 788 lines unindented. Cosmetic gain, real risk — not worth it as a mass rewrite.
  Fix these in files you are already working in.
- No lockfiles. `composer.lock` and `package-lock.json` could not be generated here (no
  registry access); run `composer install && npm install` once and commit both.
- **Still no runtime test.** See `BLOCKERS_AND_UNTESTED.md`.

## 3.13.0 — 22 Nov 2026

Code-quality and tooling release. **No feature, workflow, integration, permission, hook,
REST route, option, table or index changed.** The 3.12.0 shared-hosting work is intact and
verified: `Core/Plugin.php` was not modified at all, the 25 deferred registrations and their
callback identities are unchanged, the eight `rest_api_init` registrations keep their order,
schema stays at 26 with `link_sweep` and `link_role_state`, and `Support\Assets` keeps its
stale-build guard.

### Enforceable standards (new)
- `phpcs.xml.dist` — the release gate: security, SQL safety, WordPress API correctness, real
  bug patterns. Errors block a release; warnings are a backlog that must not grow.
- `phpcs-format.xml.dist` — cosmetics, deliberately outside the gate. Running the stock
  `WordPress` standard across the tree would rewrite about 33,000 lines and bury every real
  change; splitting the two took the gate from 51,511 errors to a readable report.
- `phpstan.neon.dist` — **clean at level 1**, with the third-party integration namespaces
  (FluentCart, Bit CRM, MailerPress, myCred) declared as the guarded optional dependencies
  they are, rather than silenced wholesale.
- `eslint.config.js` — **0 errors**. Tuned to catch mistakes, not to reformat.
- `tools/build-assets.mjs` — deterministic `.min` rebuild with a `--check` mode for CI.
- `composer.json` / `package.json` scripts: `lint`, `cs`, `cs:all`, `format`, `stan`, `js`,
  `js:build`, `check`. `.editorconfig` added.
- `CODING_STANDARDS.md` — the standard, with a written reason for every deviation from stock
  WPCS and a list of what must not change without a deliberate decision.

### Code changes
- **Braces on every inline control structure** — 2,686 occurrences across 242 files. A
  token-stream comparison of every modified file proves braces are the only change: strip
  whitespace, comments and brace tokens and the before/after streams are identical.
- `Automation/WorkflowActionLinks.php` — `$amount_minor` is now declared before the branch
  that assigns it. Behaviour is unchanged (the success message that reads it only runs when
  that branch ran), but the invariant no longer depends on two separate conditionals agreeing,
  which is what a later edit would quietly break. This is cash-receipt messaging.
- `assets/js/hybrid-owner.js` — four shadowed locals renamed (`list` → `removeList`/`addList`,
  and two different buttons that shared one `var add` → `addTemplateBtn`/`addQuestionBtn`).
  The old code worked by accident of ordering. Locals only: no selector, `data-` attribute or
  event name changed. Its `.min` sibling was rebuilt.

### Audited, deliberately not changed
- **No SQL injection found.** All 405 `PreparedSQL` findings are false positives or safe by
  construction: values go through `%d`/`%s`, table names come from `$wpdb->prefix`, `IN ()`
  lists are built as placeholder strings, `ORDER BY` goes through the `BookingViews::order()`
  whitelist, and `Reputation\Cases::listing()` clamps its limit to 1–100 before interpolating.
- **No CSRF found.** The two endpoints without a nonce authenticate with hashed, expiring,
  single-use tokens compared by `hash_equals`, with replay-safe compare-and-set updates — and
  for cash receipts the authorised amount is bound into the token. A nonce would be the wrong
  tool there: the person opening the link is not signed in.
- **No XSS found.** 201 of 248 escaping findings were calls to helpers that do escape; every
  helper was read and verified.
- **No real defects from PHPStan.** Its two leads were both false positives: `UpiManual` does
  extend FluentCart's `AbstractPaymentGateway`, and `$amount_minor` was already guarded.
- **No dead classes.** Confirmed again at 426 files.

### Known and recorded
- 644 gate findings remain, 405 of them the verified-safe SQL pattern. See
  `CODE_QUALITY_BASELINE.md` for the full classification.
- 1,678 functions still lack a docblock (reported as warnings, to be closed file by file).
- **Nothing in this release was tested at runtime.** The connector was read-only by
  instruction and no staging environment was available. See `BLOCKERS_AND_UNTESTED.md`.

## 3.12.0 — 22 Nov 2026

Shared-hosting optimization release. No feature was removed, disabled or changed. No business
outcome, financial calculation, permission or notification behaviour changed.

### Database
- **Added two indexes to `hvacb_order_links`**: `link_sweep (state, cancel_done, updated_at)`
  and `link_role_state (role, state)`. The table had no index on `state`, `role` or
  `updated_at`, which is what the five-minute background sweeps filter and sort by. Measured at
  50,000 bookings: the order sweep went from 24.08 ms examining 49,984 rows (full table scan
  plus filesort) to 5.23 ms examining 1,560; the completed-order sweep from 30.34 ms to
  12.00 ms; the dashboard stuck-order count from 13.65 ms to 0.14 ms.
- Schema version 25 -> 26.
- New `Database\IndexUpgrade` applies those indexes to existing installations directly, because
  `dbDelta` cannot be relied on to add a key to a table that already exists. One autoloaded
  option read once it has run.

### Request cost
- 18 modules whose `register()` only added hooks now have those `add_action`/`add_filter` calls
  made directly in `Plugin::boot()`. Same hook, callback, priority and argument count,
  registered at the same point in boot, so firing order is unchanged — but PHP loads the class
  only when the hook actually fires. REST controllers, booking-email designs and the FluentCart
  guards no longer load on an ordinary page view: 76 class files down to 58, 200,110 fewer bytes
  (-23.8 %) and 3,722 fewer lines of PHP per request.
  On a host with OPcache this showed no measurable page-load gain (-55 KB peak memory, no
  separable time change), because OPcache already caches the compiled bytecode. The benefit is
  for hosts without OPcache, or with a small one shared between sites.

### Assets
- Added minified builds for all 27 JS and 16 CSS files (JavaScript -26 %; `booking.js`
  139,010 -> 101,895 bytes).
- New `Support\Assets` decides which file to serve. It prefers the build, except when
  `SCRIPT_DEBUG` is on, when no build exists, or when the source file is newer than the build —
  so editing a source file on the server can never be shadowed by a stale minified copy.
  All 38 JS/CSS enqueues route through it.

### Package
- Removed 28 backup artifacts (`*.pre310`, `*.pre3101`, `*.pre3102`, `*.pre3103`, `*.pre3110`),
  516,795 bytes of superseded source that was being shipped in the installable zip.

### Fixes
- `email-discovery-smoke` asserted the native email catalogue holds 26 keys. 3.11.0 added
  `loyalty.points_expiring`, `loyalty.voucher_expiring` and `loyalty.scratch_card` without
  updating it, so the check had been reporting a failure that was not real. The catalogue
  returns 29; the assertion now says so and carries a note to update it deliberately.

### Developer tooling (off unless dev tools are enabled)
- New `QA\PerfHarness`: seeds marked synthetic bookings with bulk SQL (firing no booking hooks,
  so no email, CRM, loyalty or notification work), times the real sweep and dashboard queries
  with `EXPLAIN` flags, and deletes exactly what it created. Abilities `perf-seed`, `perf-bench`,
  `perf-indexes`, `perf-cleanup`.

### Verified
268 assertions across 9 regression and smoke suites executed and passing on a live site,
including booking lifecycle (41), plan emails (42), financial contracts (36), account rewards
(28), CRM-to-myCred posting (26), partial payments (18) and guest privacy (17). All 425 PHP
files parse on PHP 8.3.37. Minified JavaScript has NOT been exercised in a browser; see
REGRESSION_RESULTS.md.

## 3.9.0 — 17 November 2026

Back-office redesign and white-labelling. No change to booking, payment, loyalty, plan or email-sending rules; no database change.

### Added
- **One admin design system** (`assets/css/hvacb-ui.css`, loaded last on every HVACB screen): shared colour and type tokens, one button style with a single dark primary action, one field style, one table style, one card, one status badge, one notice style. Every older per-screen stylesheet now reads the same tokens.
- **One tab style everywhere.** Seven different tab and pill treatments (Marketing, Rewards, Messages, Reputation, Storefront, Booking rules, Bookings, Inbox) are now the same underline tabs; second-level choices are one segmented control.
- `hvui-*` building blocks (tiles, checklist, progress, grids) for new screens. The Dashboard uses them.

### Changed
- **No third-party product names on screen.** About 390 owner-visible texts were reworded: orders/payments/products/store, customers and pipeline, points, marketing and email designer. Text read only by developers or connected AI assistants (ability descriptions, log lines) keeps the real names so those tools still work.
- Admin accent is a fixed ink/navy; colour is used only for status. The business logo and name still brand the sidebar.
- Marketing tabs renamed: Grow your business, Audiences, Customer emails. The Customer emails screen has a plain introduction instead of the technical "delivery ownership" panel, and no longer shows internal message keys.
- Coloured "hero" banners and gradients replaced by plain headers; emoji icons removed from the reward preset picker.
- Plugin description no longer names a vendor.

## 3.8.0 — 17 November 2026

Product clean-up release. No change to booking, payment, loyalty, plan or email-sending rules, and no database schema change (`Schema::VERSION` stays 25).

### Fixed
- **PHP 7.4 compatibility:** removed a PHP 8-only `mixed` return type in `Admin/NativeBundleMapper` that would raise a type error on PHP 7.4.
- **Deactivation left scheduled jobs behind:** only 5 of roughly 25 HVACB cron hooks were cleared. `Core/Lifecycle::deactivate()` now clears every `hvacb_`-prefixed event, recurring and one-off.
- **Uninstall was incomplete:** with "delete data" enabled it now also removes HVACB transients, `hvacb_` user meta and HVACB roles/capabilities, and it always removes scheduled events.
- **Email preview sample data:** the sample balance and the sample visit date no longer overwrite each other (`EmailCatalogue::sample_facts()`).
- **Dashboard "needs attention" link** pointed at a retired admin address and relied on a redirect; it now opens Messages & alerts directly.
- Removed a call to a method that never existed (`IndustryProfile::report_gaps()`), previously hidden by a catch-all.

### Changed
- **Developer QA tooling is off by default.** The `src/QA/` abilities and the two test-send abilities load only when `HVACB_DEV_TOOLS` is true or the `hvacb_dev_tools` option is set. A customer installation no longer exposes fixture-creating or mail-sending test tools.
- **Combined points email is the default on a new site.** Activation seeds `hvacb_points_digest_v1` without overwriting an existing setting.
- README and ARCHITECTURE now describe current behaviour only; the development journal was moved out of the plugin package.

### Removed
- `_retired/` (three retired source files) and two `.bak` assets.
- Unused classes: `Admin/WhatsAppCard`, `Admin/LoyaltyPresetPage`, `Identity/ContactIdentityGuard`, `Commerce/OrderConsistency`, `Growth/LoyaltyPresets`, `Growth/IndustryLoyaltyPresets`, `Growth/LoyaltyPlanner`, `Marketing/RenewalEmail`, `Marketing/CampaignEmailDesign`, `Marketing/CampaignPlan`.
- The retired campaign builder: six `admin_post` handlers with no form (build, reset, enable, disable, preview, colour) and the code behind them. `Marketing/CampaignBuilder` keeps only brand facts, linked-workflow status and "pause win-back".
- The retired enquiry-to-order stub (`BookingService::create_order()` and its admin action); quotes are the only route from enquiry to order.
- The unreachable loyalty "apply program" screen, whose submit handler always returned an error.
- About 45 methods with no caller anywhere in the plugin.
- Three one-off rollout tests for the points digest that were tied to a development-site booking ID.


## Customer engagement redesign (4 Dec 2026, dummy site hvac.hvacb.com)

Presentation only. No activation, consent, MailerPress, nonce or capability logic changed.

- New scoped stylesheet `assets/css/hvacb-engagement.css` (all rules start `.wrap.hvacb-admin.hvacb-eng`, no `!important`) and `assets/js/hvacb-engagement.js` (collapsible email categories, search, no-reload swap of the email and campaign detail panes; everything still works without JavaScript).
- New `Marketing/EngagementTheme.php`: maps email categories (by keyword, fallback slate) and campaigns to six soft colour families. Green is reserved for done states.
- Rebuilt markup of the three tabs (`CustomerEmailsView`, `CustomerGroupsView`, `CampaignsView`, `OccasionCalendar`, `OneOffDates`, `EngagementPanel::render_bar`, `MarketingPage` header and tabs) with classes instead of inline styles.
- Customer groups: green Refresh button (the existing `?refresh_groups=1` recount) and an "Updated ... ago" stamp; the permanent "Connection and refresh" fold is removed. "Sync customer details" (same `hvacb_audience_refresh` handler and nonce) now shows only when the sync failed or has never run.
- Success messages are toasts that fade; problems stay as notices.
- Wording: "Before it can start", "Review and switch on", shorter groups intro, plural fix for "1 person".
