# Site Kit counts a post's views at every address it has had

- Date: 2026-12-10
- Status: built (2026-12-11, merged into develop)
- Decided by: Mike, 2026-12-10: match Site Kit views by slug instead of exact URL, hold the full warm on the affected site until it ships, and keep the per-batch requests. Agreed 2026-12-11, with an independent review of the plan.
- Code read: mai-analytics `develop` at 3da3b7f, Site Kit 1.186.0, WordPress 7.1.

## The problem

GA4 records the address a page loaded at, and it never merges or rewrites addresses. A post's views end up split across every address it has had:

- **Old category paths.** With `%category%` in the permalink, a post moved to another category, or given a second one, gets a new address. The old one keeps its views. Both sampled old addresses redirect (301) to the current post.
- **Trailing slash.** The same address with and without it.
- **Special characters.** `get_permalink()` returns the slug percent-encoded (`%e2%80%91`), while GA4 stores the decoded character.

The Site Kit provider asks GA4 for one exact address per object: an in-list filter of the current paths (`src/Providers/SiteKit.php:243`). It misses every other address, and it misses all of a post whose slug has an encoded character.

Measured on a production site with 19,821 posts, GA4 all-time since 2023-06-30:

- **What the plugin reads today:** 1,109,444 views.
- **Current address decoded, with and without the trailing slash:** 1,671,281.
- **Every address the rule below accepts:** 6,089,397.
- **Posts stored at 0** that have views at another address: 1,287.

The largest single gaps are old category addresses: one post has 76,679 views at its old address and 455 at its current one, another 43,265 at an old address.

## Who it affects

Site Kit sites only, two in production today, both with `/%category%/%postname%/`. Matomo is unchanged here: it looks up one exact URL at a time, so the same rule comes with the plugin day pull, a separate spec. Jetpack counts by post ID (`src/Providers/Jetpack.php:129`) and isn't affected.

## The rule

An address counts toward a post when both are true:

1. Its last path segment, decoded, equals the post's slug, decoded.
2. Read with the site's own permalink rules, the address gives that slug as that post type. Read it the way `url_to_postid()` does (`wp-includes/rewrite.php:597-645`), including the verbose page-rule check (`rewrite.php:611-623`), which is on for both production sites because their structure starts with `%category%` (`class-wp-rewrite.php:1941`). An address that reads as a page, a tag, a category, an author or another post type never counts.

"As that post type" means:

- **Posts:** `name` is the slug, and `post_type` is absent or `post`. Posts have no query var of their own (`wp-includes/post.php:38`).
- **A custom type:** its `query_var` is the slug, or `post_type` is the type and `name` is the slug. A type registered with `query_var => false` reads as `post_type=<type>&name=<slug>` (`class-wp-post-type.php:722`).
- Don't copy `url_to_postid()`'s step that moves a custom type's query var into `name` (`rewrite.php:641-644`) without checking the type, or a custom type's address would count toward a post with the same slug.

**An address outside the site's home path never counts.** On a site in a subdirectory, such as a subdirectory multisite where `/site2/` and `/site3/` share one GA4 property, Site Kit's host filter checks the host only (`RequestHelpers.php:346`). Core's strip leaves an address that doesn't start with the home path untouched and reads it anyway (`rewrite.php:575-583`), so `/site3/news/hello` would read as a post on site2. The reader returns nothing for it instead.

Compare slugs without regard to case. Site Kit never sets `caseSensitive`, so GA4 matches either case, and the database finds a post by slug the same way under the default collation.

This matches how WordPress itself treats an address it can't serve: it reads the `name` query var from the address and looks the post up by slug (`redirect_guess_404_permalink()`, `wp-includes/canonical.php:961-979`). Both sampled old addresses return 301 to the current post. That guess matches slugs loosely (`post_name LIKE 'slug%'`) unless a site turns on strict guessing. The rule here is always exact.

Measured on the same site: of 6,089,475 views at addresses whose last segment matches a post's slug, the rule keeps 6,089,397. The 78 it drops are root-level addresses that read as pages, and two tag pages.

## Which objects get the rule

- **Non-hierarchical post types** (posts, and custom types like them): the rule. WordPress keeps their slugs unique within the post type. The measured site has no shared slugs across 19,821 posts.
- **Everything else** (pages and other hierarchical types, terms, authors, post type archives): exact matching on the current path, its decoded form, and each of those with and without the trailing slash. Their slugs can repeat, like `/about` and `/services/about`, so the rule can't tell them apart.
- **The front page (`/`) and paths with a query string:** the exact current path only, as today.
- **A post whose slug is all digits,** like `2` or `1917`: exact matching. ENDS_WITH `/2` would pull every paginated address on the site into the report. The rule would reject them all, but at a cost in rows, tokens and reads.

The `WebViewProvider` interface stays as it is, since it is released and ProviderSync passes paths only. The provider tells the kinds apart itself: `url_to_postid( home_url( $path ) )` on each requested path. A nonzero result whose post type is non-hierarchical gets the rule, **but only when the requested path itself passes both tests.** Anything else gets exact matching. That guard means no post ever counts less than it does today: a custom-permalink plugin can make `url_to_postid()` resolve a path the rewrite rules don't produce (its `url_to_postid` filter, `rewrite.php:500`), and in a structure like `/%postname%/%post_id%/` the slug isn't the last segment. Both fall back to exact matching.

Attachments never reach the provider. The Tracker and the REST API skip them (`src/Tracker.php:86`, `src/RestApi.php:557`), and the warm only takes published posts.

## The requests

Still one report per window per batch of 50, as today, now split by kind:

- **Rule posts:** `pagePath` ENDS_WITH, OR'd over `/<slug>` and `/<slug>/` for each post. Use the decoded slug, and add the raw form too when it differs. Pass it keyed, `'pagePath' => [ 'filterType' => 'stringFilter', 'matchType' => 'ENDS_WITH', 'value' => [ ...parts ] ]`, because a plain list becomes an in-list filter (`Analytics_4/Report/RequestHelpers.php:378-406`). Site Kit turns the value array into an OR group (`Filters/String_Filter.php:50-66`) and ANDs it with its own host-name filter (`RequestHelpers.php:344-346`). It takes one filter per dimension, which is why the two kinds can't share a request. String and in-list filters are both `@since 1.106.0` in Site Kit, so this needs no newer Site Kit than today's request.
- **Exact objects:** today's in-list request, with the extra forms above.
- A batch with only one kind sends only that request. When a batch sends both, both must succeed (see Failure).
- **If GA4 refuses the group size** (see Feasibility): split the rule posts across several ENDS_WITH requests per window. Every one must succeed. The batch size stays 50, so exact batches and sync run times don't change.
- **Empty rows off:** send `keepEmptyRows => false` on both requests. Site Kit sends `true` unless told otherwise (`RequestHelpers.php:67`), and zero rows would count toward the limit.
- **Limit:** set both requests' limit to GA4's maximum, 250,000. Today's `count( $paths )` (`SiteKit.php:250`) is too low even for the exact request: Site Kit never sets case sensitivity on the in-list filter either (`Filters/In_List_Filter.php:38`), so GA4 can return `/about/`, `/About/` and `/ABOUT/` as separate rows for one form. GA4 charges for rows returned, not for the limit. Site Kit passes it straight through (`Report/Request.php:44-46`) and can't page, since it never sends an offset. If either response's row count is higher than the rows returned, fail the call. Never undercount. A pagePath report comes back as the raw response (`Report/Response.php:41-50`), so `getRowCount()` is there, and the array shape has `rowCount`.

## Summing

Per object and window, add up every address that counts. One address counts toward one object at most. The returned map stays keyed by the requested paths, because ProviderSync reads `$web_views[ $path ]` (`src/ProviderSync.php:527`).

If two requested posts in one batch share a decoded slug (different post types), the query var in the rule tells them apart. Check that when sorting: if either post's own path also reads as the other's type, both fall back to exact matching. Core's rules can't produce that case, but a plugin's could.

## Failure

Unchanged. Any request that fails makes the whole call return null, with the error stored with window context (`SiteKit.php:278-313`), so ProviderSync keeps the stored counts. Sorting the paths and finding each address's owner run inside the same `try`, so an error there (a plugin's rewrite rule giving an array query var, say) is stored like a failed request instead of ending the cron run with a fatal error.

## Cost

- **Today's request:** about 0.7 s and 1 token (trending) or 7 to 8 tokens (all-time) per batch of 50. Doubling the address list changed neither. The site syncs about 4,000 posts a day, roughly 720 tokens against 200,000 a day and 40,000 an hour.
- **The ENDS_WITH request:** about 0.7 s and 11 tokens (all-time) or 1 token (trending) per batch of 50. See Feasibility.
- **Reading addresses with the permalink rules:** 41,309 addresses took 16 s, about 0.4 ms each, so about 60 ms for a batch's 150 or so addresses.

## Feasibility

Measured on the production site on 2026-12-11, posts published before June 2024, one ENDS_WITH request with both forms per post:

- **50 posts, 100 parts:** trending 0.6 s, 20 rows, 1 token. All-time 0.7 s, 134 rows, 11 tokens.
- **100 posts, 200 parts:** trending 0.6 s, 40 rows, 1 token. All-time 0.8 s, 271 rows, 15 tokens.
- **200 posts, 400 parts:** trending 0.6 s, 79 rows, 1 token. All-time 0.9 s, 562 rows, 26 tokens.

GA4 accepted every size, so a batch of 50 needs one ENDS_WITH request per window. The split in "The requests" isn't built: a batch sends at most 200 parts (50 posts, four forms each), half of what GA4 took. A batch costs about 12 tokens, against 8 to 9 today.

The warm needs no pacing. The CLI warm checks the circuit breaker once, before it starts (`src/ProviderSync.php:936`), and then runs every batch (`:869-878`), so the hourly limit matters. About 400 batches for 19,821 posts is about 4,800 tokens, well under 40,000 an hour. The other Site Kit site has about 129,000 posts, so about 31,000 tokens if its cost per batch is the same. That's still under the hourly limit, but closer. Daily syncs on the measured site come to about 1,000 tokens a day.

## What changes for people

- Totals on both Site Kit sites rise, some posts from hundreds to tens of thousands. Trending moves less, because recent views mostly land on the current address.
- Mai Publisher's author report adds up `mai_views` by publish month (Mai Publisher's `classes/class-author-views.php`), so its past months rise too.
- After release, Mike runs the full warm on the site that switched to Site Kit on 2026-12-09, held until this ships.

## Non-goals

- **Matomo.** It comes with the plugin day pull.
- **Old slugs of renamed posts** (`_wp_old_slug`). Possible later, with the same rule.
- **Paginated, AMP and feed addresses** (`/2/`, `/amp/`, `/feed/`). Not counted, as today.
- **No date guard.** Views from before a post's date are kept. Measured: 11,841 such views on 35 addresses, every one a post dated within hours after midnight on the 1st, logged the evening before in GA4's time zone. None was a reused slug.
- **No interface change, no new setting, no new filter.**

## Known edge case

A post that was deleted and whose slug a later post took: the old post's views count toward the new one. That is the same post core's slug redirect sends those visitors to. None was found on the measured site.

## Tests

In `tests/test-providers-sitekit.php`, with its Site Kit stubs (`tests/stubs/site-kit.php`) extended to record the filters sent and return chosen rows:

- An old category address counts toward the post. Its current address, the same without the slash, and the decoded form all count.
- A slug with an encoded character is sent decoded and counted.
- A page at `/about` and a page at `/services/about` each count only their own address.
- A post whose slug matches a page's or a tag's address doesn't get that address's views.
- A page, a term, an author and a post type archive get exact matching only.
- The ENDS_WITH request has both forms per post, and the exact request has the extra forms.
- A batch with both kinds sends both requests. If either fails, the call returns null and stores the error.
- A row count higher than the rows returned makes the call return null, for either request. The stub's `Fake_Report` gains `getRowCount()`.
- Both requests send `keepEmptyRows` false and a limit of 250,000.
- An address outside the home path reads as nothing.
- A post with an all-digit slug gets exact matching.
- The ENDS_WITH request failing first in a batch with both kinds stops after one call and returns null.
- A post whose own current path fails the rule, such as a slug that isn't the last segment, gets exact matching and counts at least what it does today.
- A custom type's address doesn't count toward a post with the same slug, and a custom type with `query_var => false` still counts its own addresses.
- An address in a different case counts.
- The returned map is keyed by the requested paths.

## Left to the builder

- Name and place of the permalink-reading helper: a private method on `SiteKit`, or a small class in `src/`.
- How the stubs fake the two request kinds.
- PHPDoc and `@since` per AGENTS.md.

## Release

Add under `## 1.4.4 (TBD)` in `CHANGES.md`: `* Fixed: Site Kit now counts a post's views at every address it has had, such as an old category path, the address without its trailing slash, or a slug with special characters.` No version change.
