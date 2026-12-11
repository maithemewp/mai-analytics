# State
Updated: 2026-12-11 by Claude (Opus 5.5): Site Kit every-address fix built and merged into develop.

## Now
- **Site Kit counts a post's views at every address it has had** (old category paths, no trailing slash, decoded special characters). On `develop` in the `## 1.4.4 (TBD)` section of CHANGES.md. Spec and plan are in `docs/archive/specs/` and `docs/archive/plans/`, marked built.
- How it works: `src/PermalinkReader.php` reads an address with the site's rewrite rules like `url_to_postid()`. `src/AddressMatcher.php` sorts requested paths into slug-rule posts (GA4 `ENDS_WITH`) and exact objects, and picks the one requested path each GA4 address counts toward. `SiteKit::get_views()` sends up to two reports per window; both must succeed.
- **1.4.4 is pending on develop**: fallback syncs start WP-Cron in the background, trending grids ignore a hidden Order By Views, views counted while a provider was off sync once it's back, and this Site Kit fix. The release is Mike's call.
- **No Mai Query Loop code in this plugin** until Mai Query Loop is in use and released (Mike, 2026-12-08). The work sits on `query-loop-orders`; revert 5c017c4 first to bring it back.
- **Mai Publisher** bundles this plugin through Composer (`^1.2`, from tags) and has 1.4.3 on its develop. We update its bundled copy on its develop after each release; never its `main` or tags, which are David's.

## Next
1. Mike decides when 1.4.4 ships. Then update Mai Publisher's bundled copy on its develop.
2. After 1.4.4 ships, on the production site that switched to Site Kit on 2026-12-09: warm the 200-post sample first (ID list and snapshot under `/tmp/matomo-research/data/`), compare with its earlier snapshot, then the full warm. No pacing needed (spec's Feasibility section).
3. Matomo totals on large sites (issue #15): spec `docs/specs/2026-12-09-matomo-totals.md` still to write. Sites with `%category%` permalinks need a day-by-day pull, with the same address rule.

## Blocked / waiting on
- Nothing.

## Verify
- Suite in a throwaway copy after a dev `composer install`: `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`, and again with `WP_MULTISITE=1`. 443 tests, 1298 assertions in both modes on 2026-12-11.
- `bin/install-wp-tests.sh wp_maianalytics_tests root '' localhost latest true` installs the test library under `$TMPDIR` (`wordpress-tests-lib`). Installed on 2026-12-11 (WordPress 7.2).
- PHPStan: `zsh ~/Plugins/.agents/stan-baseline.sh <folder under ~/Plugins> check`. Pass a worktree's folder name to check a branch.
- The guard: `php /tmp/dg-v1/bin/deployable-guard check --root=<repo path>` must print "OK: committed autoloader is deployable as-is."

## Gotchas
- The WP test library resets post types and permalinks between tests only for core's own suite. Plugin tests that change either must undo it in `tearDown()`. For `%category%` rules, set the structure, call `create_initial_taxonomies()`, then set it again, or the rules hold a literal `%category%`.
- `wp_insert_post()` turns `%e2%80%91` into `-` on save. To test an encoded slug, set `post_name` with `$wpdb->update()` and `clean_post_cache()`.
- Site Kit ANDs every report with a host filter only, so a subdirectory multisite sharing one GA4 property returns other sites' paths too. `PermalinkReader` reads an address outside the home path as nothing.
- Core caches a failed `get_page_by_path()` lookup as "no page". The reader throws on the failing query, but a later cache hit reads as not a page until the posts cache changes.
- PHPUnit 10 and later can't run WordPress's test library. Stay on 9.6.
- To assert a meta row was never written, use `metadata_exists()`: `mai_views` and its siblings default to `0`.
- `vendor/composer/installed.php` is committed on purpose: mai-package-loader reads it. A composer script blanks its root reference after installs (3da3b7f).
- Mai Publisher bundles this plugin from GitHub's zipball, so any root file not marked `export-ignore` in `.gitattributes` ships inside it.
- Core caches an empty list for an object whose meta read failed (`update_meta_cache()`). Never read-add-write a count through the meta API.
- Every `mai_analytics_*` code string lives in `src/ErrorCode.php`, except `{slug}_invalid_request`. `tests/test-error-codes.php` pins them.
- maiexpowp switches views off on a 404 `rest_no_route`, so plugin code must never answer that code.
- `%i` in `prepare()` needs WordPress 6.2. `tests/test-plain-text.php` refuses it.
- The commit hook refuses private site and client names, so write "a production site" or "a local test site".
