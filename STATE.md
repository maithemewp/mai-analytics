# State
Updated: 2026-12-11 by Claude (Opus 5.5): Site Kit every-address spec and plan agreed, build next.

## Now
- **Site Kit undercounts posts with old addresses.** GA4 keeps every address a page loaded at, so a post's views are split across old category paths, the address without its trailing slash, and the decoded form of an encoded slug. The provider only asks for the exact current path. On a production site that switched to Site Kit on 2026-12-09, a warm showed drops on moved posts.
- **Agreed fix:** spec `docs/specs/2026-12-10-site-kit-every-address.md`, plan `docs/plans/2026-12-10-site-kit-every-address.md`. A post's views are matched by slug (GA4 `ENDS_WITH`), and an address only counts when the site's rewrite rules read it as that post. Pages, terms, authors, archives, the front page, query-string paths and all-digit slugs keep exact matching.
- **Build in the worktree** `/Users/jivedig/Plugins/mai-analytics-site-kit-every-address`, branch `site-kit-every-address`. The main checkout stays on `develop`.
- **1.4.4 is pending on develop** (`## 1.4.4 (TBD)` in CHANGES.md): fallback syncs start WP-Cron in the background, trending grids ignore a hidden Order By Views, and views counted while a provider was off sync once it's back. The Site Kit fix joins it. The release is Mike's call.
- **No Mai Query Loop code in this plugin** until Mai Query Loop is in use and released (Mike, 2026-12-08). The work sits on `query-loop-orders`; revert 5c017c4 first to bring it back.
- **Mai Publisher** bundles this plugin through Composer (`^1.2`, from tags) and has 1.4.3 on its develop. We update its bundled copy on its develop; never its `main` or tags, which are David's.

## Next
1. Build the plan in a fresh session, then `/pr-review-toolkit:review-pr`, archive the spec and plan, merge into `develop`.
2. After 1.4.4 ships: warm the 200-post sample on the production site first, compare with its earlier snapshot, then the full warm.
3. Matomo totals on large sites (issue #15): spec `docs/specs/2026-12-09-matomo-totals.md` still to write. Sites with `%category%` permalinks need a day-by-day pull; the Site Kit fix doesn't reach them.

## Blocked / waiting on
- Nothing.

## Verify
- Suite in a throwaway copy after a dev `composer install`: `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`, and again with `WP_MULTISITE=1`. 393 tests, 1171 assertions in both modes on 2026-12-08.
- `bin/install-wp-tests.sh wp_maianalytics_tests root '' localhost latest true` installs the test library under `$TMPDIR`. It was not installed on 2026-12-11.
- PHPStan: `zsh ~/Plugins/.agents/stan-baseline.sh <folder under ~/Plugins> check`. Pass the worktree's folder name to check a branch.
- The guard: `php /tmp/dg-v1/bin/deployable-guard check --root=<repo path>` must print "OK: committed autoloader is deployable as-is."

## Gotchas
- The WP test library resets post types and permalinks between tests only for core's own suite (`WP_RUN_CORE_TESTS`). Plugin tests that change either must undo it in `tearDown()`.
- `wp_insert_post()` turns `%e2%80%91` into `-` on save. To test an encoded slug, set `post_name` with `$wpdb->update()` and `clean_post_cache()`.
- Site Kit ANDs every report with a host filter only, so a subdirectory multisite sharing one GA4 property returns other sites' paths too.
- PHPUnit 10 and later can't run WordPress's test library. Stay on 9.6.
- To assert a meta row was never written, use `metadata_exists()`: `mai_views` and its siblings default to `0`.
- `vendor/composer/installed.php` is committed on purpose: mai-package-loader reads it and Composer's InstalledVersions.php requires it. A composer script blanks its root reference after installs (3da3b7f).
- Mai Publisher bundles this plugin from GitHub's zipball, so any root file not marked `export-ignore` in `.gitattributes` ships inside it.
- Core caches an empty list for an object whose meta read failed (`update_meta_cache()`). Never read-add-write a count through the meta API.
- Every `mai_analytics_*` code string lives in `src/ErrorCode.php`, except `{slug}_invalid_request`. `tests/test-error-codes.php` pins them.
- maiexpowp switches views off on a 404 `rest_no_route`, so plugin code must never answer that code.
- `%i` in `prepare()` needs WordPress 6.2. `tests/test-plain-text.php` refuses it.
- The commit hook refuses private site and client names, so write "a production site" or "a local test site".
