# State
Updated: 2026-12-08 by Claude (Opus 5.5): WordPress 7.2 pass.

## Now
- **1.4.1 is released.** `main` is at 775c8ee, tag `v1.4.1` (object a535b23) is on it, and develop has the tag merged back. Sites update from `main` (`setBranch('main')`). No GitHub Releases exist, and none should: this plugin is on the tag-only model.
- `develop` carries the fleet pass on top of 1.4.1: PHPStan at level 5 with a day-one baseline (142 errors), `phpstan/phpstan` 2.4 and `php-stubs/wordpress-stubs` 7.1 as dev tools, a `composer stan` script, the shared PHPStan workflow, and a trimmed AGENTS.md. No production dependency changed.
- **WordPress 7.2 (2026-12-08):** the suite runs on it with no plugin change. CI already installs `latest`. Nine "nothing was written" checks in `tests/test-sync.php` and `tests/test-provider-sync.php` now use `metadata_exists()`. 7.2's test library keeps registered meta between tests (7.1's unregistered it all after each test), so `get_post_meta()` returns the registered default `0` for a missing row, as it does on a real site. php-stubs/wordpress-stubs has no 7.2 release yet (newest v7.1.2).
- `composer.json` pins `config.platform.php` to `8.1`, the plugin's floor (fleet decision 1A-a).
- Every dependency is at its latest except PHPUnit, which stops at 9.6 (see Gotchas).
- Mai Publisher bundles this plugin through Composer. Its releases are David's.
- Branches (`origin` is GitHub maithemewp/mai-analytics):
  - **`develop`:** the main checkout `~/Plugins/mai-analytics`, which the shared production-copy site loads.
  - **`main`:** 775c8ee, Release 1.4.1.
  - **`settings`** and **`trending`:** old 2023 branches. Leave them alone.

## Next
1. Mike decides how `wp mai-analytics update-bots` and the fleet exclusion list fit together (see Blocked).
2. The next items are in TODO.md "Later". None is scheduled.

## Blocked / waiting on
- **`.distignore` and `.gitattributes` are held, not copied from the fleet source.** `wp mai-analytics update-bots` (`src/CLI.php:752`) includes `bin/update-bot-patterns.php` at runtime, and the fleet list excludes `/bin/`. This repo's own lists already exclude `/bin/`, so the command already fails with "bin/update-bot-patterns.php not found." on every installed copy. The only other difference from the fleet source is the PHPStan lines (`/vendor/php-stubs/`, `/phpstan.neon.dist`, `/phpstan-baseline.neon`), so the two PHPStan files ship in installed copies and in Mai Publisher until this is settled.

## Verify
- `zsh ~/Plugins/.agents/audit.sh mai-analytics` prints the plugin name, the PHPUnit 10 major (blocked, see Gotchas), and the drifted `.distignore` and `.gitattributes` (held, see above).
- Before any suite or e2e, read the Status section of the shared production-copy site's `SITE-LOCK.md` (find it with `ls ~/Herd/*/SITE-LOCK.md`). A claim on that site needs Mike's grant.
- Run the suite in a throwaway copy after a dev `composer install`: `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`, and again with `WP_MULTISITE=1`. 379 tests, 1148 assertions in both modes on 2026-12-08, and again on WordPress 7.2 (PHP 8.2 and 8.4, single site).
- `bin/install-wp-tests.sh wp_maianalytics_tests root '' localhost latest true` installs the test library under `$TMPDIR`, not `/tmp`.
- The e2e, under a claim only: point the site's plugin link at the worktree, run `MAI_AUTH_SITE_OK=1 node bin/e2e.js --base https://<site>.test --wp <wordpress path>`, then point the link back at `~/Plugins/mai-analytics`.
- PHPStan: `zsh ~/Plugins/.agents/stan-baseline.sh mai-analytics check` runs it in a throwaway copy.
- The guard: `php /tmp/dg-v1/bin/deployable-guard check --root=<repo path>` must print "OK: committed autoloader is deployable as-is."
- After a dev install, run `composer install --no-dev` and revert root-reference-only changes in `vendor/composer/installed.php` before committing.

## Gotchas
- PHPUnit 10 and later can't run WordPress's test library: `abstract-testcase.php` calls `PHPUnit\Util\Test::parseTestMethodAnnotations()`. Stay on 9.6.
- To assert a meta row was never written, use `metadata_exists()`. `mai_views` and its siblings are registered with a default of `0`, so `get_post_meta()` never returns `''` for them.
- `vendor/composer/installed.php` is committed on purpose: mai-package-loader reads it.
- `bin/update-bot-patterns.php` calls `exit( 0 )` when its fetch fails, which ends `wp mai-analytics update-bots` with no WP-CLI message. It also writes into `data/`, which a plugin update replaces.
- The tracker is off on a non-production site. The e2e turns it on with a must-use file, only for requests carrying its run's cookie.
- The shared production-copy site sets WP_HTTP_BLOCK_EXTERNAL. Core always lets `localhost` through, so the fake Matomo URL must use `localhost`, not `127.0.0.1`.
- A view saved in the same second a sync started falls on its boundary and is skipped by the next sync (`viewed_at > boundary`). The e2e waits a second before such a view.
- Mai Publisher bundles this plugin from GitHub's zipball, so any root file not marked `export-ignore` in `.gitattributes` ships inside Mai Publisher.
- Core caches an empty list for an object whose meta read failed (`update_meta_cache()`). Never read-add-write a count through the meta API.
- Every `mai_analytics_*` code string lives in `src/ErrorCode.php`, except `{slug}_invalid_request`. `tests/test-error-codes.php` pins them all as literals.
- maiexpowp switches views off on a 404 `rest_no_route`, so plugin code must never answer that code.
- The WP test library turns `CREATE` and `DROP TABLE` into `TEMPORARY` forms before a test's own `query` filter sees them. Make queries fail with a `query` filter.
- wpdb records every failed query in `$EZSQL_ERROR`, even with errors suppressed. Routes that run several queries count that list.
- `%i` in `prepare()` needs WordPress 6.2. `tests/test-plain-text.php` refuses it.
- The commit hook refuses private site and client names, so write "the shared production-copy site".
- mai-logger and mai-package-loader are private. CI reads the repo secret `COMPOSER_GITHUB_TOKEN` through `COMPOSER_AUTH`.
