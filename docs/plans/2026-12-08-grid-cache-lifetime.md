# Plan: trending grids refresh with the sync

- Spec: `docs/specs/2026-12-08-grid-cache-lifetime.md` (agreed). Read it first.
- Branch: `grid-cache-lifetime` from `develop`, in a worktree at `~/Plugins/mai-analytics-grid-cache-lifetime`. The main checkout stays on `develop`, because the shared production-copy site loads it.
- No version change, no tag, nothing into `main`.
- Tool rules from AGENTS.md: edit files with the Read, Edit and Write tools only, one plain command per Bash call, commit with `git -C <full path> commit -q -m "..."`, push as its own call.

## 1. Tests first

In `tests/test-grid.php`:

- Add `tearDown()` that runs `delete_option( 'mai_analytics_settings' )` and `wp_clear_scheduled_hook( 'mai_analytics_cron_sync' )`, then `parent::tearDown()` (`tests/test-cron.php:15-22` has the pattern). Filters a test adds don't need removing: `WP_UnitTestCase` restores every hook after each test.
- Mai Engine isn't loaded in the test suite, so `mai_get_version()` doesn't exist there. The version check lives in a protected method, `MaiGrid::engine_version(): ?string`, which returns `mai_get_version()` when the function exists and null otherwise. In the test file, declare a small subclass that overrides it with a public `$version` property, and use it for the lifetime tests.
- Set the data source with `update_option( 'mai_analytics_settings', [ 'data_source' => 'disabled' ] )` (as `tests/test-stats.php:66` does). Schedule the sync with `wp_schedule_event( time(), 'mai_analytics_15min', 'mai_analytics_cron_sync' )`. Call `Cron::add_schedule_filter()` in `setUp()` so `mai_analytics_15min` exists no matter what the bootstrap registered (`tests/test-cron.php:37` builds a `Cron` for the same reason).

Tests, each calling `cache_lifetime()` directly. Unless a test says otherwise: engine version `2.41.0`, event scheduled, `data_source` unset (so `self_hosted`), incoming 14400.

1. `mai_trending`: 900.
2. `mai_views`: 14400.
3. `_thumbnail_id`, and no `meta_key` at all: 14400.
4. Incoming 600 with `mai_trending`: 600.
5. Incoming 0, and incoming -1, with `mai_trending`: 900.
6. A `cron_schedules` filter at priority 20 setting `mai_analytics_15min` interval to 1800, with `mai_trending`: 1800.
7. The same 1800 filter, but the event cleared: 900. This proves the fallback doesn't just read the schedule.
8. A schedule name that's gone: run `wp_clear_scheduled_hook( 'mai_analytics_cron_sync' )` first, then write the event with `_set_cron_array()` under the unregistered schedule name `mai_test_gone` with a saved `'interval' => 1800`. Expect 1800, the saved interval, as core's `wp_reschedule_event()` would use (`wp-includes/cron.php:381-393`).
9. `data_source` `disabled`: 14400.
10. Engine version `2.40.0`: 14400. Engine version null: 14400. Engine version `2.41.0-beta.5`: 14400. Engine version `2.42.0-beta.2`: 900.
11. A string incoming value `'14400'` with `mai_trending`: 900, which proves the cast. A non-array query vars value: no error, 14400.
12. Registration: `10 === has_filter( 'mai_query_cache_ttl', [ $grid, 'cache_lifetime' ] )` on a fresh `new MaiGrid()`. Then read this instance's own entry, `$GLOBALS['wp_filter']['mai_query_cache_ttl']->callbacks[10][ _wp_filter_build_unique_id( 'mai_query_cache_ttl', [ $grid, 'cache_lifetime' ], 10 ) ]`, and check `accepted_args` is 2. The plugin's own `MaiGrid` and setUp's are in `callbacks[10]` too.

Run them and see them fail.

## 2. The callback

In `src/MaiGrid.php`:

- In the constructor, after the query filters: `add_filter( 'mai_query_cache_ttl', [ $this, 'cache_lifetime' ], 10, 2 );`
- Add `public function cache_lifetime( mixed $ttl, mixed $query_vars ): int`, with full PHPDoc (`@param` lines, a blank line, `@return`) and `@since 1.4.2`. The change is `Changed:` only, so the next version is a patch. Cast at the boundary: `$ttl = (int) $ttl`; when `$query_vars` isn't an array, return `$ttl`. Then:
  1. return `$ttl` unless `( $query_vars['meta_key'] ?? '' ) === 'mai_trending'` (cheapest check first);
  2. return `$ttl` when `Settings::get( 'data_source' )` is `disabled`;
  3. return `$ttl` unless `engine_version()` is a string and `version_compare( $version, '2.41.0', '>=' )`;
  4. `$interval = $this->sync_interval()` (below);
  5. return `$interval` when `$ttl < 1`, otherwise `min( $ttl, $interval )`.
- Add `private const FALLBACK_LIFETIME = 900;` with a comment that it is 15 minutes, the sync's own schedule (`src/Cron.php:179`). Don't write `15 * MINUTE_IN_SECONDS`: PHPStan here has no WordPress constants, so it adds a new error, and the baseline has no entry for this file.
- Add `private function sync_interval(): int`, with PHPDoc and `@since 1.4.2`, following core's order in `wp_reschedule_event()` (`wp-includes/cron.php:381-393`):
  1. `$event = wp_get_scheduled_event( 'mai_analytics_cron_sync' )`; return `self::FALLBACK_LIFETIME` when it isn't an object;
  2. when `$event->schedule` is a string and `wp_get_schedules()[ $event->schedule ]['interval']` is set, use that;
  3. otherwise use `$event->interval` when set;
  4. return the value as an int when it is 1 or more, otherwise `self::FALLBACK_LIFETIME`.
- Add `protected function engine_version(): ?string`, with PHPDoc and `@since 1.4.2`, returning `function_exists( 'mai_get_version' ) ? (string) mai_get_version() : null`.
- Don't use `Settings::get( 'sync_interval' )` or the `mai_analytics_sync_interval` filter. It is only reported to Mai Publisher and doesn't change the schedule.

Run the tests until they pass.

## 3. Changelog

Add at the top of `CHANGES.md`, under a new `## 1.4.2 (TBD)` heading:

`* Changed: Mai Post Grids set to Trending now refresh after each sync instead of every 4 hours, with Mai Engine 2.41.0 or later.`

Don't touch the version in `mai-analytics.php`.

## 4. Verify

1. Read the Status section of the shared production-copy site's `SITE-LOCK.md` (`ls ~/Herd/*/SITE-LOCK.md`) before running any suite.
2. Full suite in a throwaway copy, single site and `WP_MULTISITE=1`, as STATE.md describes. All tests pass.
3. PHPStan: `zsh ~/Plugins/.agents/stan-baseline.sh mai-analytics check`. No new errors.
4. By hand on the local test site named in the build prompt. It has Redis and Mai Engine 2.41.0 or later. Its own mai-analytics is a real folder holding an older version, not a link.
   1. Check `wp option get mai_analytics_settings`: `data_source` must not be `disabled`. Check `wp config get DISABLE_WP_CRON` is true. During the wait, don't open wp-admin (`Cron::ensure_healthy()` on `admin_init` forces a sync once the last is 30 minutes old, `src/Cron.php:85-112`) and don't run cron events (the upgrade schedules a trending prune). Either would rewrite `mai_trending`.
   2. Move the site's `wp-content/plugins/mai-analytics` folder to a backup path outside `wp-content/plugins`, and link the worktree in its place. Loading the newer code runs `Upgrade::maybe_upgrade()`, which updates `mai_analytics_version` and may schedule a trending prune (`src/Upgrade.php`). That's expected.
   3. With `wp eval`, confirm `apply_filters( 'mai_query_cache_ttl', 14400, [ 'meta_key' => 'mai_trending' ] )` gives 900, and 14400 for `mai_views`.
   4. Run `wp cache flush` so no grid entry stored with the old 4-hour lifetime is left. The site uses `WP_REDIS_SELECTIVE_FLUSH`, so only its own keys go. Then load a page with a Mai Post Grid set to Trending and note its order.
   5. Raise one lower post's `mai_trending` above the current top value with `wp post meta update`, noting the old value. Wait past 15 minutes, check with `wp post meta get` that the raised value is still there, load the page twice, and see that post at the top by the second load.
   6. Put the post's value back, remove the link, and move the original folder back.

## 5. Finish

1. Commit on the branch.
2. Rewrite STATE.md for the new state before the last commit.
3. Run `/pr-review-toolkit:review-pr` on the branch, fix what it finds, and commit.
4. Push the branch.
5. Merge into `develop` with a plain merge. If AGENTS.md still says merging into `develop` needs mai-coordinator's grant while the alignment pass runs, ask mai-coordinator first and wait for the grant.
