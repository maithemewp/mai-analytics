# State
Updated: 2026-12-07 by Claude (Opus 5.5): released 1.4.0.

## Now
- **1.4.0 is released.** `main` is at a2a6e4b (merge of develop), tag `v1.4.0` is on it, and develop has the tag merged back. Sites update from `main` (`setBranch('main')`). The tag is for the record. No GitHub Releases exist, and none should: this plugin is on the tag-only model.
- 1.4.0 carries plugin-update-checker 6.0, the 2026-11-18 to 11-20 alignment and review-fix pass, the e2e script, the provider-unreached fix, and `fix/sync-meta-read`. That last one makes the sync add to view counts in one SQL UPDATE and fire `updated_{type}_meta`, and `Stats::recompute_total()` keeps the stored total when its meta read fails.
- Checks at release: 379 unit tests on single site and multisite, and the e2e on the shared production-copy site at 3db6649 with 242 of 242 passing and no retries. The deployable-guard check printed OK.
- The committed `vendor/composer/installed.php` and `installed.json` now come from a no-dev install, with the root lines kept stable.
- Branches (`origin` is GitHub maithemewp/mai-analytics):
  - **`develop`:** the main checkout `~/Plugins/mai-analytics`, which the shared production-copy site loads.
  - **`main`:** a2a6e4b, Release 1.4.0.
  - **`feat/e2e`, `fix/provider-unreached`:** merged and released. `fix/sync-meta-read` is merged, released and deleted.
  - **`settings`** and **`trending`:** old 2023 branches. Leave them alone.
- The packaging fix (`.gitattributes` export-ignore for the agent and working files) is on develop, unreleased. It is packaging only, so it can wait for the next real release.

## Next
1. Mai Publisher takes 1.4.0 only together with plugin-update-checker 6 (1.3.7 requires `^5.0`, 1.4.0 requires `^6`). That update is on Mai Publisher's develop only. Its releases are David's.
2. The next items are in TODO.md "Later". None is scheduled.

## Blocked / waiting on
- Nothing.

## Verify
- Before any suite or e2e, read the Status section of the shared production-copy site's `SITE-LOCK.md` (find it with `ls ~/Herd/*/SITE-LOCK.md`). mai-coordinator closed on 2026-11-30, so a claim on that site needs Mike's grant. Write the claim and its close in that Status section.
- Run the suite in a worktree after `composer install`: `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`, and again with `WP_MULTISITE=1`. 379 tests at 1.4.0.
- `bin/install-wp-tests.sh wp_maianalytics_tests root '' localhost latest true` installs the test library under `$TMPDIR` (on this Mac `/var/folders/.../T/wordpress-tests-lib`), not `/tmp`. Point `WP_TESTS_DIR` at what it printed.
- The e2e, under a claim only: point the site's plugin link at the worktree, run `MAI_AUTH_SITE_OK=1 node bin/e2e.js --base https://<site>.test --wp <wordpress path>`, then point the link back at `~/Plugins/mai-analytics`.
- The guard: `php /tmp/dg-v1/bin/deployable-guard check --root=<repo path>` (clone `bizbudding/deployable-guard` at tag `v1` into `/tmp/dg-v1` if missing). It must print "OK: committed autoloader is deployable as-is."
- Commit no `vendor/` change from a dev install on a feature branch.

## Gotchas
- The tracker is off on a non-production site. The e2e turns it on with a must-use file, only for requests carrying its run's cookie.
- The shared production-copy site sets WP_HTTP_BLOCK_EXTERNAL. Core always lets `localhost` through (`wp-includes/class-wp-http.php`, `block_request()`), so the fake Matomo URL must use `localhost`, not `127.0.0.1`.
- A view saved in the same second a sync started falls on its boundary and is skipped by the next sync (`viewed_at > boundary`). The e2e waits a second before such a view.
- The shared production-copy site loads the main checkout through a symlink. Keep it on `develop` with docs-only commits, and do code work in a worktree on a feature branch.
- Mai Publisher bundles this plugin, and its releases are David's. A site running only the bundled copy never gets the activation, deactivation or uninstall fixes. Composer installs the bundled copy from GitHub's zipball, so any root file not marked `export-ignore` in `.gitattributes` ships inside Mai Publisher. AGENTS.md, CLAUDE.md, STATE.md, TODO.md and .distignore were marked on develop after 1.4.0, so they leave Mai Publisher's copy from the next tag on.
- Core caches an empty list for an object whose meta read failed (`wp-includes/meta.php`, `update_meta_cache()`), and keeps answering "no meta" until that cache entry is deleted. Never read-add-write a count through the meta API.
- Every `mai_analytics_*` code string lives in `src/ErrorCode.php`, except `{slug}_invalid_request`, which `RestErrors` builds. `tests/test-error-codes.php` pins them all as literals.
- maiexpowp switches views off on a 404 `rest_no_route`, so plugin code must never answer that code.
- The WP test library turns `CREATE` and `DROP TABLE` into `TEMPORARY` forms before a test's own `query` filter sees them, and restores hooks after every test. Make queries fail with a `query` filter.
- wpdb records every failed query in `$EZSQL_ERROR`, even with errors suppressed. dbDelta()'s DESCRIBE probe fails on a fresh install, and `create_table()` leaves it out on purpose. Routes that run several queries count that list.
- `%i` in `prepare()` needs WordPress 6.2. `tests/test-plain-text.php` refuses it, because on 6.2 and later it builds the same query.
- The commit hook refuses private site and client names, so write "the shared production-copy site".
- mai-logger and mai-package-loader are private since 2026-12-01. The three install steps in `tests.yml` read the repo secret `COMPOSER_GITHUB_TOKEN` (the classic `ghp_` token) through `COMPOSER_AUTH`. A worktree's `composer install` needs a local Composer token with access to maithemewp.
