# Changelog

## 1.4.5 (12/30/26)

* Changed: Updated the bot list from Matomo's device-detector.
* Fixed: On PHP older than 8.1 the plugin now turns itself off with a notice in the Dashboard, instead of taking the whole site down.

## 1.4.4 (12/11/26)

* Changed: When a sync is overdue, admin pages and view requests now start it in the background instead of running it themselves, so a long sync can't slow a page or stop partway.
* Fixed: A Mai Post or Term Grid switched to Trending after being saved with Order By "Views" now sorts by trending instead of all-time views.
* Fixed: Views counted while Jetpack Stats, Site Kit or Matomo was turned off or not set up are now synced once it's set up again, instead of being skipped.
* Fixed: Site Kit now counts a post's views at every address it has had, such as an old category path, the address without its trailing slash, or a slug with special characters.

## 1.4.3 (12/8/26)

* Changed: Removed the `wp mai-analytics update-bots` command. It could not run in a released copy. The bot list still updates with each release.
* Changed: Updated the bot list from Matomo's device-detector.
* Changed: [Developers] Installed copies now leave out the PHPStan config files, using the fleet exclusion list in `.gitattributes` and `.distignore`.

## 1.4.2 (12/8/26)

* Changed: Mai Post Grids set to Trending now refresh after each sync instead of every 4 hours, with Mai Engine 2.41.0 or later.

## 1.4.1 (12/7/26)

* Changed: [Developers] Updated mai-logger to 0.2.1.
* Changed: [Developers] Plugin updates and Composer installs now leave out the test, build and agent files, using the fleet exclusion list in `.gitattributes` and `.distignore`.

## 1.4.0 (12/7/26)

* Added: A health check that fails while a views table from an older version is still waiting to be moved.
* Added: A health check, "Items waiting for the provider", that warns while pages are waiting for their provider counts and fails when that list can't be read.
* Added: The dashboard says so when its filters can't load, instead of leaving the dropdowns empty.
* Added: [Developers] `Plugin::deactivate()` is public, so a plugin that bundles this one can clear its scheduled tasks from its own deactivation hook.
* Changed: Updated the plugin updater to version 6.0.
* Changed: Views of an author archive for someone with no published posts are no longer counted, and their count is no longer public, so the counts can't be used to find which user IDs exist.
* Changed: Which posts, terms and archives are counted now follows WordPress's own "publicly viewable" rule, which only differs from before for post types, taxonomies or statuses registered with unusual settings. Attachment pages are still not counted.
* Changed: The plugin header now says it needs WordPress 6.1.
* Changed: The dashboard's term and author filters take up to 100 picks.
* Changed: A failed attempt to create or move the views table is tried again at most once an hour, instead of on every page load.
* Changed: [Developers] REST errors now carry a mai_analytics_* code and data.status. View errors keep "success": false and admin errors keep "message".
* Changed: [Developers] Four error statuses changed: Sync Now answers 501 for a setup problem and 502 for a provider failure (was 500), Warm answers 501 mai_analytics_provider_required in self-hosted mode (was 400) and 502 for a provider failure (was 500), and a view that fails to save answers 503 with Retry-After (was 200).
* Changed: [Developers] Core's argument errors answer 400 mai_analytics_invalid_request, after the permission check, so a signed-out request still gets 401.
* Changed: [Developers] ID lists (trending terms, the dashboard's term and author filters) take at most 100 IDs.
* Changed: [Developers] The dashboard search takes page and per_page and sends X-WP-Total and X-WP-TotalPages.
* Changed: [Developers] Warm refuses a negative cursor, total_updated or total_iterated with 400 instead of turning it positive.
* Changed: [Developers] A database failure while checking an author, reading trending, or reading any dashboard table, filter or search answers 503 instead of a 404, an empty list or zeros.
* Changed: [Developers] Sync Now answers 429 mai_analytics_busy when a sync is already running and 503 when it could not read the views, instead of saying the sync is complete. `wp mai-analytics sync` and `wp mai-analytics seed` exit 1 whenever the sync did not run.
* Changed: [Developers] Trending with a taxonomy that is unknown or not publicly viewable answers an empty list.
* Changed: [Developers] The sync adds to view counts in one database update and then fires `updated_{type}_meta` as core does.
* Fixed: View counts for drafts, private posts and other hidden items could be read by anyone. They now answer 404, and trending no longer lists them.
* Fixed: A failed database read during a sync could replace an item's lifetime view count with only the views since the last sync, or set its total to zero.
* Fixed: A view that failed to save was reported as saved.
* Fixed: A sync that could not read new views skipped them, in both modes. They are now counted on the next run.
* Fixed: A failed trending read during a sync cleared trending counts.
* Fixed: In provider mode, a view of one post type archive kept every other archive from syncing until the next run.
* Fixed: A provider sync could count an app view twice when it was saved during a long run, and lost the app views of pages it had not reached when it stopped early.
* Fixed: A provider sync that stopped early, or whose provider failed for a batch, left those pages without their provider counts until each was viewed again. They are now listed, and the next sync fetches them. Their queued rows also stayed in the views table for good, and are now removed after the retention period.
* Fixed: The provider sync's catchup event failed with a fatal error each time it fired, so a sync that stopped early was not continued until the next scheduled sync.
* Fixed: Activating the plugin didn't schedule the sync until a later admin page load, and didn't schedule the daily trending cleanup.
* Fixed: Moving views from an old table could drop that table after a failed copy, and the move failed on WordPress 6.1.
* Fixed: A failed change to the views table during an update was reported as success, and the database version was recorded anyway.
* Fixed: `wp mai-analytics health` exited 0 when a check failed, and `--fix` said the cron was rescheduled even when it wasn't.
* Fixed: Deactivating left three scheduled tasks behind, and uninstalling left two.
* Fixed: Uninstalling could delete another plugin's options or transients whose names only looked like this plugin's.
* Fixed: The first page load after activation could print a "translation loading triggered too early" notice.

## 1.3.7 (10/3/26)

* Changed: [Developers] Updated mai-logger to 0.2.0. When several plugins bundle it, the newest copy now loads, whichever plugin WordPress loads first. It loads through mai-package-loader 0.1.0, now bundled too.

## 1.3.6 (9/14/26)

* Added: The dashboard address now follows the tab, sort, page, filters and search, so a bookmarked or shared link opens the same view.
* Changed: The cards now sit under the Posts, Terms, Authors and Archives tabs and total whatever the table lists. Changing a filter, the search or the tab updates them, and the trending card is named for the tab, like "Trending Posts".
* Changed: The Posts tab shows posts published in the last 30 days by default. The choices are 7, 14, 30, 60 and 90 days, 1 year, All time or Custom, and the dropdown reads "Published: 30 days" so it's clear it filters by publish date.
* Changed: The last sync time moved from the cards to a line above the tabs.
* Changed: Every filter, the search field and the per-page dropdown now share one style and height. Dropdowns always show their arrow, and ones you can empty show a × beside it.
* Changed: Terms and Authors stay one line tall and show a count like "+2" for picks that don't fit. The open list has a checkbox for each option, so every pick can be seen and unticked.
* Changed: The term and author dropdowns say "Loading…" while they fetch and "No matches" when nothing is found.
* Changed: [Developers] Updated Tom Select to 2.6.2.
* Changed: [Developers] Removed the `/admin/summary` REST endpoint. Card totals now come back as `totals` on each `/admin/top/*` response.
* Fixed: The publish date filter could be off by several hours, because it compared the site's time zone against the database server's clock.
* Fixed: The filters and cards jumped around while the page loaded.
* Fixed: Changing filters quickly could leave the table showing results for an older filter.
* Fixed: The dashboard could throw a JavaScript error the first time app traffic appeared.
* Fixed: An empty result showed a stray table border and said "No data yet" even when the filters were the reason.
* Fixed: Search on the Archives tab did nothing.
* Fixed: The Archives tab could crash if its stored view counts were corrupted.
* Fixed: The Views and Trending column headings had no padding.

## 1.3.5 (9/3/26)

* Added: A "Copy from Mai Publisher" button on the settings page fills the Matomo URL, Site ID and Auth Token from Mai Publisher's Matomo Tracking config. It fills the fields only, so you can check the values before saving, and it appears only when copying would actually change something.
* Fixed: Matomo could not be selected as the view tracking source. The dropdown option was disabled until the Matomo credentials were filled in, but those fields only appeared once Matomo was selected, so there was no way to configure it. Unconfigured providers can now be selected and are labelled "(not configured)".
* Fixed: The one-time settings pull from Mai Publisher missed Matomo credentials on most sites and could wipe existing settings. It read Mai Publisher's stored option directly, so values supplied by a constant or filter were invisible to it, it ran before Mai Publisher had loaded, and it replaced the whole settings array rather than filling in the gaps. It now runs once Mai Publisher is available and only fills in settings that are missing.
* Fixed: Provider Status reported on the saved provider rather than the one selected in the dropdown, so choosing Matomo showed "Select a provider to see its status". Each provider now has its own status, matching whatever is selected, and says when the selection has not been saved yet.
* Fixed: A provider sync error was shown against whichever provider you were looking at, so a Matomo failure could appear under Google Analytics. Errors now appear only on the provider actually doing the syncing.
* Fixed: The Analytics item in the admin menu did not highlight while you were on its page.
* Changed: Declared a minimum PHP version of 8.1.

## 1.3.4 (8/26/26)

* Changed: [Developers] Updated mai-logger to 0.1.2.
* Changed: [Developers] Updated plugin-update-checker to 5.7.
* Changed: [Developers] The deployable-guard pre-commit hook now installs via a named `install-git-hooks` composer script, so it can also be run on its own. Dev tooling only.
* Changed: [Developers] `vendor/composer/installed.php` is no longer tracked. It rebuilds itself every time Composer runs, which left the working tree dirty after every commit. Nothing loads it.
* Fixed: Trending counts could go wrong while an analytics provider was down. Posts, terms and users got inflated on every failed sync; post type archives got wiped to zero. Trending is now left alone until real data comes back. All-time views were never affected, and bad values correct themselves on the next successful sync.

## 1.3.3 (7/21/26)

* Added: The Site Health report now lists availability for every registered analytics provider, not just the selected one — with the specific reason when a provider is unavailable (Site Kit not installed, too old, or GA4 not connected). An unavailable provider is disabled in the settings dropdown and so could never be selected, which meant there was previously no way to find out why. These entries are informational, not pass/fail.
* Fixed: Jetpack view syncing could overwrite real view counts with zero. If Jetpack Stats failed for a single post, that post was skipped and the rest of the batch was returned as if complete — and every skipped post then had its stored count replaced with `0` and stamped as freshly synced. A failed fetch now abandons the whole batch so existing counts are preserved, matching the other providers.
* Fixed: Objects with genuinely zero views are no longer treated as a provider outage. A batch where nothing had views was indistinguishable from a failed request, so those objects were never stamped as synced and were re-fetched on every sync and warm pass indefinitely, and a resolved provider error could never clear.
* Fixed: Google Analytics (via Site Kit) view syncing failed on every cron run, reporting "Site Kit can't access the relevant data from Analytics because you haven't granted all permissions requested during setup" even on correctly connected sites. Site Kit binds its Google credentials to whichever user is current early in the WordPress load, and under cron that is nobody — so switching users at request time, as this plugin did, never reached it. The GA4 client is now built bound to the Site Kit module owner directly, the way Site Kit's own background jobs work, so syncing no longer depends on who is logged in. Affected sites saw web view counts refresh only when the connected Google account's user triggered a sync from wp-admin; counts were preserved, not lost, and resume updating on the next sync.
* Fixed: The all-time window for Google Analytics (via Site Kit) returned only the last 28 days. Requests omitted the date range to mean "all data", but Site Kit silently rewrites a missing range to the last 28 days, so `mai_views` held a rolling 28-day count that never accumulated and could decrease. The all-time window now starts at the GA4 property's creation date, falling back to 2019-01-01 when Site Kit has not yet recorded one. Totals will jump upward on the first sync after upgrading as the true all-time figure replaces the 28-day one.
* Changed: [Developers] The Site Kit module owner is now resolved from the Analytics module's own `ownerID` setting — the value Site Kit itself uses — before falling back to `googlesitekit_owner_id` and the legacy `googlesitekit_first_admin` option. Sites where module ownership was transferred could previously resolve to a stale user.
* Changed: [Developers] The Site Kit provider reports itself unavailable, with an explanatory reason, when the Site Kit internals it depends on are missing — so a future Site Kit release degrades to paused syncing with preserved stats rather than a fatal error.
* Changed: [Developers] A Site Kit report response in an unrecognized shape is now reported as a sync error instead of being read as "no views". Previously an upstream contract change would have stopped syncing indefinitely while the admin still showed a healthy provider and no error was logged anywhere.
* Changed: [Developers] Provider sync errors now name the window and date range that failed, and a failed window stops the remaining requests in that batch rather than spending further API calls on a result already committed to failure.

## 1.3.2 (7/8/26)

* Changed: [Developers] Added a `.gitattributes` with `export-ignore` rules so dev-only paths (`tests/`, `docs/`, `.github/`, `bin/`, `phpunit.xml.dist`) are stripped from the Composer dist archive. When mai-analytics is bundled as a dependency in another plugin, its `vendor/` copy no longer carries test/CI/planning cruft to production. No change to this plugin's own standalone deploy.

## 1.3.1 (7/8/26)

* Changed: [Developers] Swapped the `deployable-guard` dev dependency (and its CI check) from the `maithemewp` org to `bizbudding/deployable-guard`, its canonical home. Dev-tooling only — nothing shipped to sites changes.

## 1.3.0 (7/7/26)

* Fixed: Warm Stats no longer silently drops objects on sites that use plain permalinks. Every object's permalink resolved to the same path (`/`), so a warm batch kept only the last object and skipped the rest; object paths now preserve their query string so each object stays distinct. Sites using pretty permalinks were unaffected.
* Fixed: Removed a leftover, unused author-list query from the dashboard `/admin/filters` endpoint — the author filter is populated via the ajax search, so that query ran on every dashboard load for nothing.
* Changed: Generic non-browser HTTP clients (curl, wget, python-requests, and similar CLI/scraper tools) are now excluded from view tracking as bots, alongside the auto-generated Matomo crawler list. Real page views from these tools were previously counted.
* Changed: [Developers] View-count meta writes (`mai_views` / `mai_views_web` / `mai_views_app` / `mai_views_synced_at`) now route through the `Stats` store, so all view-meta logic lives in one tested place. Behavior-preserving — stored counts are unchanged.
* Changed: [Developers] Provider sync now logs (error level) any buffered object whose URL cannot be resolved during a sync, instead of silently skipping it.
* Changed: [Developers] Re-vendored mai-logger 0.1.1 (CLI-safe autoload so the bundled logger no longer aborts PHPUnit on a clean checkout or in CI).

## 1.2.0 (7/6/26)

* Fixed: `mai_trending` meta no longer stores a `0` for objects that are not currently trending — a computed `0` now deletes the row instead. Writing zeros and never pruning them let `mai_trending` grow unbounded (on one site to ~141k rows, 95% of them zeros), turning the `ORDER BY meta_value+0 DESC` trending sort into a full-keyspace filesort that overloaded MySQL. Both sync engines (self-hosted `Sync::sync()` and provider `ProviderSync` batch + warm) now route trending writes through the new store, so a zero is never persisted. View counts (`mai_views` / `mai_views_web` / `mai_views_app`) are unchanged.
* Added: `Mai\Analytics\Stats` store that owns the `mai_trending` lifecycle — writes (with `0 => delete`) and pruning.
* Added: Daily trending prune that deletes stale and zero `mai_trending` rows so the index stays bounded. Provider mode decays rows whose `mai_views_synced_at` predates the trending window, gated on there being no unresolved provider error on file so an outage can never wipe trending; self-hosted mode decays rows absent from the current buffer window, gated on the buffer being live. Bounded per wp-cron request and reschedules a one-off continuation for large backlogs.
* Added: `wp mai-analytics prune-trending [--dry-run]` CLI command to prune stale/zero trending on demand (drains fully in one run).
* Added: An immediate, out-of-band trending prune scheduled on plugin version change (new `Upgrade` class), so existing meta bloat is cleaned up automatically on first load of new code — no manual step per site.
* Added: `Sync::delete_meta()` low-level helper for post/term/user meta deletion, mirroring `update_meta` / `get_meta`.
* Added: [Developers] Filters `mai_analytics_prune_batch_size` (rows per pass, default 5000), `mai_analytics_prune_max_batches` (delete passes per cron request before rescheduling, default 5), `mai_analytics_prune_schedule` (prune cron recurrence, default `daily`), and `mai_analytics_prune_anomaly_fraction` (share of the trending index a single stale-prune may remove before logging a warning tripwire, default 0.9).

## 1.1.6 (5/6/26)

* Added: ElasticPress integration — when EP 5.0+ is active, allowlists `mai_views`, `mai_views_web`, `mai_views_app`, and `mai_trending` post meta via `ep_prepare_meta_allowed_keys` so view/trending ordering keeps working on EP-integrated queries (e.g., when used alongside `mai-elasticpress`, which sets `ep_integrate => true` on Mai Post Grid queries). Run a full ElasticPress sync after upgrading. Term and user meta are not affected — EP indexes their public meta automatically.
* Added: Health check surfacing whether `mai_views` / `mai_trending` are present in EP's allowlist (only shown when ElasticPress is active).

## 1.1.5 (5/4/26)

* Added: Nest the admin page under Mai Ads when Mai Publisher is active. Falls back to Mai Theme (Mai Engine) and then to Settings.
* Added: Cross-link to Mai Publisher's Matomo Tracking section from the Matomo settings, only visible when Mai Publisher is active.
* Added: Warning notice when Mai Publisher and Mai Analytics are both configured for Matomo with mismatched URL, Site ID, or Token.
* Added: [Developers] `Settings::detect_publisher_matomo_mismatch()` returns the list of mismatched Matomo field keys between Mai Publisher and Mai Analytics, or empty when in sync.
* Added: [Developers] `Settings::get_reporting_snapshot()` returns a normalized array of analytics settings for external reporting consumers (e.g. Mai Publisher's `/v1/seller` REST endpoint).
* Changed: Switched hardcoded `admin.php?page=mai-analytics` URLs to `menu_page_url()` so links remain correct regardless of which parent menu the page is nested under.
* Fixed: `admin-dashboard.js` no longer throws "Cannot read properties of null (reading 'getAttribute')" on the Settings tab. The script now early-returns when the dashboard's required select isn't present.

## 1.1.4 (5/1/26)

* Added: Idempotent Warm Stats — objects synced within the last hour are skipped by default; check "Force re-warm even if recently checked" next to the Warm Stats button or pass `--force` to override.
* Added: `mai_views_synced_at` per-object timestamp on posts, terms, and authors; archive timestamps live in the new `mai_analytics_post_type_views_synced_at` option.
* Added: `mai_analytics_warm_skip_threshold` filter (default 1 hour; set to `0` to disable the skip entirely).
* Added: `force` boolean on the warm REST endpoint and `wp mai-analytics warm --force` flag for one-off bypass from the CLI.
* Added: Circuit breaker — `ProviderSync::sync()` and warm short-circuit when the provider failed within `mai_analytics_provider_error_backoff` seconds (default 5 minutes; `0` disables).
* Added: Per-batch breaker check inside the `sync()` foreach loop — a single sync run during an outage now hits the provider once instead of once per batch.
* Added: Auto-recovery — when the breaker fires, the catchup is rescheduled for shortly after the backoff window expires, so resume happens in minutes instead of waiting for the next 15-minute cron tick.
* Added: `wp mai-analytics sync --force` flag to bypass the breaker for operator investigation.
* Added: Settings UI field for `matomo_bulk_chunk` next to the other Matomo credentials.
* Added: Dismissible admin notice surfacing the most recent provider error with a relative-age label (e.g. "12 minutes ago").
* Added: `has_app` flag on `/admin/summary` REST so dashboards on app-less sites can drop the redundant Web/App columns.
* Added: [Developers] `Sync::set_provider_error()`, `Sync::clear_provider_error()`, `Sync::is_provider_error_fresh()`, and `Sync::seconds_until_provider_error_clear()` static helpers — single owner of provider error state shape.
* Added: [Developers] `ProviderSync::sync( bool $force = false )` parameter and `ProviderSync::CATCHUP_HOOK` public constant.
* Added: [Developers] phpunit coverage for skip-recent, force bypass, breaker (top-level + per-batch), option durability across cache flush, and provider-failure-no-mark.
* Changed: Matomo all-time window switched from `period=week, date=last260` to `period=year, date=last5` — ~50× less Matomo memory per bulk request, removes the HTTP 500 "Allowed memory size exhausted" failure mode on high-traffic sites. First sync after upgrade corrects `mai_views_web` upward by ~10–15% on high-traffic URLs (yearly is more accurate than the weekly sum, which loses ~13% to year-boundary rollup drift).
* Changed: Default Matomo bulk chunk raised from 5 to 10.
* Changed: Move `mai_analytics_provider_error` from a transient with 1-hour TTL to a regular option (autoload off) so error state survives `wp transient delete-all`, cache flushes, and plugin activations — persists until naturally cleared by a successful sync.
* Changed: Floor lifetime total at the current trending value when writing `mai_views`, so `total >= trending` holds across syncs (applies to ProviderSync and self-hosted Sync).
* Changed: Hide Web and App dashboard columns on app-less sites; sites with any app traffic still see the breakdown.
* Changed: [Performance] Skip-recent filter for warm runs at the SQL level via `LEFT JOIN` so excluded rows never reach PHP — avoids 24K-row loads on sites with mostly-fresh data.
* Changed: `wp mai-analytics sync` emits `WP_CLI::warning` (exit code 0 preserved) instead of misleading "Sync complete" output when the breaker bails — keeps monitoring wrappers green.
* Changed: Centralized catchup scheduling so both call sites dedupe via `wp_next_scheduled` against `ProviderSync::CATCHUP_HOOK`.
* Changed: [Developers] `mai_analytics_provider_error` payload stores `{message, time}` JSON.
* Fixed: Provider failures during warm no longer silently advance `mai_views_synced_at` — failed objects correctly retry on the next warm rather than being hidden by the skip-recent filter.
* Fixed: Catchup chain on the second tick during a provider outage — the top-level breaker now schedules a post-window catchup, so recovery happens in ~6 minutes instead of waiting up to ~14 minutes for the next cron tick.
* Fixed: Mid-run catchup scheduling is now guarded by `wp_next_scheduled` — prevents stacked catchup events under rapid back-to-back syncs.
* Fixed: Breaker bailing inside `sync()` no longer updates `mai_analytics_provider_last_sync` — otherwise the next cron tick would see "fresh sync" and skip the buffer rebuild even after the provider recovers.

## 1.1.3

* Fixed: External-provider sync was a silent no-op since 1.1.0. `ProviderSync::sync()` overwrote `mai_analytics_provider_last_sync` at the top of the run and re-read it as the buffer-boundary cutoff, so `Database::get_distinct_objects_since()` always queried for `viewed_at > now` and found zero rows — `mai_views_web` and `mai_trending` never updated for any object on Matomo/GA/Jetpack-backed sites. Capture the previous timestamp into a local before overwriting, mirroring self-hosted `Sync::sync()`.
* Fixed: `Cron::ensure_healthy()` and `Cron::maybe_fallback_sync()` read `mai_analytics_synced` unconditionally — that option is only written by self-hosted `Sync`, so external-provider sites had a permanently-stale staleness check that hammered the fallback sync on every beacon. Both helpers now branch on `data_source` and read the option each sync path actually updates.
* Fixed: `wp mai-analytics sync` reporting "Last sync: never" in external-provider mode for the same reason — the CLI now branches on data source.
* Fixed: Sync boundary race window in both `ProviderSync::sync()` and self-hosted `Sync::sync()` — both wrote `time()` to the last-sync option at start AND finish, so buffer rows inserted during the run fell behind the next sync's boundary and were stranded permanently. Capture `$started_at` once at the top and write that same value at finish.

## 1.1.2

* Fixed: Posts-tab Author filter populates from authors of viewed posts (not from `mai_views` in `usermeta`) — was empty on most sites because author archives are rarely linked, often disabled by SEO plugins, and excluded from tracking when the visitor has `edit_posts`.
* Changed: Author filter is now a Tom Select multi with ajax search via `/admin/search?type=author` so big multi-author sites can pick any combination of authors without scrolling a 100+ option dropdown.
* Changed: Gate Post Type and Taxonomy filter dropdowns on "has views > 0" so dashboards never offer filters that would return empty tables.
* Added: [Performance] 5-minute transient cache for the `get_filters` payload — filter membership changes far slower than the underlying view counts.
* Added: `?subtab=posts|terms|authors|archives` URL parameter for deep-linkable dashboard sub-tabs; the active sub-tab ships with a real `href` and is server-rendered with the correct active class.
* Fixed: Active-tab class swap is scoped to `.mai-analytics-tabs` so clicking a sub-tab no longer strips the active state from the top-level Dashboard tab.
* Changed: Dropped the dashboard's top-10 horizontal bar chart and its Chart.js dependency — it duplicated the precise sortable table directly below it without surfacing anything new (~100 lines of code + CDN script removed).
* Changed: Dropped the "Filtered by:" tag row — duplicated the dropdowns themselves and toggling its `display:none` on every filter change caused visible CLS as the table jumped up and down.
* Changed: Convert every filter dropdown to Tom Select for visual uniformity (post type, taxonomy, term, author, publish dates) and rework the filter row as a CSS grid (`repeat(auto-fit, minmax(180px, 1fr))`) so cells share width, fill row height, and wrap naturally.
* Changed: Disable search input on static Tom Selects (`controlInput: null`); placeholder restored via a `data-placeholder` ::before so the empty state still reads "All Post Types" / "All Taxonomies" / "All Publish Dates."
* Fixed: Hide the Tom Select chevron when an item is selected so the clear-button × no longer overlaps it.
* Changed: Nest the Custom Days input inside the Publish Dates grid cell so it shares space instead of consuming a full column.
* Changed: [Developers] Extract the Publish Dates filter into a `PublishedDaysFilter` class with `getValue()` / `clear()` API — replaces two top-level functions, an inline listener, and a module-level integer.
* Changed: Switch the dashboard filter markup to BEM (`.mai-analytics-filters__field`, `--posts` / `--terms` modifiers, `__custom-days`, `__published`) so visibility logic reads the active-tab modifier directly.

## 1.1.1

* Fixed: Validate that Site Kit's `googlesitekit_owner_id` resolves to a real user before `wp_set_current_user()` — stale-owner sites now surface "Site Kit owner user (ID N) does not exist" with remediation guidance instead of a confusing `rest_forbidden`.
* Fixed: `SiteKit::get_unavailable_reason()` now returns an empty string when the provider is available (was falling through to the "GA4 not connected" string).
* Added: `--chunk=N` flag on `wp mai-analytics warm` so one-off CLI runs can scale the Matomo bulk chunk without registering a `mai_analytics_matomo_bulk_chunk` filter in a mu-plugin.
* Changed: Distinguish `iterated` from `updated` in warm progress — admin Warm Stats button and CLI verbose output show "N updated of M" when a batch's provider call fails and meta is preserved.
* Changed: [Developers] Replace in-tree `error_log()` calls in all three providers with the shared `maithemewp/mai-logger` Composer package — gains Ray and WP-CLI routing for free; new `mai_analytics_logger()` helper is the public entry point.
* Fixed: Decode HTML entities when capturing Matomo HTTP error response snippets so transient and debug-log output read as `›` and `«` instead of raw `&rsaquo;` / `&laquo;`.
* Changed: Refine the Warm Stats button hint copy so "leave this window open" reads as a parenthetical aside, not a peer status item.

## 1.1.0

* Fixed: Matomo provider returning empty data so `mai_views` and `mai_trending` write real counts instead of `0` on Matomo-backed sites — provider now expands paths to full URLs via `home_url()` (with `rawurldecode()` for Unicode-dash slug safety) and uses `period=day` / `period=week` against pre-built archives instead of `period=range`.
* Added: `mai_analytics_views_years` filter (default `5`) for the Matomo all-time window; migrates the matching value from the `mai_publisher` option.
* Changed: [Developers] Refactor `WebViewProvider::get_views()` to take an array of named windows and return per-window per-path counts — collapses ProviderSync's two calls per batch into one bulk request (Matomo `API.getBulkRequest`, SiteKit per-window loop with single user-switch, Jetpack window loop over the cached per-post dataset).
* Added: `mai_analytics_matomo_bulk_chunk` filter (default `5`) — Matomo provider chunks bulk requests by path count to stay under `API_bulk_request_limit` and per-request memory budgets.
* Added: Cursor-based admin Warm Stats button — processes one batch per request via `ProviderSync::warm_batch()`, so large-site warms no longer hit Cloudflare's 524 timeout. Polls the new endpoint, shows per-batch progress, registers a `beforeunload` warning while running, and processes most-recent posts and terms first.
* Changed: Matomo provider enforces the math invariant `all_time >= trending` per path before returning — works around the current-incomplete-week gap in Matomo's weekly archives.
* Changed: Matomo failures populate the `mai_analytics_provider_error` transient and surface response-body snippets in error messages, matching SiteKit and Jetpack's existing error-surfacing contract. See #5.

## 1.0.4

* Fixed: Skip provider-unavailable admin notice when view tracking is set to disabled.

## 1.0.3

* Fixed: Bail gracefully when installed alongside old Mai Publisher versions that still have the built-in `Mai_Publisher_Views` class — shows an admin notice prompting the user to update Mai Publisher or deactivate Mai Analytics. Prevents double-tracking.

## 1.0.2

* Changed: Standalone installs now override Mai Publisher's bundled copy. Composer's `files` autoload no longer auto-runs `mai-analytics.php`; the standalone plugin prepends its Composer `ClassLoader` so `Mai\Analytics\*` resolves to its `src/` even when Mai Publisher's autoloader ran first. Mai Publisher loads the bundled bootstrap only if no standalone is active.

## 1.0.1

* Fixed: `Last sync recent` health check reporting stale on external-provider sites — now reads `mai_analytics_provider_last_sync` for Matomo/GA/Jetpack and `mai_analytics_synced` for self-hosted, matching the option each sync path actually writes to.

## 1.0.0

* Added: Initial release as Mai Analytics. View tracking extracted from Mai Publisher and expanded with self-hosted tracking, Google Analytics (via Site Kit), Matomo, and Jetpack Stats support.
