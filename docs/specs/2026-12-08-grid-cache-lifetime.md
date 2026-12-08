# Trending grids refresh with the sync

- Date: 2026-12-08
- Status: agreed
- Decided by: Mike, 2026-12-08, in the session that investigated the query cache.
- Code read: mai-analytics `develop` at 686a1ff (1.4.1), Mai Engine `develop` and its tags 2.40.0 and 2.41.0, WordPress 7.1.5.

## The problem

Mai Engine 2.40.0 and later keep Mai Post Grid results in their own cache (`lib/classes/class-mai-query-cache.php`). It stores which posts a grid shows and in what order. The cache doesn't watch meta, so a sync that changes view counts doesn't refresh it. On current Mai Engine a grid is marked out of date when a post of its type is published, updated while published, or deleted, or when its terms change (`on_transition()`, `on_delete()`, and the term handlers added in 2.41.1). Otherwise the list lasts for the soft lifetime, 4 hours by default (`TTL`, line 33).

So a Mai Post Grid set to Trending can keep its list for up to 4 hours on a site that isn't publishing. A post that goes viral can stay out of the trending grid that long. The view count printed on each card is always current, because each sync write clears that post's meta cache. Only the list and its order lag.

## The change

Mai Analytics hooks Mai Engine's `mai_query_cache_ttl` filter and shortens the soft lifetime of trending grids to the sync interval.

- **Which grids:** the query vars' `meta_key` is `mai_trending`. `MaiGrid::handle_query()` sets it for the "Trending" query type (`src/MaiGrid.php:131-135`). Grids sorted by views (`meta_key` `mai_views`) keep their lifetime. Lifetime totals change slowly, and their query is the expensive one. On a large local copy a views-sorted grid query took about 2.3 s, against about 0.2 s for trending, because nearly every post has a `mai_views` row while `mai_trending` rows exist only for posts trending now.
- **Which Mai Engine:** 2.41.0 and later only, checked with `function_exists( 'mai_get_version' ) && version_compare( mai_get_version(), '2.41.0', '>=' )`. 2.41.0 is the first release with a soft lifetime: an entry past it is still served while it is rebuilt (`lifetimes()`, line 1267 on develop, 1244 in 2.41.0). A `2.41.0-beta.N` site fails the check (`version_compare()` ranks it below `2.41.0`), which is the safe side. `2.42.0-beta.2` passes. `mai_get_version()` always exists when the filter runs, because only Mai Engine applies the filter. On 2.40.0 the filter value is the entry's expiry (`2.40.0:vendor/maithemewp/mai-cache/src/Cache.php`, `write_swr()`), so a short value would delete the entry every interval and make the next visitor rebuild it during their page, with a stampede risk on busy sites.
- **The lifetime:** the interval the sync actually runs on, worked out the way core does when it reschedules an event (`wp_reschedule_event()`, `wp-includes/cron.php:381-393`). Read the event with `wp_get_scheduled_event( 'mai_analytics_cron_sync' )`. Use its schedule's interval from `wp_get_schedules()` when that name is registered, otherwise the interval saved on the event, otherwise 15 minutes when no event is scheduled. The schedule is 15 minutes (`src/Cron.php:177-184`) unless a site changes it through `cron_schedules`. Write the 15-minute fallback as a class constant of 900, not `15 * MINUTE_IN_SECONDS`: PHPStan here doesn't know WordPress's time constants, and the baseline has no entry for `src/MaiGrid.php`. Don't use the `mai_analytics_sync_interval` filter: it is only reported to Mai Publisher and doesn't change the schedule (`README.md:181`).
- **Never longer than the incoming value:** return the smaller of the incoming value and the interval. A site that already set a shorter lifetime keeps it. An incoming value of 0 or less means "no soft deadline" to mai-cache, which is the longest lifetime, so treat it as longer than the interval and return the interval.
- **Off when tracking is off:** when `Settings::get( 'data_source' )` is `disabled` nothing syncs, so return the incoming value unchanged.
- **No new filter.** A site that wants a different value uses `mai_query_cache_ttl` at a later priority. A filter added here could never be removed (AGENTS.md: nothing exposed is renamed or removed), and nobody has asked for one.
- **No caching of the interval.** Mai Engine only applies the filter when it stores an entry or queues a rebuild, never on a cache hit (`class-mai-query-cache.php:625`, `:751`, `:1240` on develop), so the lookup is rare.
- **Cheap checks first:** check `meta_key` before reading settings, so the many non-trending grids return at once.
- **The hard lifetime is untouched.** Mai Engine keeps it at least as long as the soft one (`lifetimes()`).

## What it costs, and who waits

When a trending grid's list is past its lifetime, Mai Engine rebuilds it in one of two ways:

- **After the page**, when the grid defers its excludes (it has an exclude list, no offset or paging, and `no_found_rows`), the entry was stored by IDs, and the server can finish the response early (`can_rebuild_after_page()`, line 781 on develop; `Mai_Grid::can_defer_excludes()`). Nobody waits.
- **During the page** otherwise. With a persistent object cache, one visitor wins the lock and rebuilds while the rest get the old list. Without one, the lock is per request, so every visitor in that short window rebuilds.

A trending rebuild took about 0.2 s on the large local copy. So the cost is at most one visitor paying about 0.2 s per trending grid per interval.

## What a visitor sees

A post's new views reach a trending grid after the next sync, then the grid's list running out, then one more visitor who may still see the old list. With the default schedule that is about 30 minutes at worst (one sync interval plus one lifetime), plus the wait for that next visitor, down from up to 4 hours. WP-Cron only runs when something triggers it, so a site whose sync runs late sees the longer end. One client site's production data showed syncs about every 30 minutes.

Each entry keeps the soft lifetime it was stored with. Trending grids cached before the update keep their 4-hour deadline once more, so the first quicker refresh can take up to 4 hours after the update.

## Not in scope

- **Views-sorted grids.** Decided on 2026-12-08: they keep 4 hours.
- **v3 Query Loops.** They use core's query cache, not Mai Engine's. Every sync already clears core's cache (see below), and the planned site-wide caching plugin is where v3 gets a cache like Mai Engine's.
- **Mai Tax Grid set to Trending.** Mai Engine's grid cache covers post queries only. Term grids use core's term query cache, which every sync already clears through term meta writes.
- **Stopping the sync from clearing core's query cache.** Considered and declined on 2026-12-08: not clearing it would let trending and most-viewed lists run stale.

## Sites this reaches

- **Mai Engine 2.41.0 and later:** trending grids refresh with the sync.
- **Mai Engine 2.40.0:** nothing changes, by the version check.
- **Mai Engine before 2.40.0:** no grid cache and no filter, so nothing changes.
- **Sites running only the copy Mai Publisher bundles:** nothing changes until Mai Publisher updates its bundled mai-analytics. Mai Publisher's releases are David's.

## Verify

- Unit tests in `tests/test-grid.php`, listed in the plan.
- The full suite, single site and `WP_MULTISITE=1`, as STATE.md describes.
- By hand on a local site running Mai Engine 2.41.0 or later with Redis: a trending grid picks up a raised `mai_trending` value once the interval has passed.

## Changelog

`* Changed: Mai Post Grids set to Trending now refresh after each sync instead of every 4 hours, with Mai Engine 2.41.0 or later.` under `## 1.4.2 (TBD)`. No version change in this work.
