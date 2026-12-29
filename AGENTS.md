# AGENTS.md

Notes for an AI agent working in this repository. Short on purpose.

## What this repo is

The HVACB WordPress plugin. Sites install it from a **GitHub release**, not WordPress.org.
`hvacb.php` registers `wpboilerplate/wpb-updater-checker-github`, which checks this repo.

## Release a new version

1. **Bump the version in three places.** They must match exactly or the build fails.
   - `hvacb.php` → `* Version:` header
   - `hvacb.php` → `define( 'HVACB_VERSION', ... )`
   - `tools/constants-stub.php` → `define( 'HVACB_VERSION', ... )` (analysis mirror)
2. **Add a `CHANGELOG.md` entry** at the top: `## <version> — <D Mon YYYY>`.
3. **Run the gate** (same commands CI runs):
   ```
   composer lint && composer cs && composer stan
   npm run lint && npm run build -- --check
   ```
4. **Commit, tag, push.** The tag is bare semver, no `v`:
   ```
   git commit -m "Release <version>"
   git tag -a <version> -m "..."    # annotated; its text is the release-notes fallback
   git push origin main && git push origin <version>
   ```
5. **Create the GitHub release** — `gh release create <version> --latest --notes-file <file>`.
   Pushing the tag starts the build, which waits up to 2 min for the release, then
   attaches `hvacb.zip`. If no release appears it publishes one from the tag annotation.
6. **Verify**: `gh run list` green, and `gh release view <version> --json assets` shows
   `hvacb.zip`.

## Update a site

Install `hvacb.zip` **from the release assets**. Never a source archive
("Source code (zip)", `/archive/`, `/zipball/`) — those have no `vendor/`, so the update
checker disappears and the site silently stops seeing updates.

After one such install, updates arrive in wp-admin by themselves. To test: Dashboard →
Updates → *Check again* (results cache for 12 hours).

## Rules that are easy to break

- **`vendor/` is not committed.** CI builds it with `composer install --no-dev`. It *is*
  shipped in the zip, because `hvacb.php` loads `vendor/autoload.php` at runtime.
- **Only a published release produces an update.** Pushing a tag or a commit to `main`
  does nothing visible to sites — detection is filtered to the release strategy.
- **A release with no `hvacb.zip` offers nothing.** Updates that are not GitHub release
  assets are dropped, so a missing asset means "no update", never a broken one.
- **Don't run `vendor/bin/phpcs` or `phpstan` directly.** Use `composer cs` / `composer stan`,
  which go through `tools/phpcs-shim.php` and `tools/phpstan-shim.php`. A vendor file exits
  during autoload unless `ABSPATH` is defined, so the bare binaries print nothing and
  succeed-looking failures result.
- **Don't "fix" the phpcs baseline by re-recording it.** `.phpcs-baseline.json` records
  accepted violations; `composer cs` fails only on *new* ones. Re-record with
  `composer cs:accept` only after genuinely fixing something, and say so in the commit.
- **Keep the `class_alias` in `hvacb.php`.** The updater package imports
  `…\v5\PucFactory`, which does not exist in the installed plugin-update-checker. Without
  the alias, wp-admin fatals on every request.

## Known, pre-existing, not yours to be surprised by

- `composer test` fails: `ChallengeConfigTest` asserts `Schema::VERSION` 30, the code says 31.
  CI does not run it.
- `composer cs` reports 257 accepted violations. That number should fall, never rise.
- `npm run lint` reports 6 warnings and 0 errors. Warnings do not fail the build.

## Sister repo

`buddyactivity/hvacb-onboarding` uses the identical release machinery and has its own
`AGENTS.md`. Fixes to the update path usually belong in both.
