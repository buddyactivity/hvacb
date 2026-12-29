# HVACB coding standards

Enforceable, not aspirational: everything here is checked by a tool you can run, and the
reasons for each deviation from stock WordPress Coding Standards are written down. Run
`composer check` before a release.

## The toolchain

| Command | What it does | Must be |
|---|---|---|
| `composer lint` | `php -l` on every PHP file | exit 0 |
| `composer cs` | PHPCS gate against a recorded baseline | pass (no NEW violations) |
| `composer cs:baseline` | what the baseline currently records | shrinking over time |
| `composer cs:raw` | raw phpcs output, warnings included | — |
| `composer test` | unit tests for the WordPress-free rule classes | 0 failures |
| `composer verify:braces` | prove a brace pass preserved behaviour | pass |
| `composer stan` | PHPStan at level 1 | clean |
| `composer js` | ESLint on the readable JS sources | 0 errors |
| `npm run build -- --check` | every `.min` sibling up to date | up to date |
| `composer format` | cosmetic formatting, opt-in | — |

Setup: `composer install && npm install`, then `composer stubs` to put the WordPress stubs
where PHPStan expects them (`tools/wordpress-stubs.php`). None of this is needed on a
production host — the dev dependencies are never shipped and never loaded.

`composer test` is the exception: it needs none of that setup. It runs `php tests/run.php` on
a plain PHP binary, with no Composer install, no network and no WordPress, so it works in
environments where the package registry is unreachable. A single suite can be run by name,
for example `php tests/run.php Money`.

## Unit tests

`tests/unit/` covers the rule classes that carry no WordPress dependency — the booking state
machine, monetary arithmetic, settlement, payment-method selection, plan redemption and
cover, assignment, CRM identity, booking validation and phone normalization — plus the
booking write path, which is driven against a recording `$wpdb` stub.

Two rules keep this suite honest:

- **Assert behaviour, not implementation.** A test that only proves a method can be called
  without error is not worth its maintenance cost.
- **Tests go where the logic is pure.** Anything needing a real database, a live integration
  or rendered email belongs in the dev-tools QA suites that run inside WordPress
  (`src/QA/`), not here. The two layers are not interchangeable, and `tests/` is deliberately
  outside the PHPCS and PHPStan scopes, as `tools/` already is.

## Two rulesets, on purpose

`phpcs.xml.dist` is the **release gate**. It carries security, SQL safety, WordPress API
correctness, real bug patterns and documentation.

It does **not** report zero, and saying otherwise would be false: it reports **172 errors**.
An earlier version of this document claimed `composer cs` "must be clean" while the gate was
reporting 651 errors — the claim was simply wrong. Reclassifying sniffs until the number hit
zero would have been suppressing real findings to go green, which is the one thing a standard
must not do.

So `composer cs` runs `tools/cs-gate.php`, which compares the current violations against
`.phpcs-baseline.json` and **fails only when a file gains more violations of a sniff than the
baseline records**. The gate passes today, fails the moment someone adds a violation, and the
baseline is a visible number that should only go down. After you fix something, run
`composer cs:accept` to lock in the lower number. Never run it to make a failure disappear.

Two sniff families were moved to warning level rather than baselined, because a line-by-line
review found them to be false positives on this codebase and a *new* one should still be
visible: `WordPress.DB.PreparedSQL*` (405 findings) and
`WordPress.Security.NonceVerification` (71). Both reasons are written out in the ruleset.

`phpcs-format.xml.dist` is **cosmetics** — indentation, array alignment, call-signature
spacing. It is deliberately outside the gate. Running it across the whole tree would rewrite
roughly 33,000 lines, and every genuine change would become invisible in review. Run it on the
files you are already touching:

```
composer format -- src/Booking
```

Separating them is why the gate is readable at all: the raw `WordPress` standard reported
51,511 errors and 11,323 warnings on this codebase, of which 18,603 were space-vs-tab
indentation and roughly 12,000 more were array and call-signature spacing.

## Deviations from stock WPCS, and why

**File naming — excluded.** WPCS wants `class-booking-service.php`. `src/Core/Autoloader.php`
maps `HVACB\Booking\BookingService` straight to `src/Booking/BookingService.php`. Renaming 421
files would break every class load in the plugin. The convention here is PascalCase file name
equals class name, applied consistently.

**Yoda conditions — excluded from the format ruleset.** They exist to turn an `=`-for-`==`
typo into a compile error. This codebase uses strict comparison throughout, where that typo
is already fatal, so the readability cost buys nothing. 453 occurrences.

**`WordPress.DB.DirectDatabaseQuery` — warning, not error.** A plugin with 41 of its own
tables necessarily queries them directly. The sniff stays on as a map of where raw SQL lives,
so a *new* direct query is a conscious decision rather than a surprise.

**`WordPress.Security.EscapeOutput` — scoped off for ten presentation files.** Those files
route every output through a helper that escapes (`Storefront\Home::e()` and
`Storefront\Pages::e()` wrap `esc_html()`; `badge()`, `fact()`, `card_open()`, `heading()` and
`form()` build their markup with `esc_html`/`esc_attr`/`esc_url`). WPCS cannot follow a static
method call, so it reported all 201 of them. Every helper was read and verified on 22 Nov 2026.
The sniff stays on everywhere else, including every new file. **Inside those ten files the rule
is: output goes through a helper that escapes, or through `esc_*` directly — the sniff will no
longer catch a bare echo for you.**

**`WordPress.WP.GlobalVariablesOverride` — scoped off for `src/QA`.** The regression suites
save `$wp_filter`, isolate hook state for a test, and restore it. That is the technique
working, and `src/QA` only loads when dev tools are switched on.

**`testVersion` is a closed range, `7.4-8.3`.** An open-ended `7.4-` pulls in
forward-compatibility notices for versions nobody has tested — 389 findings for a single PHP
8.4 signature change alone. Raise the ceiling after you have tested the next version.

**Docblocks are warnings.** 1,678 functions had none. That is a real gap, but blocking every
commit on it would stall the work; close them file by file as you touch files.

## Conventions

- **Namespaces** map to directories under `src/`: `HVACB\<Area>\<Class>`. One class per file,
  file name equals class name.
- **Methods** are `snake_case`, matching WordPress rather than PSR, because this code sits
  inside WordPress hooks and reads better beside them. Classes are PascalCase.
- **Hooks, options, tables, cron events and transients** are prefixed `hvacb_`. Enforced by
  `WordPress.NamingConventions.PrefixAllGlobals`.
- **SQL**: always `$wpdb->prepare()` with `%d`/`%s` for every value. Table names come from
  `$wpdb->prefix` or a `table()` helper, never from input. Where an `IN (...)` list is needed,
  build the placeholder string (`implode( ',', array_fill( 0, count( $ids ), '%d' ) )`) and
  pass the values to `prepare()` — see `BookingRepository::items_for()`. Where a column name
  or sort direction comes from a request, map it through a whitelist and fall back to a
  default — see `BookingViews::order()`.
- **Output**: escape at the point of output. A helper that returns markup escapes everything
  it interpolates; a caller that echoes such a helper does not escape again.
- **Request input**: `wp_unslash()` then a `sanitize_*` call, then validate against an
  allow-list where the value is an enum.
- **Authorization**: a capability check for anything a signed-in user does, a nonce for admin
  form posts, and a hashed, expiring, single-use token for links sent to customers or
  technicians. A nonce is the wrong tool for a link opened by someone who is not logged in.
- **Error contracts**: `WP_Error` at REST and admin-action boundaries; exceptions inside a
  service where a caller is expected to catch them; `bool` only where false has one
  unambiguous meaning. Never swallow a `Throwable` without a comment saying why that is safe.
- **Types**: parameter and return types where the value is genuinely single-typed. Do not add
  a type or a cast to silence an analyser when the real type is a union.
- **Translations**: text domain `hvacb` everywhere, with a translator comment on every string
  that contains a placeholder.

## JavaScript and CSS

The readable files in `assets/` are the source of truth. There is no bundler and no transpile
step, so **what you write is what the browser runs**. The real baseline is ES2020 — the
sources already use 19 optional chains, 4 nullish coalescing operators, 38 `async`/`await` and
spread syntax — which means Chrome 80+, Safari 13.1+, Firefox 72+ (early 2020). Going above
that line without checking the baseline is a bug, not a modernisation.

`eslint.config.js` is tuned to catch mistakes, not to reformat: undefined and redeclared
variables, unreachable code, `eval`, bad `typeof`, self-comparison. Style rules are absent on
purpose.

Every asset has a `.min` sibling. `Support\Assets` serves the build, except when
`SCRIPT_DEBUG` is on, when no build exists, or **when the source is newer than the build** —
so a forgotten rebuild degrades to unminified rather than to stale behaviour. Rebuild with
`npm run build`; CI should run `npm run build -- --check`.

DOM selectors, `data-` attributes and custom event names are a contract between PHP and JS.
Renaming one is a breaking change, not a refactor.

## What must not change without a deliberate decision

- Hook names, callback identity, priorities and accepted-argument counts. In
  `Core/Plugin.php` the callback class strings carry **no leading backslash**: WordPress
  derives a callback's identity from that string and `__CLASS__` has none, so adding one
  registers a callback that `has_filter()` and `remove_filter()` cannot find. The plugin's own
  `fix-smoke` QA check catches exactly that.
- The deferred registrations in `Core/Plugin.php`. Modules whose `register()` only added hooks
  have those calls made directly in `boot()` so the class file loads only when its hook fires.
  Converting them back to `::register()` puts about 200 KB of PHP back on every request.
- REST namespace, routes, request and response shapes, and the order routes register in
  (`TeamModule` deliberately registers after `BookingController` so its routes win).
- Option names, custom tables, columns and indexes — including `link_sweep` and
  `link_role_state` on `hvacb_order_links`, and `Schema::VERSION`.
- Shortcode names and the storefront template contract.

## Open question: the PHP floor

The plugin header declares `Requires PHP: 7.4`. The deployment host runs 8.3.37, and nothing
in the source needs 7.4 — no PHP-8-only syntax is used either, so the code is currently
compatible with the whole 7.4–8.3 range. Raising the floor to 8.1 or 8.2 would allow typed
constants, enums, readonly properties and `never`, and would let PHPStan infer more.

This is a **product decision, not a cleanup**: it drops support for hosts still on 7.4, which
is exactly the constrained shared hosting this plugin targets. It has not been changed here.
To change it, decide the floor, update the header, `composer.json` and `testVersion` together,
and re-run the full check on the new matrix.
