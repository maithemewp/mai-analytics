# State
Updated: 2026-12-08 by Claude (Opus 5.5): 1.4.2 is released; develop has the update-bots removal and the fleet exclusion files.

## Now
- **Branch `query-loop-orders` (not merged):** `MaiGrid` registers "Views" (`mai-analytics/views`) and "Trending" (`mai-analytics/trending`) orders with Mai Query Loop on `mai_query_loop_init`, args from `MaiGrid::loop_order_args()`. 398 tests in both modes, PHPStan clean. Unreleased, no version change.
- **1.4.2 is released.** `main` is at c4442ad, tag `v1.4.2`, and develop has the tag merged back. Sites update from `main`. No GitHub Releases; this plugin is on the tag-only model.
- 1.4.2 adds `MaiGrid::cache_lifetime()` on Mai Engine's `mai_query_cache_ttl`: Mai Post Grids set to Trending get the sync's real interval (900 s by default) as their soft lifetime instead of 4 hours, on Mai Engine 2.41.0 and later. Spec `docs/specs/2026-12-08-grid-cache-lifetime.md`, plan `docs/plans/2026-12-08-grid-cache-lifetime.md`. It also carries PHPStan level 5 with a baseline (142 errors, 137 on develop since) and the WordPress 7.2 test fix, both dev-only.
- **Mai Publisher** bundles this plugin through Composer (`^1.2`, from tags). Its develop has mai-analytics 1.4.2 (f406bf7, 2026-12-08). We update its bundled copy on its develop; never touch its `main` or tags, which are David's.
- Branches (`origin` is GitHub maithemewp/mai-analytics): `develop` is the main checkout; `main` is c4442ad; `settings` and `trending` are old 2023 branches, leave them alone.

## Next
1. Mai Engine's fix for rebuilt grids keeping their old order shipped in 2.42.0-beta.4 (fd478653f, release commit 5508658cd). Checked by hand on a local test site on 2026-12-08 against 87344be43: a rebuilt trending grid shows the new order, and a fresh grid cache hit runs no trending query. Sites need that Mai Engine version before this change pays off for grids without deferred excludes.
2. 1.4.3 is ready to release when Mike asks: it removes `wp mai-analytics update-bots` and ships the fleet `.distignore` and `.gitattributes`. Update Mai Publisher's bundled copy on its develop afterwards.
3. Held fleet conventions, Mike's call: PHP lives in `src/`, not the fleet's `inc/classes/`, and the suite stays on PHPUnit 9.6, not 10 (see Gotchas).

## Blocked / waiting on
- Nothing.

## Verify
- Suite in a throwaway copy after a dev `composer install`: `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`, and again with `WP_MULTISITE=1`. 393 tests, 1171 assertions in both modes on 2026-12-08 (branch `grid-cache-lifetime`).
- `bin/install-wp-tests.sh wp_maianalytics_tests root '' localhost latest true` installs the test library under `$TMPDIR`.
- PHPStan: `zsh ~/Plugins/.agents/stan-baseline.sh <folder under ~/Plugins> check`. Pass the worktree's folder name to check a branch; `mai-analytics` checks develop.
- The e2e: point the site's plugin link at the worktree, run `MAI_AUTH_SITE_OK=1 node bin/e2e.js --base https://<site>.test --wp <wordpress path>`, then point it back.
- The guard: `php /tmp/dg-v1/bin/deployable-guard check --root=<repo path>` must print "OK: committed autoloader is deployable as-is."

## Gotchas
- Mai Engine's grid cache stores nothing under `SCRIPT_DEBUG` (mai-cache `can_cache()`), so a by-hand grid check on a local site needs it off for the test.
- Before Mai Engine fd478653f, a grid cache hit on a grid without deferred excludes left its served list in core's `post-queries` cache, so the next rebuild read the old order back. On an older Mai Engine, check a lifetime by reading the stored entry (`w` and `s` in the transient), not the page order.
- PHPUnit 10 and later can't run WordPress's test library. Stay on 9.6.
- To assert a meta row was never written, use `metadata_exists()`: `mai_views` and its siblings are registered with a default of `0`.
- `vendor/composer/installed.php` is committed on purpose: mai-package-loader reads it. After a dev install, run `composer install --no-dev` and revert root-reference-only changes there.
- Mai Publisher bundles this plugin from GitHub's zipball, so any root file not marked `export-ignore` in `.gitattributes` ships inside it.
- Core caches an empty list for an object whose meta read failed (`update_meta_cache()`). Never read-add-write a count through the meta API.
- Every `mai_analytics_*` code string lives in `src/ErrorCode.php`, except `{slug}_invalid_request`. `tests/test-error-codes.php` pins them.
- maiexpowp switches views off on a 404 `rest_no_route`, so plugin code must never answer that code.
- The WP test library turns `CREATE` and `DROP TABLE` into `TEMPORARY` forms before a test's own `query` filter sees them. wpdb records every failed query in `$EZSQL_ERROR`, even with errors suppressed.
- A view saved in the same second a sync started is skipped by the next sync. The e2e waits a second before such a view.
- `%i` in `prepare()` needs WordPress 6.2. `tests/test-plain-text.php` refuses it.
- The commit hook refuses private site and client names, so write "the shared production-copy site" or "a local test site".
- The tracker is off on a non-production site. The shared production-copy site sets WP_HTTP_BLOCK_EXTERNAL, so fake provider URLs use `localhost`.
- mai-logger and mai-package-loader are private. CI reads `COMPOSER_GITHUB_TOKEN` through `COMPOSER_AUTH`.
