# Site Kit Every Address Implementation Plan

- Status: built (2026-12-11, merged into develop)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The Site Kit provider counts a post's GA4 views at every address it has had, not only its current URL.

**Architecture:** A new `PermalinkReader` reads an address with the site's rewrite rules the way `url_to_postid()` does. A new `AddressMatcher` sorts the requested paths into rule posts (matched by slug) and exact objects, builds both GA4 filters, and says which requested path a returned address counts toward. `SiteKit::get_views()` sends up to two reports per window, merges their rows, and sums them per requested path.

**Tech Stack:** PHP 8.1 (the plugin's floor), WordPress rewrite API, Site Kit 1.186.0's `Analytics_4::get_data( 'report', ... )`, PHPUnit 9.6 with the WordPress test library.

**Spec:** `docs/specs/2026-12-10-site-kit-every-address.md` (agreed). It is the authority. Read it before this plan.

## Global Constraints

- `Requires PHP: 8.1`. Don't raise it. New files start with `declare(strict_types=1);`.
- No version change, no tag, nothing into `main`.
- No filter, option, meta key, route, param or response field is renamed or removed. The `WebViewProvider` interface doesn't change.
- PHPDoc on every new class, method and constant: `@param` lines, a blank line, then `@return`, and `@since 1.4.4`.
- No em-dashes in any string a person reads, logs and stored errors included.
- No client names or domains in code, tests, docs or commit messages. Say "a production site".
- Tool rules from AGENTS.md: edit files with Read, Edit and Write only, one plain command per Bash call, commit with `git -C <full path> commit -q -m "..."`, push as its own call. No shell variables in commands.

## Review Focus

1. **A site in a subdirectory** (home `https://example.org/blog`): requested paths and GA4 addresses both start with `/blog`. Reading must strip the home path, as `url_to_postid()` does (`wp-includes/rewrite.php:575-583`), or no address reads as a post. An address outside the home path, such as another subdirectory site in the same GA4 property, reads as nothing. Tests in Task 1.
2. **Plain permalinks** (no rewrite rules): every post falls back to exact matching and counts what it does today. Test in Task 2.
3. **A junk address** such as `/news/slug&logo=1` or `/news/slugl`: it counts toward nothing and raises no error. Test in Task 2.
4. **The same slug on two post types in one batch:** each address counts toward the one type it reads as, never both. Test in Task 2.
5. **One address in both reports** (a term's exact form that also ends in a rule post's slug): it counts once, toward the exact object. Test in Task 3.

---

## Setup

- [ ] **Work in the worktree.** The flow session created branch `site-kit-every-address` from `develop`, committed the spec, this plan and STATE.md on it, and checked it out at `/Users/jivedig/Plugins/mai-analytics-site-kit-every-address`. The main checkout stays on `develop`, because the shared production-copy site loads it (the convention from `docs/plans/2026-12-08-grid-cache-lifetime.md`). Check with `git -C /Users/jivedig/Plugins/mai-analytics-site-kit-every-address log --oneline -3`. If the worktree or those commits are missing, stop and say so.

- [ ] **Make a throwaway test copy,** as STATE.md's Verify section describes, so a dev `composer install` never touches the committed production `vendor/`.

Run: `rsync -a --exclude .git /Users/jivedig/Plugins/mai-analytics-site-kit-every-address/ /tmp/mai-analytics-site-kit-tests/`
Then: `composer --working-dir=/tmp/mai-analytics-site-kit-tests install`
Then, if the test library isn't installed: `bash /tmp/mai-analytics-site-kit-tests/bin/install-wp-tests.sh wp_maianalytics_tests root '' localhost latest true`. Note the library path it uses (under `$TMPDIR/wordpress-tests-lib`) and write it out in full below as `<tests lib>`.

Before every test run, copy the changed code across:

Run: `rsync -a --exclude .git --exclude vendor /Users/jivedig/Plugins/mai-analytics-site-kit-every-address/ /tmp/mai-analytics-site-kit-tests/`

Test command used below (run from `/tmp/mai-analytics-site-kit-tests`): `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist --filter <name>`

---

### Task 1: PermalinkReader

**Files:**
- Create: `src/PermalinkReader.php`
- Test: `tests/test-permalink-reader.php`

**Interfaces:**
- Produces: `Mai\Analytics\PermalinkReader::query_vars( string $path ): array` (array<string, string>, the public query vars the address reads as, or `[]` when no rule matches, permalinks are plain, or the address is outside the home path), and `Mai\Analytics\PermalinkReader::reads_as( string $path, string $slug, string $post_type ): bool`.

- [ ] **Step 1: Write the failing tests** in `class Test_Permalink_Reader extends WP_UnitTestCase`. `setUp()` calls `$this->set_permalink_structure( '/%category%/%postname%/' )` and creates a category `news` and a post `hello` in it.

```php
public function test_reads_a_current_post_address() {
	$vars = PermalinkReader::query_vars( '/news/hello/' );
	$this->assertSame( 'hello', $vars['name'] );
	$this->assertSame( 'news', $vars['category_name'] );
}

public function test_reads_an_old_category_address_as_the_post() {
	$this->assertSame( 'hello', PermalinkReader::query_vars( '/music/hello' )['name'] );
	$this->assertTrue( PermalinkReader::reads_as( '/music/hello', 'hello', 'post' ) );
}

public function test_a_page_path_reads_as_the_page() {
	// Pages "services" and child "about" exist.
	$vars = PermalinkReader::query_vars( '/services/about/' );
	$this->assertSame( 'services/about', $vars['pagename'] );
	$this->assertArrayNotHasKey( 'name', $vars );
	$this->assertFalse( PermalinkReader::reads_as( '/services/about/', 'about', 'post' ) );
}

public function test_a_tag_address_never_reads_as_a_post() {
	// Tag "hello" exists.
	$this->assertFalse( PermalinkReader::reads_as( '/tag/hello/', 'hello', 'post' ) );
}

public function test_a_custom_type_address_reads_as_its_type_only() {
	// register_post_type( 'mai_review', public, rewrite slug 'review', query_var 'mai_review' ).
	$this->assertTrue( PermalinkReader::reads_as( '/review/best-pick/', 'best-pick', 'mai_review' ) );
	$this->assertFalse( PermalinkReader::reads_as( '/review/best-pick/', 'best-pick', 'post' ) );
}

public function test_a_custom_type_without_a_query_var_reads_as_its_type() {
	// register_post_type( 'mai_note', public, rewrite slug 'note', 'query_var' => false ).
	$this->assertTrue( PermalinkReader::reads_as( '/note/my-note', 'my-note', 'mai_note' ) );
	$this->assertFalse( PermalinkReader::reads_as( '/note/my-note', 'my-note', 'post' ) );
}

public function test_case_and_encoding_are_ignored() {
	$this->assertTrue( PermalinkReader::reads_as( '/Music/HELLO/', 'hello', 'post' ) );
}

public function test_plain_permalinks_read_nothing() {
	$this->set_permalink_structure( '' );
	$this->assertSame( [], PermalinkReader::query_vars( '/news/hello/' ) );
}

public function test_the_home_path_is_stripped() {
	// Review Focus 1.
	update_option( 'home', 'https://example.org/blog' );
	$this->assertSame( 'hello', PermalinkReader::query_vars( '/blog/news/hello/' )['name'] );
}

public function test_an_address_outside_the_home_path_reads_nothing() {
	// Review Focus 1. Core would read this as category "other/news", post "hello".
	update_option( 'home', 'https://example.org/blog' );
	$this->assertSame( [], PermalinkReader::query_vars( '/other/news/hello/' ) );
}
```

Register the two post types inside the tests that use them, then call `$this->set_permalink_structure()` again so their rules exist. The test library resets post types and permalinks between tests only for core's own suite (`WP_RUN_CORE_TESTS`, `abstract-testcase.php:131-140`), so this class's `tearDown()` calls `$this->set_permalink_structure( '' )`, `_unregister_post_type()` for `mai_review` and `mai_note`, and restores `home`, before `parent::tearDown()`.

- [ ] **Step 2: Run them and see them fail.** `--filter Test_Permalink_Reader`. Expected: class `Mai\Analytics\PermalinkReader` not found.

- [ ] **Step 3: Implement `query_vars()`** by mirroring `url_to_postid()` (`wp-includes/rewrite.php:562-640`): read `$wp_rewrite->wp_rewrite_rules()` and return `[]` when empty, strip `index.php/` when not using index permalinks, strip the home path (`rewrite.php:575-583`) and return `[]` when the path doesn't start with it (core reads it anyway), trim slashes, then loop the rules with the verbose page-rule check (`:611-623`, including the post status check), strip up to `?`, apply `WP_MatchesMapRegex::apply()`, `parse_str()`, and keep only keys in `$wp->public_query_vars`. Return the first match. Skip the "requesting file" anchoring at `:605-607` (it never fires when the request is the whole path) and don't move a custom type's query var into `name` (`:641-644`).

- [ ] **Step 4: Implement `reads_as()`.** Compare with `rawurldecode()` then lowercase on both sides. Lowercase with `mb_strtolower()` when it exists, else `strtolower()`, as core does (`wp-includes/formatting.php:2292`). Put that in one small static helper the matcher reuses. For `post`: `name` matches and `post_type` is absent or `post`. For any other type: its `query_var` matches, or `post_type` is the type and `name` matches. An unknown type returns false.

- [ ] **Step 5: Run the tests and see them pass.**

- [ ] **Step 6: Commit.** `git -C /Users/jivedig/Plugins/mai-analytics-site-kit-every-address add src/PermalinkReader.php tests/test-permalink-reader.php`, then `git -C /Users/jivedig/Plugins/mai-analytics-site-kit-every-address commit -q -m "Read an address with the site's permalink rules"`.

---

### Task 2: AddressMatcher

**Files:**
- Create: `src/AddressMatcher.php`
- Test: `tests/test-address-matcher.php`

**Interfaces:**
- Consumes: `PermalinkReader::reads_as()` from Task 1.
- Produces, in `Mai\Analytics\AddressMatcher` (final):
  - `__construct( array $paths )`: the requested paths (list<string>).
  - `suffixes(): array`: ENDS_WITH values for rule posts, list<string>, unique, in request order. Per post: `/<decoded slug>`, `/<decoded slug>/`, then `/<raw slug>` and `/<raw slug>/` when the raw `post_name` differs.
  - `exact_forms(): array`: in-list values for exact objects, list<string>, unique, in request order. Per path: the path, the path with its trailing slash toggled, the decoded path, the decoded path toggled. `/` and any path with a `?` give only themselves. Never an empty string.
  - `owner( string $address ): ?string`: the requested path the address counts toward, or null.

How a path is sorted, per spec "Which objects get the rule":

1. `/` or contains `?`: exact.
2. Resolve `url_to_postid()` on the site root plus the path: scheme and host (and port) of `home_url()`, then the path as given. Don't use `home_url( $path )`, which would double a subdirectory.
3. A post whose type isn't hierarchical, whose slug isn't all digits (`ctype_digit()` on the decoded slug), whose decoded slug equals the path's last segment (case-insensitive), and where `PermalinkReader::reads_as( $path, $slug, $post_type )` holds: a rule post. Anything else: exact.
4. **Ambiguity check,** after every path is sorted: for each pair of rule paths sharing a decoded slug, if either one's own path `reads_as()` the other's type, move both to exact. Without it, `owner()` would find two candidates for a post's own current address and count it toward neither. A pair can be the same type: in the test below, `url_to_postid()` may resolve both paths to the review (`rewrite.php:641-644`), and the check must still catch it.

Last segment: trim slashes, take what follows the last `/`, `rawurldecode()` it. Don't use `basename()`, which depends on the locale for multibyte text.

`owner()`: look the lowercased address up among the exact forms first (first requested path wins a shared form). Otherwise take its lowercased last segment, find the rule posts with that slug, keep those whose type the address `reads_as()`, and return the path only when exactly one is left.

Inside the class:

- Memoize `PermalinkReader::query_vars()` per address for the life of the object, so one address checked against several rule posts is read once. Add a `PermalinkReader::reads_vars_as( array $vars, string $slug, string $post_type ): bool` if that's the cleanest way to reuse the read, and keep `reads_as()` as the wrapper.
- PHP turns a numeric-string array key into an int, and `strict_types` then throws when that key is passed to a `string` parameter. Cast keys back with `(string)` before passing them on, or keep the slug in the value.

- [ ] **Step 1: Write the failing tests** in `class Test_Address_Matcher extends WP_UnitTestCase`. `setUp()` sets permalinks to `/%category%/%postname%/` first, then creates a post `acdc-tour` in category `pop-culture`. `tearDown()` matches Task 1's: permalinks back to `''` and `_unregister_post_type( 'mai_review' )`.

The encoded slug can't be made through `wp_insert_post()`: on save, `sanitize_title_with_dashes()` turns `%e2%80%91` into `-`. Create the post as `difference-maker`, then set the stored slug directly and clear the cache:

```php
$wpdb->update( $wpdb->posts, [ 'post_name' => 'difference%e2%80%91maker' ], [ 'ID' => $id ] );
clean_post_cache( $id );
```

```php
public function test_a_post_is_a_rule_post() {
	$m = new AddressMatcher( [ '/pop-culture/acdc-tour/' ] );
	$this->assertSame( [ '/acdc-tour', '/acdc-tour/' ], $m->suffixes() );
	$this->assertSame( [], $m->exact_forms() );
	$this->assertSame( '/pop-culture/acdc-tour/', $m->owner( '/music/acdc-tour' ) );
	$this->assertSame( '/pop-culture/acdc-tour/', $m->owner( '/pop-culture/acdc-tour' ) );
}

public function test_an_encoded_slug_sends_both_forms_and_keys_by_the_requested_path() {
	// Post in "news" with post_name set to "difference%e2%80%91maker" as above.
	$path = '/news/difference%e2%80%91maker/';
	$m    = new AddressMatcher( [ $path ] );
	$this->assertSame(
		[ "/difference\u{2011}maker", "/difference\u{2011}maker/", '/difference%e2%80%91maker', '/difference%e2%80%91maker/' ],
		$m->suffixes()
	);
	$this->assertSame( $path, $m->owner( "/news/difference\u{2011}maker/" ) );
}

public function test_pages_with_the_same_slug_get_exact_matching() {
	// Pages /about/ and /services/about/.
	$m = new AddressMatcher( [ '/about/', '/services/about/' ] );
	$this->assertSame( [], $m->suffixes() );
	$this->assertSame( [ '/about/', '/about', '/services/about/', '/services/about' ], $m->exact_forms() );
	$this->assertSame( '/about/', $m->owner( '/about' ) );
	$this->assertSame( '/services/about/', $m->owner( '/services/about/' ) );
}

public function test_a_post_never_gets_a_page_or_tag_address() {
	// Post "about" in "news", page /about/, tag "about".
	$m = new AddressMatcher( [ '/news/about/' ] );
	$this->assertNull( $m->owner( '/about/' ) );
	$this->assertNull( $m->owner( '/tag/about/' ) );
	$this->assertSame( '/news/about/', $m->owner( '/news/about/' ) );
}

public function test_terms_authors_archives_and_the_front_page_are_exact() {
	$m = new AddressMatcher( [ '/category/news/', '/author/admin/', '/', '/?post_type=mai_doc' ] );
	$this->assertSame( [], $m->suffixes() );
	$this->assertSame(
		[ '/category/news/', '/category/news', '/author/admin/', '/author/admin', '/', '/?post_type=mai_doc' ],
		$m->exact_forms()
	);
}

public function test_a_path_that_fails_the_rule_is_exact() {
	$this->set_permalink_structure( '/%postname%/%post_id%/' );
	// Post "hello" with ID $id; its path ends in the ID, not the slug.
	$m = new AddressMatcher( [ "/hello/{$id}/" ] );
	$this->assertSame( [], $m->suffixes() );
	$this->assertSame( "/hello/{$id}/", $m->owner( "/hello/{$id}" ) );
}

public function test_plain_permalinks_make_every_post_exact() {
	// Review Focus 2.
	$this->set_permalink_structure( '' );
	$m = new AddressMatcher( [ "/?p={$id}" ] );
	$this->assertSame( [], $m->suffixes() );
	$this->assertSame( [ "/?p={$id}" ], $m->exact_forms() );
}

public function test_junk_addresses_count_toward_nothing() {
	// Review Focus 3.
	$m = new AddressMatcher( [ '/pop-culture/acdc-tour/' ] );
	$this->assertNull( $m->owner( '/pop-culture/acdc-tour&logo=1' ) );
	$this->assertNull( $m->owner( '/pop-culture/acdc-tourl' ) );
	$this->assertNull( $m->owner( '' ) );
}

public function test_the_same_slug_on_two_types_counts_toward_one_each() {
	// Review Focus 4. Post "best-pick" in "news", and a mai_review "best-pick" at /review/best-pick/.
	$m = new AddressMatcher( [ '/news/best-pick/', '/review/best-pick/' ] );
	$this->assertSame( '/news/best-pick/', $m->owner( '/sports/best-pick' ) );
	$this->assertSame( '/review/best-pick/', $m->owner( '/review/best-pick' ) );
}

public function test_an_address_in_another_case_counts() {
	$m = new AddressMatcher( [ '/pop-culture/acdc-tour/' ] );
	$this->assertSame( '/pop-culture/acdc-tour/', $m->owner( '/Music/ACDC-Tour/' ) );
}

public function test_an_all_digit_slug_is_exact() {
	// Post "1917" in "news". ENDS_WITH "/1917" would also pull "/page/1917".
	$m = new AddressMatcher( [ '/news/1917/' ] );
	$this->assertSame( [], $m->suffixes() );
	$this->assertSame( [ '/news/1917/', '/news/1917' ], $m->exact_forms() );
	$this->assertSame( '/news/1917/', $m->owner( '/news/1917' ) );
}

public function test_an_address_that_reads_as_both_types_makes_both_exact() {
	// Post "best-pick" in "news", mai_review "best-pick". A plugin rule reads
	// /news/<slug>/ as both types, so the post's own address would have two owners.
	add_filter( 'rewrite_rules_array', fn( $rules ) => [ 'news/([^/]+)/?$' => 'index.php?name=$matches[1]&mai_review=$matches[1]' ] + $rules );
	flush_rewrite_rules( false );
	$m = new AddressMatcher( [ '/news/best-pick/', '/review/best-pick/' ] );
	$this->assertSame( [], $m->suffixes() );
	$this->assertSame( '/news/best-pick/', $m->owner( '/news/best-pick/' ) );
	$this->assertSame( '/review/best-pick/', $m->owner( '/review/best-pick' ) );
}
```

- [ ] **Step 2: Run them and see them fail.** `--filter Test_Address_Matcher`. Expected: class not found.

- [ ] **Step 3: Implement `AddressMatcher`** to the interface above.

- [ ] **Step 4: Run the tests and see them pass.**

- [ ] **Step 5: Commit** `src/AddressMatcher.php` and `tests/test-address-matcher.php` with message "Sort requested paths into slug matches and exact matches".

---

### Task 3: SiteKit sends both reports and sums by requested path

**Files:**
- Modify: `src/Providers/SiteKit.php:236-320` (`get_views()` body) and `:430-473` (`parse_report_rows()`)
- Modify: `tests/stubs/site-kit.php` (`Fake_Report`)
- Test: `tests/test-providers-sitekit.php`

**Interfaces:**
- Consumes: `AddressMatcher` from Task 2.
- Produces: no new public API. `get_views()` keeps its signature and contract.

Per window, in the caller's window order:

Build the `AddressMatcher` inside the existing `try` (`SiteKit.php:270-292`), so an error while sorting or matching is stored like a failed request instead of ending the cron run. `owner()` runs inside it too.

1. When `suffixes()` isn't empty, send the rule report: today's base params, but `'dimensionFilters' => [ 'pagePath' => [ 'filterType' => 'stringFilter', 'matchType' => 'ENDS_WITH', 'value' => $suffixes ] ]`.
2. When `exact_forms()` isn't empty, send the exact report: today's base params with `'dimensionFilters' => [ 'pagePath' => $exact ]`.
3. Both send `'keepEmptyRows' => false` and `'limit' => self::REPORT_LIMIT`. Add `private const REPORT_LIMIT = 250000;` (GA4's maximum rows per report). The exact report needs it too: Site Kit never sets case sensitivity on the in-list filter (`In_List_Filter.php:38`), so one form can come back as several rows. Don't build the spec's split fallback: a batch sends at most 200 parts (50 posts, four forms each), and GA4 took 400 in the Feasibility read.
4. Merge the two parsed maps by address (the same address in both counts once, Review Focus 5), then add each count to `$results[ $matcher->owner( (string) $address ) ][ $window_name ]`, skipping a null owner.
5. Any failure keeps today's handling: the bracketed window message, `break` out of both loops, return null. Clear the provider error when any report returned rows, as today.

`parse_report_rows()`: after reading the rows, read the row count (`(int) $report->getRowCount()` when the object has the method, else `(int)` of the array's `rowCount`). When it is higher than the number of raw rows, throw `\RuntimeException` with `sprintf( 'GA4 returned %1$d of %2$d rows, so the counts would be incomplete.', ... )`.

`Fake_Report`: add an optional second constructor argument `?int $row_count = null` and `getRowCount()`, returning it or `count( $rows )`. `from()` is unchanged.

The existing tests request `/post-a/`, which resolves to no post, so they send only the exact report, one call per window, and keep passing unchanged. Check that before Step 3.

- [ ] **Step 1: Write the failing tests.** Every new test starts with `$this->set_module_settings()` (without an owner, `get_views()` returns null before sending anything), then `$this->set_permalink_structure( '/%category%/%postname%/' )`, then creates its posts. Add `$this->set_permalink_structure( '' )` to the class's `tearDown()`, before `parent::tearDown()`, since the test library doesn't reset it for plugin suites (see Task 1).

```php
public function test_a_post_sends_one_ends_with_report_per_window() {
	// Post "acdc-tour" in "pop-culture".
	Analytics_4::$responses = [
		Fake_Report::from( [ '/pop-culture/acdc-tour/' => 3 ] ),
		Fake_Report::from( [ '/music/acdc-tour' => 70, '/pop-culture/acdc-tour/' => 40, '/pop-culture/acdc-tour' => 5 ] ),
	];
	$this->assertSame(
		[ '/pop-culture/acdc-tour/' => [ 'trending' => 3, 'all_time' => 115 ] ],
		( new SiteKit() )->get_views( [ '/pop-culture/acdc-tour/' ], $this->windows() )
	);
	$this->assertCount( 2, Analytics_4::$calls );
	$params = Analytics_4::$calls[0]['params'];
	$this->assertSame(
		[ 'filterType' => 'stringFilter', 'matchType' => 'ENDS_WITH', 'value' => [ '/acdc-tour', '/acdc-tour/' ] ],
		$params['dimensionFilters']['pagePath']
	);
	$this->assertSame( 250000, $params['limit'] );
	$this->assertFalse( $params['keepEmptyRows'] );
}

public function test_exact_report_sends_every_form_and_the_full_limit() {
	$this->get_views();
	$params = Analytics_4::$calls[0]['params'];
	$this->assertSame( [ '/post-a/', '/post-a' ], $params['dimensionFilters']['pagePath'] );
	$this->assertSame( 250000, $params['limit'] );
	$this->assertFalse( $params['keepEmptyRows'] );
}

public function test_an_encoded_slug_counts_its_decoded_address() {
	// Post in "news" with post_name "difference%e2%80%91maker", set as in Task 2.
	$path = '/news/difference%e2%80%91maker/';
	Analytics_4::$responses = [
		Fake_Report::from( [ "/news/difference\u{2011}maker/" => 4 ] ),
		Fake_Report::from( [ "/news/difference\u{2011}maker/" => 90, $path => 1 ] ),
	];
	$this->assertSame(
		[ $path => [ 'trending' => 4, 'all_time' => 91 ] ],
		( new SiteKit() )->get_views( [ $path ], $this->windows() )
	);
}

public function test_a_failed_ends_with_report_in_a_mixed_batch_stops_at_once() {
	Analytics_4::$responses = [ new WP_Error( 'boom', 'Invalid argument.' ) ];
	$this->assertNull( ( new SiteKit() )->get_views( [ '/pop-culture/acdc-tour/', '/post-a/' ], $this->windows() ) );
	$this->assertStringContainsString( 'Invalid argument.', SiteKit::get_last_error() );
	$this->assertCount( 1, Analytics_4::$calls );
}

public function test_a_mixed_batch_sends_both_reports_in_order() {
	// Post "acdc-tour" plus '/post-a/'. Order: rule trending, exact trending, rule all-time, exact all-time.
	( new SiteKit() )->get_views( [ '/pop-culture/acdc-tour/', '/post-a/' ], $this->windows() );
	$this->assertCount( 4, Analytics_4::$calls );
	$this->assertArrayHasKey( 'matchType', Analytics_4::$calls[0]['params']['dimensionFilters']['pagePath'] );
	$this->assertSame( [ '/post-a/', '/post-a' ], Analytics_4::$calls[1]['params']['dimensionFilters']['pagePath'] );
}

public function test_a_failed_exact_report_in_a_mixed_batch_returns_null() {
	Analytics_4::$responses = [ Fake_Report::from( [] ), new WP_Error( 'boom', 'Invalid argument.' ) ];
	$this->assertNull( ( new SiteKit() )->get_views( [ '/pop-culture/acdc-tour/', '/post-a/' ], $this->windows() ) );
	$this->assertStringContainsString( 'Invalid argument.', SiteKit::get_last_error() );
	$this->assertCount( 2, Analytics_4::$calls );
}

public function test_more_rows_than_returned_fails_the_rule_report() {
	Analytics_4::$responses = [ new Fake_Report( [], 5 ) ];
	$this->assertNull( ( new SiteKit() )->get_views( [ '/pop-culture/acdc-tour/' ], $this->windows() ) );
	$this->assertStringContainsString( 'of 5 rows', SiteKit::get_last_error() );
}

public function test_more_rows_than_returned_fails_the_exact_report() {
	Analytics_4::$responses = [ Fake_Report::from( [] ), new Fake_Report( [], 5 ) ];
	$this->assertNull( ( new SiteKit() )->get_views( [ '/pop-culture/acdc-tour/', '/post-a/' ], $this->windows() ) );
	$this->assertStringContainsString( 'of 5 rows', SiteKit::get_last_error() );
}

public function test_an_address_in_both_reports_counts_once() {
	// Review Focus 5. Category "news" exists; post "news" in category "updates".
	$both  = Fake_Report::from( [ '/category/news/' => 8, '/updates/news/' => 2 ] );
	$exact = Fake_Report::from( [ '/category/news/' => 8 ] );
	Analytics_4::$responses = [ $both, $exact, $both, $exact ];
	$this->assertSame(
		[
			'/updates/news/'  => [ 'trending' => 2, 'all_time' => 2 ],
			'/category/news/' => [ 'trending' => 8, 'all_time' => 8 ],
		],
		( new SiteKit() )->get_views( [ '/updates/news/', '/category/news/' ], $this->windows() )
	);
}
```

The order of keys in the result follows the order addresses are first counted. If it comes out the other way, compare with `assertEqualsCanonicalizing()` on keys plus `assertSame()` per key instead of changing the code.

- [ ] **Step 2: Run them and see them fail.** `--filter Test_Providers_SiteKit`. Expected: the new tests fail on the filter shape or call count, and the old ones still pass.

- [ ] **Step 3: Update `Fake_Report`, `parse_report_rows()` and `get_views()`** as described above. Update the `get_views()` docblock to describe the two reports, and add `@since 1.4.4` notes for the changed behavior.

- [ ] **Step 4: Run the whole Site Kit file and see it pass.** `--filter Test_Providers_SiteKit`.

- [ ] **Step 5: Commit** `src/Providers/SiteKit.php`, `tests/stubs/site-kit.php` and `tests/test-providers-sitekit.php` with message "Site Kit counts a post's views at every address it has had".

---

### Task 4: Docs, changelog and full checks

**Files:**
- Modify: `CHANGES.md:3-8` (the `## 1.4.4 (TBD)` section)
- Modify: `README.md:40`

- [ ] **Step 1: Changelog.** Add after the existing `Fixed:` lines in `## 1.4.4 (TBD)`, copied from the spec: `* Fixed: Site Kit now counts a post's views at every address it has had, such as an old category path, the address without its trailing slash, or a slug with special characters.`

- [ ] **Step 2: README.** Extend line 40 with one sentence: a post's views are added up across every address it has had, so a post moved to another category keeps its old views.

- [ ] **Step 3: Full suite, single site.** Re-sync the copy, then from `/tmp/mai-analytics-site-kit-tests`: `WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`. Expected: all tests pass, about 393 plus the new ones.

- [ ] **Step 4: Full suite, multisite.** `WP_MULTISITE=1 WP_TESTS_DIR=<tests lib> vendor/bin/phpunit -c phpunit.xml.dist`. Expected: all pass.

- [ ] **Step 5: PHPStan.** `zsh /Users/jivedig/Plugins/.agents/stan-baseline.sh mai-analytics-site-kit-every-address check`. Expected: no new errors.

- [ ] **Step 6: Deployable guard.** `php /tmp/dg-v1/bin/deployable-guard check --root=/Users/jivedig/Plugins/mai-analytics-site-kit-every-address`. Expected: "OK: committed autoloader is deployable as-is." The new classes load through the PSR-4 autoloader, so `vendor/` needs no change. If the guard says otherwise, stop and report it.

- [ ] **Step 7: Commit** `CHANGES.md` and `README.md` with message "Changelog and README: Site Kit counts every address".

---

## Finish

- [ ] **Review.** Run `/pr-review-toolkit:review-pr` on the branch. Fix what it finds that holds up, re-run the full suite in both modes, and commit.
- [ ] **Archive the docs.** Set the spec's status to `built`, add the same line to the plan, then `git -C /Users/jivedig/Plugins/mai-analytics-site-kit-every-address mv docs/specs/2026-12-10-site-kit-every-address.md docs/archive/` and the same for `docs/plans/2026-12-10-site-kit-every-address.md`.
- [ ] **Rewrite STATE.md** (about 40 lines, the fixed sections): the fix is on `develop` in the 1.4.4 section, the release is Mike's call, and the warm order below is next. Update the Verify line with the new test count. Commit the archive move and STATE.md together.
- [ ] **Merge.** From the main checkout: `git -C /Users/jivedig/Plugins/mai-analytics merge --ff-only site-kit-every-address` (a plain merge if it can't fast-forward), then push `develop` as its own call. No tag, nothing into `main`. Then `git -C /Users/jivedig/Plugins/mai-analytics worktree remove /Users/jivedig/Plugins/mai-analytics-site-kit-every-address`.

## After the build

Not part of this plan's tasks, recorded so nobody forgets:

- Mike decides when 1.4.4 ships.
- After it does, on the site that switched to Site Kit on 2026-12-09: warm the 200-post sample from the research session first, compare it with the snapshot taken before that sample's first warm, and only then run the full warm. The sample's ID list and snapshot live outside the repo, under `/tmp/matomo-research/data/`. The spec's Feasibility section shows the full warm needs no pacing.
- Mai Publisher's bundled copy updates on its `develop` after the release, per AGENTS.md.
