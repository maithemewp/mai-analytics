<?php

use Mai\Analytics\Database;
use Mai\Analytics\ProviderSync;
use Mai\Analytics\Settings;
use Mai\Analytics\Sync;

class Test_Provider_Sync extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		Database::create_table();
		delete_option( 'mai_analytics_provider_last_sync' );
		delete_option( 'mai_analytics_settings' );
		delete_option( 'mai_analytics_post_type_views' );
		delete_option( 'mai_analytics_post_type_views_web' );
		delete_option( 'mai_analytics_post_type_views_app' );
		delete_option( 'mai_analytics_post_type_trending' );
		delete_option( 'mai_analytics_post_type_views_synced_at' );
		delete_option( 'mai_analytics_provider_error' );
		delete_option( 'mai_analytics_provider_unreached' );

		// Remove any previously registered provider filters.
		remove_all_filters( 'mai_analytics_providers' );
		remove_all_filters( 'mai_analytics_warm_skip_threshold' );
		remove_all_filters( 'mai_analytics_provider_error_backoff' );
	}

	public function tearDown(): void {
		delete_transient( 'mai_analytics_provider_syncing' );
		remove_all_filters( 'mai_analytics_providers' );
		remove_all_filters( 'mai_analytics_warm_skip_threshold' );
		remove_all_filters( 'mai_analytics_provider_error_backoff' );
		delete_option( 'mai_analytics_settings' );
		delete_option( 'mai_analytics_provider_last_sync' );
		delete_option( 'mai_analytics_post_type_views' );
		delete_option( 'mai_analytics_post_type_views_web' );
		delete_option( 'mai_analytics_post_type_views_app' );
		delete_option( 'mai_analytics_post_type_trending' );
		delete_option( 'mai_analytics_post_type_views_synced_at' );
		delete_option( 'mai_analytics_provider_error' );
		delete_option( 'mai_analytics_provider_unreached' );
		wp_clear_scheduled_hook( ProviderSync::CATCHUP_HOOK );
		parent::tearDown();
	}

	/**
	 * Registers a mock provider with predictable view counts.
	 *
	 * @param int           $views_per_path Views returned per path.
	 * @param bool          $available      Whether the provider reports as available.
	 * @param int           $batch_size     Provider's reported batch size.
	 * @param \Closure|null $on_get_views   Optional override for `get_views(array $paths, array $windows)`.
	 *                                      Receives the same args and its return value replaces the
	 *                                      default per-path response. Useful for failure simulation
	 *                                      and call-counting.
	 *
	 * @return void
	 */
	private function register_mock_provider(
		int $views_per_path = 100,
		bool $available = true,
		int $batch_size = 50,
		?\Closure $on_get_views = null
	): void {
		$mock_views = $views_per_path;
		$mock_avail = $available;
		$mock_size  = $batch_size;
		$mock_call  = $on_get_views;

		add_filter( 'mai_analytics_providers', function () use ( $mock_views, $mock_avail, $mock_size, $mock_call ) {
			return [ new class( $mock_views, $mock_avail, $mock_size, $mock_call ) implements \Mai\Analytics\WebViewProvider {
				private int $views;
				private bool $avail;
				private int $size;
				private ?\Closure $on_get_views;

				public function __construct( int $views, bool $avail, int $size, ?\Closure $on_get_views ) {
					$this->views        = $views;
					$this->avail        = $avail;
					$this->size         = $size;
					$this->on_get_views = $on_get_views;
				}

				public function get_slug(): string { return 'test_provider'; }
				public function get_label(): string { return 'Test'; }
				public function is_available(): bool { return $this->avail; }
				public function get_batch_size(): int { return $this->size; }
				public function get_settings_fields(): array { return []; }

				public function get_views( array $paths, array $windows ): ?array {
					if ( $this->on_get_views ) {
						return ( $this->on_get_views )( $paths, $windows );
					}

					$out = [];
					foreach ( $paths as $path ) {
						foreach ( $windows as $name => $_range ) {
							$out[ $path ][ $name ] = $this->views;
						}
					}
					return $out;
				}
			} ];
		} );

		update_option( 'mai_analytics_settings', [
			'data_source' => 'test_provider',
			'sync_user'   => 1,
		] );
	}

	public function test_sync_requests_distinct_paths_per_object(): void {
		// Regression guard for the plain-permalink data-loss fix (get_object_path()
		// preserving the query string). The WP test env uses plain permalinks, so
		// both posts' permalinks are '/?p=N' — same path, different query. Each
		// object must map to a UNIQUE provider path; if a refactor drops the query
		// again, both collapse to '/' and only one path reaches the provider.
		$captured_paths = null;
		$this->register_mock_provider( 100, true, 50, function ( $paths, $windows ) use ( &$captured_paths ) {
			$captured_paths = $paths;
			$out = [];
			foreach ( $paths as $path ) {
				foreach ( $windows as $name => $_range ) {
					$out[ $path ][ $name ] = 100;
				}
			}
			return $out;
		} );

		$post_a = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$post_b = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_a, 'post', 'web' );
		Database::insert_view( $post_b, 'post', 'web' );

		ProviderSync::sync();

		$this->assertCount( 2, $captured_paths );
	}

	/**
	 * Regression guard for the silent-drop observability fix: process_batch()
	 * must still (a) skip the provider fetch for an object whose path can't be
	 * resolved (here, an unrecognized object_type reaching the buffer) and (b)
	 * still process/sync every other object in the same batch normally. This
	 * doesn't assert the mai_analytics_logger()->error() call directly —
	 * Mai_Logger has no filter/mock seam so there's nothing to assert against
	 * — but it does exercise the exact branch the log call lives in and
	 * confirms the log addition didn't change behavior. Unlike warning()
	 * (which bails entirely when WP_DEBUG is off), error() reaches the WP-CLI
	 * and debug-log paths without requiring WP_DEBUG — so the branch is
	 * discoverable when an admin investigates via WP-CLI, or on a site with
	 * WP_DEBUG_LOG on (the actual error_log write still needs WP_DEBUG_LOG).
	 */
	public function test_sync_skips_unresolvable_path_without_disrupting_batch(): void {
		$this->register_mock_provider( 100 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		// object_type 'bogus_type' matches no case in get_object_path()'s match
		// expression, so it resolves to null — the same outcome as a post
		// deleted between buffering and sync, or a WP_Error from get_term_link().
		Database::insert_view( 999999, 'bogus_type', 'web' );

		ProviderSync::sync();

		// The valid object in the same batch is unaffected by the unresolvable one.
		$this->assertEquals( 100, (int) get_post_meta( $post_id, 'mai_views_web', true ) );

		// The unresolvable object's buffer row is still consumed (existing,
		// intentional behavior — see the DELETE comment in process_batch()),
		// not left stuck for endless retry.
		global $wpdb;
		$table     = Database::get_table_name();
		$remaining = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $table WHERE object_id = %d AND object_type = %s AND source = 'web'",
				999999,
				'bogus_type'
			)
		);
		$this->assertSame( 0, $remaining );
	}

	public function test_sync_reads_distinct_objects_from_buffer(): void {
		$this->register_mock_provider( 100 );

		$post_a = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$post_b = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Insert buffer rows for both posts (web source, used for triggering sync).
		Database::insert_view( $post_a, 'post', 'web' );
		Database::insert_view( $post_a, 'post', 'web' );
		Database::insert_view( $post_b, 'post', 'web' );

		ProviderSync::sync();

		// Both posts should have received web views from the provider.
		$this->assertGreaterThan( 0, (int) get_post_meta( $post_a, 'mai_views_web', true ) );
		$this->assertGreaterThan( 0, (int) get_post_meta( $post_b, 'mai_views_web', true ) );
	}

	public function test_sync_replaces_web_meta_from_provider(): void {
		$this->register_mock_provider( 250 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Pre-set a web meta value that the provider should replace.
		update_post_meta( $post_id, 'mai_views_web', 10 );

		// Insert a buffer row to trigger the object being picked up.
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		// Provider returns 250, so web meta should be replaced (not incremented).
		$this->assertEquals( 250, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	public function test_sync_increments_app_meta_from_buffer(): void {
		$this->register_mock_provider( 0 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Pre-set existing app views.
		update_post_meta( $post_id, 'mai_views_app', 5 );

		// Insert app buffer rows since last sync.
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );

		// Also insert a web row so the object is picked up by distinct objects.
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		// App meta should be incremented: 5 + 3 = 8.
		$this->assertEquals( 8, (int) get_post_meta( $post_id, 'mai_views_app', true ) );
	}

	public function test_sync_computes_total(): void {
		$this->register_mock_provider( 200 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Insert app buffer rows.
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );

		// Insert a web row to trigger the object being picked up.
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		$web   = (int) get_post_meta( $post_id, 'mai_views_web', true );
		$app   = (int) get_post_meta( $post_id, 'mai_views_app', true );
		$total = (int) get_post_meta( $post_id, 'mai_views', true );

		// Total should equal web + app.
		$this->assertEquals( $web + $app, $total );
		$this->assertEquals( 200, $web );
		$this->assertGreaterThanOrEqual( 2, $app );
	}

	public function test_sync_merges_trending(): void {
		$this->register_mock_provider( 50 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Insert some app buffer rows within the trending window.
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );

		// Insert a web row to trigger the object.
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		$trending = (int) get_post_meta( $post_id, 'mai_trending', true );

		// Trending should be web trending (50) + app trending (3 buffer rows in window).
		$this->assertEquals( 53, $trending );
	}

	public function test_sync_deletes_trending_when_zero(): void {
		$this->register_mock_provider( 0 ); // provider returns 0 for the trending window

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, 'mai_trending', 99 ); // stale value that must be pruned

		// A web buffer row picks the object up for sync without adding app-window views,
		// so the computed trending is 0.
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_trending' ) );
	}

	public function test_sync_preserves_trending_on_provider_failure(): void {
		// Provider is available but signals failure with null, so web_trending is null.
		$this->register_mock_provider( 0, true, 50, function () { return null; } );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, 'mai_trending', 50 );
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		// Failed read must not delete or zero the existing value.
		$this->assertSame( '50', get_post_meta( $post_id, 'mai_trending', true ) );
	}

	public function test_sync_concurrent_lock(): void {
		$this->register_mock_provider( 100 );

		// Set the concurrency lock.
		set_transient( 'mai_analytics_provider_syncing', 1, 60 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		// Views should NOT be synced because the lock was held.
		$this->assertEquals( 0, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	public function test_sync_bails_when_provider_unavailable(): void {
		$this->register_mock_provider( 100, false );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		// Views should NOT be synced because the provider is unavailable.
		$this->assertEquals( 0, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	public function test_unavailable_provider_keeps_the_sync_boundary(): void {
		$this->register_mock_provider( 100, false );

		update_option( 'mai_analytics_provider_last_sync', 1000, false );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		$this->assertSame( \Mai\Analytics\ErrorCode::ProviderUnavailable, ProviderSync::sync() );

		// The boundary stays put, so the next run still picks up this view.
		$this->assertSame( 1000, (int) get_option( 'mai_analytics_provider_last_sync' ) );
		$this->assertFalse( get_transient( 'mai_analytics_provider_syncing' ) );
	}

	public function test_views_queued_during_an_outage_sync_once_the_provider_is_back(): void {
		$this->register_mock_provider( 100, false );

		update_option( 'mai_analytics_provider_last_sync', time() - HOUR_IN_SECONDS, false );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		remove_all_filters( 'mai_analytics_providers' );
		$this->register_mock_provider( 100 );

		ProviderSync::sync();

		$this->assertEquals( 100, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	public function test_app_views_queued_during_an_outage_are_counted_once(): void {
		$this->register_mock_provider( 100, false );

		update_option( 'mai_analytics_provider_last_sync', time() - HOUR_IN_SECONDS, false );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'app' );

		ProviderSync::sync();

		remove_all_filters( 'mai_analytics_providers' );
		$this->register_mock_provider( 100 );

		ProviderSync::sync();

		$this->assertSame( 1, (int) get_post_meta( $post_id, 'mai_views_app', true ) );

		// A later run with no new views doesn't count it again.
		ProviderSync::sync();

		$this->assertSame( 1, (int) get_post_meta( $post_id, 'mai_views_app', true ) );
	}

	public function test_unavailable_provider_with_no_previous_sync_leaves_no_boundary(): void {
		$this->register_mock_provider( 100, false );

		delete_option( 'mai_analytics_provider_last_sync' );

		ProviderSync::sync();

		$this->assertFalse( get_option( 'mai_analytics_provider_last_sync' ) );
	}

	public function test_warm_chunks_objects(): void {
		$this->register_mock_provider( 75 );

		// Create enough posts to require multiple batches (batch size = 50).
		$post_ids = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$post_ids[] = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		}

		$batches_yielded = 0;
		$total_updated   = 0;

		foreach ( ProviderSync::warm( [ 'type' => 'post' ] ) as $progress ) {
			$batches_yielded++;
			$total_updated += $progress['updated'];

			// Each yield should have the expected shape.
			$this->assertArrayHasKey( 'batch', $progress );
			$this->assertArrayHasKey( 'total', $progress );
			$this->assertArrayHasKey( 'updated', $progress );
			$this->assertArrayHasKey( 'type', $progress );
		}

		$this->assertGreaterThanOrEqual( 1, $batches_yielded );
		$this->assertGreaterThanOrEqual( 3, $total_updated );

		// Verify meta was written for all posts.
		foreach ( $post_ids as $pid ) {
			$this->assertEquals( 75, (int) get_post_meta( $pid, 'mai_views_web', true ) );
			$this->assertEquals( 75, (int) get_post_meta( $pid, 'mai_views', true ) );
		}
	}

	/**
	 * Counterpart to test_sync_skips_unresolvable_path_without_disrupting_batch()
	 * for the identical null-path branch in process_warm_batch().
	 *
	 * warm() enumerates LIVE posts/terms/users/archives at prepare_warm_state()
	 * time rather than reading buffer rows, so process_batch()'s trick of
	 * buffering a bogus object_type can't reach process_warm_batch() —
	 * collect_warm_objects() only ever emits real object_type values tied to
	 * an actual query result. The scenario that does reach it is the other
	 * cause documented on get_object_path(): the object is deleted between
	 * being enumerated and its batch actually running. That's a real
	 * possibility here, not a contrivance — warm_batch() is deliberately
	 * split across separate chunked HTTP requests (see its docblock) so real
	 * time, and real content changes, elapse between batches.
	 *
	 * Batch size 1 forces one object per batch. Objects are queued DESC by
	 * ID, so the higher-ID post is processed first; deleting the lower-ID,
	 * not-yet-processed post between the two generator yields reproduces a
	 * null get_object_path() for it without faking anything.
	 *
	 * @return void
	 */
	public function test_warm_skips_unresolvable_path_without_disrupting_batch(): void {
		$this->register_mock_provider( 100, true, 1 );

		$post_to_delete = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$post_valid     = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$gen = ProviderSync::warm( [ 'type' => 'post' ] );

		// Batch 0: $post_valid (higher ID, DESC order) processes normally.
		$first = $gen->current();
		$this->assertSame( 1, $first['iterated'] );
		$this->assertSame( 1, $first['updated'] );

		// Delete the not-yet-processed post between batches. Its stdClass
		// entry was already captured by prepare_warm_state() before this
		// call, so process_warm_batch() will call get_permalink() against a
		// now-nonexistent post when it reaches batch 1, producing a null path.
		wp_delete_post( $post_to_delete, true );

		$gen->next();
		$second = $gen->current();

		// The unresolvable object is skipped — not counted — and doesn't
		// throw or otherwise disrupt the batch.
		$this->assertSame( 0, $second['iterated'] );
		$this->assertSame( 0, $second['updated'] );

		// Batch 0's write is unaffected by batch 1's unresolvable object.
		$this->assertSame( '100', get_post_meta( $post_valid, 'mai_views_web', true ) );
	}

	/**
	 * Registers a mock provider that always returns null from get_views(),
	 * simulating a provider HTTP failure for skip-recent tests. Null rather
	 * than [] because [] now means "succeeded, nothing has views".
	 *
	 * @return void
	 */
	private function register_failing_provider(): void {
		add_filter( 'mai_analytics_providers', function () {
			return [ new class implements \Mai\Analytics\WebViewProvider {
				public function get_slug(): string { return 'test_provider'; }
				public function get_label(): string { return 'Test'; }
				public function is_available(): bool { return true; }
				public function get_batch_size(): int { return 50; }
				public function get_settings_fields(): array { return []; }
				public function get_views( array $paths, array $windows ): ?array { return null; }
			} ];
		} );

		update_option( 'mai_analytics_settings', [
			'data_source' => 'test_provider',
			'sync_user'   => 1,
		] );
	}

	/**
	 * Drains a generator. Used by tests that don't care about per-batch
	 * progress, just the side effects.
	 *
	 * @param \Generator $gen Generator to consume.
	 *
	 * @return int Total `iterated` count across all batches.
	 */
	private function drain_warm( \Generator $gen ): int {
		$total = 0;

		foreach ( $gen as $progress ) {
			$total += (int) ( $progress['iterated'] ?? 0 );
		}

		return $total;
	}

	public function test_warm_writes_synced_at_timestamp(): void {
		$this->register_mock_provider( 100 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$before = time();
		$this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );
		$after  = time();

		$synced_at = (int) get_post_meta( $post_id, 'mai_views_synced_at', true );

		$this->assertGreaterThanOrEqual( $before, $synced_at );
		$this->assertLessThanOrEqual( $after, $synced_at );
	}

	public function test_warm_deletes_trending_when_zero(): void {
		$this->register_mock_provider( 0 ); // provider returns 0 for the trending window.

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, 'mai_trending', 99 ); // stale value that must be pruned.

		$this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );

		// Warm must route through Stats::set_trending like process_batch does, so a
		// computed 0 deletes the row instead of writing a 0 back (re-creating the
		// meta bloat this branch fixes). Use metadata_exists() rather than
		// get_post_meta() because mai_trending has a registered default of 0.
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_trending' ) );
	}

	public function test_warm_twice_skips_recent_objects_by_default(): void {
		$this->register_mock_provider( 100 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$first  = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );
		$second = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );

		// First pass warms the post; second pass should skip it because
		// `mai_views_synced_at` is now within the default 1-hour threshold.
		$this->assertGreaterThanOrEqual( 1, $first );
		$this->assertSame( 0, $second );
	}

	public function test_warm_force_bypasses_skip_recent(): void {
		$this->register_mock_provider( 100 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$first  = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );
		$forced = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post', 'force' => true ] ) );

		$this->assertSame( $first, $forced );
		$this->assertGreaterThanOrEqual( 1, $forced );

		// Regression guard: the warm path must REPLACE mai_views_web via
		// Stats::set_web() on every pass, not increment it. The mock provider
		// returns a fixed 100 every call, so two passes landing on '200'
		// would mean a replace→increment mixup crept into the warm write site.
		$this->assertSame( '100', get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	public function test_warm_skip_threshold_zero_disables_skip(): void {
		$this->register_mock_provider( 100 );
		add_filter( 'mai_analytics_warm_skip_threshold', fn() => 0 );

		self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$first  = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );
		$second = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );

		// Threshold 0 disables skip entirely, so the second pass walks the
		// same objects as the first.
		$this->assertSame( $first, $second );
	}

	public function test_warm_does_not_mark_synced_on_provider_failure(): void {
		$this->register_failing_provider();

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );

		// Provider returned null, so the batch is treated as failed: existing
		// meta is preserved and no `mai_views_synced_at` row is written.
		// Otherwise the next warm would silently skip this object, masking
		// the failure. Use metadata_exists() rather than get_post_meta() to
		// avoid the registered default (0) masquerading as a real value.
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_synced_at' ) );

		// And a follow-up warm should still process the object — not skip it.
		$retry = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );
		$this->assertGreaterThanOrEqual( 1, $retry );
	}

	/**
	 * An empty (but successful) provider response means "nothing here has
	 * views", not "the provider failed". Those objects must still be stamped
	 * as synced — otherwise the skip-recent filter never hides them and every
	 * warm and sync pass re-fetches the same zero-view objects forever.
	 *
	 * @return void
	 */
	public function test_zero_view_batch_is_still_marked_synced(): void {
		$this->register_mock_provider( 0, true, 50, function () { return []; } );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		$this->assertTrue( metadata_exists( 'post', $post_id, 'mai_views_synced_at' ) );
	}

	/**
	 * The counterpart to the test above: a real failure must NOT be stamped,
	 * so the distinction between [] and null is load-bearing in both directions.
	 *
	 * @return void
	 */
	public function test_failed_batch_is_not_marked_synced(): void {
		$this->register_mock_provider( 0, true, 50, function () { return null; } );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_synced_at' ) );
	}

	public function test_provider_error_round_trip_via_helpers(): void {
		Sync::set_provider_error( 'boom' );

		$decoded = Sync::get_last_error();

		$this->assertSame( 'boom', $decoded['message'] );
		$this->assertGreaterThan( 0, $decoded['time'] );

		Sync::clear_provider_error();

		$this->assertSame( '', Sync::get_last_error()['message'] );
	}

	public function test_provider_error_survives_transient_clear(): void {
		Sync::set_provider_error( 'persistent' );

		// Transients live in the same wp_options table as options but under
		// `_transient_<name>` keys. Verify our error survives a transient
		// nuke — that's the whole reason for moving off transient storage.
		delete_transient( 'mai_analytics_provider_error' );

		$this->assertSame( 'persistent', Sync::get_last_error()['message'] );
	}

	public function test_sync_short_circuits_within_backoff_window(): void {
		$this->register_mock_provider( 100 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		// Pre-seed a fresh error: sync() should bail without touching the
		// provider AND without updating mai_analytics_provider_last_sync
		// (so the next cron tick still attempts the work after recovery).
		Sync::set_provider_error( 'just failed' );
		$last_sync_before = (int) get_option( 'mai_analytics_provider_last_sync', 0 );

		ProviderSync::sync();

		// Provider would have written 100 views had it run.
		$this->assertSame( 0, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
		$this->assertSame( $last_sync_before, (int) get_option( 'mai_analytics_provider_last_sync', 0 ) );
	}

	public function test_warm_short_circuits_within_backoff_window(): void {
		$this->register_mock_provider( 100 );
		Sync::set_provider_error( 'just failed' );

		self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$iterated = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );

		$this->assertSame( 0, $iterated );
	}

	public function test_warm_force_bypasses_circuit_breaker(): void {
		$this->register_mock_provider( 100 );
		Sync::set_provider_error( 'just failed' );

		self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Force should override the breaker — admin clicked "Force re-warm"
		// knowing the provider may still be sick.
		$iterated = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post', 'force' => true ] ) );

		$this->assertGreaterThanOrEqual( 1, $iterated );
	}

	public function test_provider_error_backoff_filter_zero_disables_breaker(): void {
		$this->register_mock_provider( 100 );
		Sync::set_provider_error( 'just failed' );
		add_filter( 'mai_analytics_provider_error_backoff', fn() => 0 );

		self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Filter to 0 disables the breaker entirely — warm proceeds despite
		// the recent error.
		$iterated = $this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );

		$this->assertGreaterThanOrEqual( 1, $iterated );
	}

	public function test_sync_breaks_loop_when_breaker_trips_mid_run(): void {
		// batch_size=1 so each buffer object is its own batch. The callback
		// trips the breaker and returns null (simulating provider failure)
		// while counting invocations.
		$count = 0;
		$this->register_mock_provider(
			100,
			true,
			1,
			function () use ( &$count ) {
				$count++;
				Sync::set_provider_error( 'simulated batch failure' );
				return null;
			}
		);

		// 5 distinct posts → 5 batches at batch_size=1.
		for ( $i = 0; $i < 5; $i++ ) {
			$pid = self::factory()->post->create( [ 'post_status' => 'publish' ] );
			Database::insert_view( $pid, 'post', 'web' );
		}

		ProviderSync::sync();

		// Without per-batch break: 5 calls. With it: exactly 1, then bail.
		$this->assertSame( 1, $count );
	}

	public function test_sync_force_bypasses_breaker(): void {
		$this->register_mock_provider( 100 );

		// Pre-seed a fresh error so the top-level breaker would fire.
		Sync::set_provider_error( 'previous failure' );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync( true );

		// Force bypassed the breaker, so the provider was called and meta
		// was written despite the recent error.
		$this->assertSame( 100, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	public function test_sync_force_bypasses_per_batch_breaker(): void {
		// Mock that fails on every call AND counts invocations. With the
		// per-batch breaker active, only batch 1 would attempt; with force,
		// every batch attempts despite the repeated failures.
		$count = 0;
		$this->register_mock_provider(
			100,
			true,
			1,
			function () use ( &$count ) {
				$count++;
				Sync::set_provider_error( 'simulated batch failure' );
				return null;
			}
		);

		for ( $i = 0; $i < 5; $i++ ) {
			$pid = self::factory()->post->create( [ 'post_status' => 'publish' ] );
			Database::insert_view( $pid, 'post', 'web' );
		}

		ProviderSync::sync( true );

		// Force pushes through every batch — 5 attempts, not 1.
		$this->assertSame( 5, $count );
	}

	/**
	 * A failed provider read must not re-add the app window on top of the
	 * stored trending value.
	 *
	 * `mai_trending` already contains the app count written by the last
	 * successful sync, and `$app_trending` is an absolute count over the whole
	 * window rather than a delta, so adding it to the stored value compounds on
	 * every failed run. At a 15-minute cron that is ~96 inflations a day for as
	 * long as the provider stays down.
	 *
	 * @since 1.3.4
	 *
	 * @return void
	 */
	public function test_sync_does_not_inflate_trending_on_provider_failure(): void {
		$this->register_mock_provider( 0, true, 50, function () { return null; } );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		// Stands in for a previous successful sync of 47 web + 3 app.
		update_post_meta( $post_id, 'mai_trending', 50 );

		// The same three app rows are still inside the trending window.
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );

		// A web row queues the object for this sync.
		Database::insert_view( $post_id, 'post', 'web' );

		ProviderSync::sync();

		$this->assertSame( '50', get_post_meta( $post_id, 'mai_trending', true ) );
	}

	/**
	 * A failed provider read must not wipe a post type archive's trending count.
	 *
	 * The meta branch guards its web writes behind `null !== $web_total`, but the
	 * option branch computes `( $web_trending ?? 0 ) + $app_trending`, so a failed
	 * read coalesces the unknown web portion to 0 and persists it. On a site with
	 * no app traffic that zeroes the archive outright.
	 *
	 * @since 1.3.4
	 *
	 * @return void
	 */
	public function test_sync_preserves_post_type_trending_on_provider_failure(): void {
		register_post_type( 'mai_doc', [ 'public' => true, 'has_archive' => true ] );

		$this->register_mock_provider( 0, true, 50, function () { return null; } );

		update_option( 'mai_analytics_post_type_trending', [ 'mai_doc' => 42 ] );

		Database::insert_view( 0, 'post_type', 'web', 'mai_doc' );

		ProviderSync::sync();

		$trending = get_option( 'mai_analytics_post_type_trending', [] );

		$this->assertSame( 42, $trending['mai_doc'] ?? null );
	}

	/**
	 * Warm shares process_batch()'s merge logic, so it shares the inflation bug.
	 *
	 * @since 1.3.4
	 *
	 * @return void
	 */
	public function test_warm_does_not_inflate_trending_on_provider_failure(): void {
		$this->register_mock_provider( 0, true, 50, function () { return null; } );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		update_post_meta( $post_id, 'mai_trending', 50 );

		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );

		$this->drain_warm( ProviderSync::warm( [ 'type' => 'post' ] ) );

		$this->assertSame( '50', get_post_meta( $post_id, 'mai_trending', true ) );
	}

	/**
	 * A run that stops before every batch still counts the app views of the
	 * objects it didn't reach, once. The breaker stops this run. The ten-minute
	 * cap takes the same path out of the loop.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_stopped_run_counts_unreached_app_views_once(): void {
		$calls = 0;

		// batch_size 1: each post is its own batch. The first provider call
		// fails and trips the breaker, so the run stops after one batch.
		$this->register_mock_provider( 10, true, 1, function ( $paths, $windows ) use ( &$calls ) {
			if ( 0 === $calls++ ) {
				Sync::set_provider_error( 'simulated batch failure' );
				return null;
			}

			return array_fill_keys( $paths, array_fill_keys( array_keys( $windows ), 10 ) );
		} );

		register_post_type( 'mai_doc', [ 'public' => true, 'has_archive' => true ] );

		$posts = self::factory()->post->create_many( 3, [ 'post_status' => 'publish' ] );

		foreach ( $posts as $post_id ) {
			Database::insert_view( $post_id, 'post', 'app' );
			Database::insert_view( $post_id, 'post', 'app' );
			Database::insert_view( $post_id, 'post', 'web' );
		}

		// An archive sorts first (object_id 0), so it is the one batch reached.
		Database::insert_view( 0, 'post_type', 'app', 'mai_doc' );
		Database::insert_view( 0, 'post_type', 'web', 'mai_doc' );

		ProviderSync::sync();

		$this->assertSame( 1, $calls, 'The run stopped after its first batch.' );

		foreach ( $posts as $post_id ) {
			$this->assertSame( 2, (int) get_post_meta( $post_id, 'mai_views_app', true ) );
			$this->assertSame( 2, (int) get_post_meta( $post_id, 'mai_views', true ) );
		}

		$this->assertSame( 1, get_option( 'mai_analytics_post_type_views_app' )['mai_doc'] ?? null );

		// The next run reaches every post. Their app views are not counted again.
		Sync::clear_provider_error();

		// A minute on, past the boundary the first run wrote in this same second.
		global $wpdb;

		foreach ( $posts as $post_id ) {
			$wpdb->insert( Database::get_table_name(), [
				'object_id'   => $post_id,
				'object_type' => 'post',
				'object_key'  => '',
				'viewed_at'   => gmdate( 'Y-m-d H:i:s', time() + MINUTE_IN_SECONDS ),
				'source'      => 'web',
			] );
		}

		ProviderSync::sync();

		foreach ( $posts as $post_id ) {
			$this->assertSame( 2, (int) get_post_meta( $post_id, 'mai_views_app', true ) );
			$this->assertSame( 10, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
		}

		$this->assertSame( 1, get_option( 'mai_analytics_post_type_views_app' )['mai_doc'] ?? null );
	}

	/**
	 * Registers a provider whose batches fail while `$failing` is true, setting
	 * the provider error as a real provider does, and records the paths asked.
	 *
	 * @param bool  $failing Whether the next calls fail. Read on every call.
	 * @param array $asked   Every path asked, in order.
	 * @param int   $size    The provider's batch size.
	 *
	 * @return void
	 */
	private function register_switchable_provider( bool &$failing, array &$asked, int $size = 50 ): void {
		$this->register_mock_provider( 10, true, $size, function ( $paths, $windows ) use ( &$failing, &$asked ) {
			array_push( $asked, ...$paths );

			if ( $failing ) {
				Sync::set_provider_error( 'simulated batch failure' );
				return null;
			}

			Sync::clear_provider_error();

			return array_fill_keys( $paths, array_fill_keys( array_keys( $windows ), 10 ) );
		} );
	}

	/**
	 * Stores a list of unreached objects straight in the option.
	 *
	 * @param array $entries Entries as [ object_type, object_id, object_key ].
	 *
	 * @return void
	 */
	private function store_unreached( array $entries ): void {
		update_option( ProviderSync::UNREACHED_OPTION, $entries, false );
	}

	/**
	 * A stopped run lists every object it did not sync: the one whose batch
	 * failed and the ones it never reached. The boundary still moves past their
	 * buffer rows, so without the list nothing would sync them again.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_stopped_run_lists_the_objects_it_did_not_sync(): void {
		$failing = true;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked, 1 );

		$posts = self::factory()->post->create_many( 3, [ 'post_status' => 'publish' ] );
		sort( $posts );

		foreach ( $posts as $post_id ) {
			Database::insert_view( $post_id, 'post', 'web' );
		}

		ProviderSync::sync();

		$this->assertCount( 1, $asked, 'The run stopped after its first batch.' );
		$this->assertSame(
			array_map( fn( $id ) => [ 'post', $id, '' ], $posts ),
			ProviderSync::unreached_objects()
		);
		$this->assertNotFalse( wp_next_scheduled( ProviderSync::CATCHUP_HOOK ) );
	}

	/**
	 * A run whose batch failed books the catchup for after the backoff, as the
	 * breaker path does, not for a minute out, when the breaker would refuse it.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_failed_batch_books_the_catchup_after_the_backoff(): void {
		$failing = true;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked );

		Database::insert_view( self::factory()->post->create( [ 'post_status' => 'publish' ] ), 'post', 'web' );

		$before = time();
		ProviderSync::sync();

		$at = wp_next_scheduled( ProviderSync::CATCHUP_HOOK );

		$this->assertNotFalse( $at );
		$this->assertGreaterThanOrEqual( $before + 5 * MINUTE_IN_SECONDS, $at, 'The catchup waits out the 5-minute backoff.' );
		$this->assertLessThanOrEqual( time() + 5 * MINUTE_IN_SECONDS + 60, $at );
	}

	/**
	 * With no fresh provider error, the catchup is still a minute out.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_capped_list_books_the_catchup_a_minute_out(): void {
		$failing = false;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked );

		// One listed item past the cap stays listed with no error on file.
		$many = self::factory()->post->create_many( ProviderSync::UNREACHED_PER_RUN + 1, [ 'post_status' => 'publish' ] );
		$this->store_unreached( array_map( fn( $id ) => [ 'post', $id, '' ], $many ) );

		$before = time();
		ProviderSync::sync();
		$at = wp_next_scheduled( ProviderSync::CATCHUP_HOOK );

		$this->assertGreaterThanOrEqual( $before + 60, $at );
		$this->assertLessThan( $before + 5 * MINUTE_IN_SECONDS, $at );
	}

	/**
	 * The catchup syncs the listed objects with no new view of them, and the
	 * list is gone once each synced.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_catchup_syncs_listed_objects_without_new_views(): void {
		$failing = true;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked, 1 );

		$posts = self::factory()->post->create_many( 3, [ 'post_status' => 'publish' ] );

		foreach ( $posts as $post_id ) {
			Database::insert_view( $post_id, 'post', 'web' );
		}

		ProviderSync::sync();

		$failing = false;
		Sync::clear_provider_error();
		wp_clear_scheduled_hook( ProviderSync::CATCHUP_HOOK );

		ProviderSync::sync();

		foreach ( $posts as $post_id ) {
			$this->assertSame( 10, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
		}

		$this->assertSame( [], ProviderSync::unreached_objects() );
		$this->assertFalse( get_option( ProviderSync::UNREACHED_OPTION ) );
		$this->assertFalse( wp_next_scheduled( ProviderSync::CATCHUP_HOOK ) );
	}

	/**
	 * A listed object stays listed until a sync of it succeeds.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_listed_object_stays_until_its_sync_succeeds(): void {
		$failing = true;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->store_unreached( [ [ 'post', $post_id, '' ] ] );

		ProviderSync::sync();

		$this->assertCount( 1, $asked );
		$this->assertSame( [ [ 'post', $post_id, '' ] ], ProviderSync::unreached_objects() );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_web' ) );

		$failing = false;
		Sync::clear_provider_error();
		ProviderSync::sync();

		$this->assertSame( 10, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
		$this->assertSame( [], ProviderSync::unreached_objects() );
	}

	/**
	 * An object deleted since it was listed has nothing left to sync, so it
	 * leaves the list instead of waiting there for good.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_listed_object_that_no_longer_exists_leaves_the_list(): void {
		$failing = false;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked );

		$this->store_unreached( [ [ 'post', 999999999, '' ] ] );

		ProviderSync::sync();

		$this->assertSame( [], ProviderSync::unreached_objects() );
	}

	/**
	 * A list that cannot be read stops the run with nothing changed, as a
	 * failed buffer read does. It never reads as "nothing to do".
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_failed_read_of_the_list_does_nothing(): void {
		global $wpdb;

		$failing = false;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked );

		$listed = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$queued = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$this->store_unreached( [ [ 'post', $listed, '' ] ] );
		Database::insert_view( $queued, 'post', 'web' );

		$previous = time() - HOUR_IN_SECONDS;
		update_option( 'mai_analytics_provider_last_sync', $previous, false );

		$suppressed = $wpdb->suppress_errors( true );
		$options    = $wpdb->options;
		$break      = function ( $query ) use ( $options ) {
			if ( str_contains( $query, 'SELECT option_value' ) && str_contains( $query, ProviderSync::UNREACHED_OPTION ) ) {
				return str_replace( $options, 'mai_analytics_missing_table', $query );
			}

			return $query;
		};

		add_filter( 'query', $break );

		try {
			$result = ProviderSync::sync();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertSame( \Mai\Analytics\ErrorCode::DatabaseError, $result );
		$this->assertSame( [], $asked, 'Nothing was asked of the provider.' );
		$this->assertSame( $previous, (int) get_option( 'mai_analytics_provider_last_sync' ) );
		$this->assertSame( [ [ 'post', $listed, '' ] ], ProviderSync::unreached_objects() );
		$this->assertFalse( metadata_exists( 'post', $queued, 'mai_views_web' ) );
	}

	/**
	 * A stored value that is not a list is a failed read too.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_list_that_is_not_a_list_does_nothing(): void {
		$failing = false;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked );

		update_option( ProviderSync::UNREACHED_OPTION, 'not a list', false );
		Database::insert_view( self::factory()->post->create( [ 'post_status' => 'publish' ] ), 'post', 'web' );

		$this->assertNull( ProviderSync::unreached_objects() );
		$this->assertSame( \Mai\Analytics\ErrorCode::DatabaseError, ProviderSync::sync() );
		$this->assertSame( [], $asked );
	}

	/**
	 * One run takes at most UNREACHED_PER_RUN listed objects. The rest stay
	 * listed, and a catchup is scheduled for them.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_one_run_takes_at_most_the_cap_from_the_list(): void {
		$failing = false;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked, 100 );

		$posts = self::factory()->post->create_many( ProviderSync::UNREACHED_PER_RUN + 3, [ 'post_status' => 'publish' ] );
		sort( $posts );
		$this->store_unreached( array_map( fn( $id ) => [ 'post', $id, '' ], $posts ) );

		ProviderSync::sync();

		$this->assertCount( ProviderSync::UNREACHED_PER_RUN, $asked );
		$this->assertSame(
			array_map( fn( $id ) => [ 'post', $id, '' ], array_slice( $posts, ProviderSync::UNREACHED_PER_RUN ) ),
			ProviderSync::unreached_objects()
		);
		$this->assertNotFalse( wp_next_scheduled( ProviderSync::CATCHUP_HOOK ) );
	}

	/**
	 * The provider sync prunes web rows past retention, not only app rows, so
	 * no row outlives retention in provider mode.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_provider_sync_prunes_web_rows_past_retention(): void {
		global $wpdb;

		$failing = false;
		$asked   = [];
		$this->register_switchable_provider( $failing, $asked );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		update_option( 'mai_analytics_provider_last_sync', time() - MINUTE_IN_SECONDS, false );

		$wpdb->insert( Database::get_table_name(), [
			'object_id'   => $post_id,
			'object_type' => 'post',
			'object_key'  => '',
			'viewed_at'   => gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ),
			'source'      => 'web',
		] );

		ProviderSync::sync();

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Database::get_table_name() . ' WHERE object_id = %d', $post_id ) ) );
	}

	/**
	 * The catchup event runs a provider sync. Its callback pointed at a method
	 * that did not exist from 1.1.1 to 1.3.7, so every catchup fataled.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_catchup_event_runs_a_provider_sync(): void {
		$this->register_mock_provider( 10 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'web' );

		$this->assertNotFalse( has_action( ProviderSync::CATCHUP_HOOK ) );

		do_action( ProviderSync::CATCHUP_HOOK );

		$this->assertSame( 10, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	public function test_catchup_event_does_nothing_in_self_hosted_mode(): void {
		update_option( 'mai_analytics_settings', [ 'data_source' => 'self_hosted' ] );
		Database::insert_view( self::factory()->post->create( [ 'post_status' => 'publish' ] ), 'post', 'web' );

		do_action( ProviderSync::CATCHUP_HOOK );

		$this->assertFalse( get_option( 'mai_analytics_provider_last_sync' ) );
	}

	/**
	 * Runs a callback while every buffer query that contains `$marker` fails.
	 *
	 * @param string   $marker   Text that picks out the query to break.
	 * @param callable $callback What to run.
	 *
	 * @return void
	 */
	private function with_failing_buffer_query( string $marker, callable $callback ): void {
		global $wpdb;

		$table      = Database::get_table_name();
		$suppressed = $wpdb->suppress_errors( true );
		$break      = function ( $query ) use ( $table, $marker ) {
			if ( str_contains( $query, $marker ) && str_contains( $query, $table ) ) {
				return str_replace( $table, 'mai_analytics_missing_table', $query );
			}

			return $query;
		};

		add_filter( 'query', $break );

		try {
			$callback();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * A read of the buffer that fails stops the sync with nothing written and
	 * the last sync time put back, so the views are counted on the next run.
	 *
	 * @since 1.4.0
	 *
	 * @param string $marker Text that picks out the query to break.
	 *
	 * @dataProvider failing_reads
	 *
	 * @return void
	 */
	public function test_failed_buffer_read_counts_app_views_next_run( string $marker ): void {
		$this->register_mock_provider( 10 );

		$post_id  = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$previous = time() - HOUR_IN_SECONDS;

		update_option( 'mai_analytics_provider_last_sync', $previous, false );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'web' );

		$this->with_failing_buffer_query( $marker, fn() => ProviderSync::sync() );

		$this->assertSame( $previous, (int) get_option( 'mai_analytics_provider_last_sync' ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_app' ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_web' ) );

		// The lock stays for a while, so a retry right away does nothing.
		$this->assertNotFalse( get_transient( 'mai_analytics_provider_syncing' ) );
		ProviderSync::sync();
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_app' ) );

		delete_transient( 'mai_analytics_provider_syncing' );
		ProviderSync::sync();

		$this->assertSame( 2, (int) get_post_meta( $post_id, 'mai_views_app', true ) );
		$this->assertSame( 10, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
	}

	/**
	 * The two reads made before anything is written.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function failing_reads(): array {
		return [
			'queued objects' => [ 'SELECT DISTINCT object_id, object_type, object_key' ],
			'new app views'  => [ 'AS app_new' ],
		];
	}

	public function test_failed_read_with_no_previous_sync_leaves_no_boundary(): void {
		$this->register_mock_provider( 10 );
		Database::insert_view( self::factory()->post->create( [ 'post_status' => 'publish' ] ), 'post', 'web' );

		$this->with_failing_buffer_query( 'AS app_new', fn() => ProviderSync::sync() );

		$this->assertFalse( get_option( 'mai_analytics_provider_last_sync' ) );
	}

	public function test_app_views_after_the_start_wait_for_the_next_run(): void {
		global $wpdb;

		$this->register_mock_provider( 0 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'web' );

		// Stands in for a view saved while the run was going: after its start.
		$wpdb->insert( Database::get_table_name(), [
			'object_id'   => $post_id,
			'object_type' => 'post',
			'object_key'  => '',
			'viewed_at'   => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
			'source'      => 'app',
		] );

		ProviderSync::sync();

		$this->assertSame( 1, (int) get_post_meta( $post_id, 'mai_views_app', true ) );
	}

	/**
	 * A failed count of app views in the trending window keeps the stored
	 * trending, in sync and in warm, instead of writing the web count alone.
	 *
	 * @since 1.4.0
	 *
	 * @return void
	 */
	public function test_failed_app_trending_count_keeps_trending(): void {
		$this->register_mock_provider( 10 );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, 'mai_trending', 50 );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'web' );

		$this->with_failing_buffer_query( 'SELECT COUNT(*)', fn() => ProviderSync::sync() );

		$this->assertSame( '50', get_post_meta( $post_id, 'mai_trending', true ) );
		$this->assertSame( 10, (int) get_post_meta( $post_id, 'mai_views_web', true ) );

		// Its trending is stale, so it isn't stamped as synced, and warm still picks it up.
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_synced_at' ) );

		$updated = 0;

		$this->with_failing_buffer_query( 'SELECT COUNT(*)', function () use ( &$updated ) {
			foreach ( ProviderSync::warm( [ 'type' => 'post', 'force' => true ] ) as $progress ) {
				$updated += (int) ( $progress['updated'] ?? 0 );
			}
		} );

		$this->assertSame( '50', get_post_meta( $post_id, 'mai_trending', true ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views_synced_at' ) );
		$this->assertSame( 0, $updated );
	}

	/**
	 * Warm shares the option branch too, so it shares the zeroing bug.
	 *
	 * @since 1.3.4
	 *
	 * @return void
	 */
	public function test_warm_preserves_post_type_trending_on_provider_failure(): void {
		register_post_type( 'mai_doc', [ 'public' => true, 'has_archive' => true ] );

		$this->register_mock_provider( 0, true, 50, function () { return null; } );

		update_option( 'mai_analytics_post_type_trending', [ 'mai_doc' => 42 ] );

		$this->drain_warm( ProviderSync::warm( [ 'type' => 'archive', 'post_type' => 'mai_doc' ] ) );

		$trending = get_option( 'mai_analytics_post_type_trending', [] );

		$this->assertSame( 42, $trending['mai_doc'] ?? null );
	}
}
