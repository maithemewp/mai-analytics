# State
Updated: 2026-12-07 by Claude (Opus 5.5): released 1.4.1.

## Now
- **1.4.1 is released.** `main` is at 775c8ee (merge of develop), tag `v1.4.1` (object a535b23) is on it, and develop has the tag merged back. Sites update from `main` (`setBranch('main')`). No GitHub Releases exist, and none should: this plugin is on the tag-only model.
- 1.4.1 carries the fleet exclusion list in `.gitattributes` export-ignore and `.distignore` (agreed with the mai-updates session, which may later overwrite both byte-identical from the fleet source), mai-logger 0.2.1, PHPUnit 9.6.39 and yoast/phpunit-polyfills 4.0.0. The tag archive holds only the plugin: no tests, docs or agent files.
- `composer.json` pins `config.platform.php` to `8.1`, the plugin's floor. Without it, doctrine/instantiator resolves to 2.2.0 (PHP ^8.4) and the PHP 8.1 CI jobs can't install. No other mai plugin has this pin; mai-updates is taking it to Mike as a reopened fleet decision 1A.
- Every dependency is at its latest except PHPUnit, which stops at 9.6 (see Gotchas).
- Mai Publisher develop (a863cdf) bundles 1.4.1. Its releases are David's.
- Branches (`origin` is GitHub maithemewp/mai-analytics):
  - **`develop`:** the main checkout `~/Plugins/mai-analytics`, which the shared production-copy site loads.
  - **`main`:** 775c8ee, Release 1.4.1.
  - **`settings`** and **`trending`:** old 2023 branches. Leave them alone.

## Next
1. The fleet 1A pass (test CI on PHP 8.4, deployable check on 8.1) belongs to the mai-updates session, including whether the platform pin stays.
2. The next items are in TODO.md "Later". None is scheduled.

## Blocked / waiting on
- Nothing.

## Verify
- Before any suite or e2e, read the Status section of the shared production-copy site's `SITE-LOCK.md` (find it with `ls ~/Herd/*/SITE-LOCK.md`). A claim on that site needs Mike's grant. Write the claim and its close in that Status section.
- Run the suite in a worktree after `composer install`: `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`, and again with `WP_MULTISITE=1`. 379 tests at 1.4.1.
- `bin/install-wp-tests.sh wp_maianalytics_tests root '' localhost latest true` installs the test library under `$TMPDIR` (on this Mac `/var/folders/.../T/wordpress-tests-lib`), not `/tmp`. Set `WP_TESTS_DIR` and `WP_CORE_DIR` in front of it to install a second version, such as the 6.1 floor, elsewhere.
- The e2e, under a claim only: point the site's plugin link at the worktree, run `MAI_AUTH_SITE_OK=1 node bin/e2e.js --base https://<site>.test --wp <wordpress path>`, then point the link back at `~/Plugins/mai-analytics`.
- The guard: `php /tmp/dg-v1/bin/deployable-guard check --root=<repo path>` (clone `bizbudding/deployable-guard` at tag `v1` into `/tmp/dg-v1` if missing). It must print "OK: committed autoloader is deployable as-is."
- After a dev install, run `composer install --no-dev` and revert root-reference-only changes in `vendor/composer/installed.php` before committing.

## Gotchas
- PHPUnit 10 and later can't run WordPress's test library: `abstract-testcase.php:586-595` calls `PHPUnit\Util\Test::parseTestMethodAnnotations()`. PHPUnit 12 also needs class name = file name. Stay on 9.6.
- The tracker is off on a non-production site. The e2e turns it on with a must-use file, only for requests carrying its run's cookie.
- The shared production-copy site sets WP_HTTP_BLOCK_EXTERNAL. Core always lets `localhost` through (`wp-includes/class-wp-http.php`, `block_request()`), so the fake Matomo URL must use `localhost`, not `127.0.0.1`.
- A view saved in the same second a sync started falls on its boundary and is skipped by the next sync (`viewed_at > boundary`). The e2e waits a second before such a view.
- The shared production-copy site loads the main checkout through a symlink. Keep it on `develop`, and do code work and `main` merges in a worktree.
- Mai Publisher bundles this plugin from GitHub's zipball, so any root file not marked `export-ignore` in `.gitattributes` ships inside Mai Publisher.
- Core caches an empty list for an object whose meta read failed (`wp-includes/meta.php`, `update_meta_cache()`). Never read-add-write a count through the meta API.
- Every `mai_analytics_*` code string lives in `src/ErrorCode.php`, except `{slug}_invalid_request`, which `RestErrors` builds. `tests/test-error-codes.php` pins them all as literals.
- maiexpowp switches views off on a 404 `rest_no_route`, so plugin code must never answer that code.
- The WP test library turns `CREATE` and `DROP TABLE` into `TEMPORARY` forms before a test's own `query` filter sees them. Make queries fail with a `query` filter.
- wpdb records every failed query in `$EZSQL_ERROR`, even with errors suppressed. Routes that run several queries count that list.
- `%i` in `prepare()` needs WordPress 6.2. `tests/test-plain-text.php` refuses it.
- The commit hook refuses private site and client names, so write "the shared production-copy site".
- mai-logger and mai-package-loader are private. The install steps in `tests.yml` read the repo secret `COMPOSER_GITHUB_TOKEN` through `COMPOSER_AUTH`.
