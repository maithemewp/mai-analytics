<?php

use Mai\Analytics\Database;
use Mai\Analytics\Sync;

class Test_Sync extends WP_UnitTestCase {

	public function setUp(): void {
		parent::setUp();
		Database::create_table();
		delete_option( 'mai_analytics_synced' );
	}

	public function tearDown(): void {
		delete_transient( 'mai_analytics_sync_lock' );
		delete_transient( 'mai_analytics_syncing' );
		parent::tearDown();
	}

	public function test_sync_increments_lifetime_views(): void {
		$post_id = self::factory()->post->create();

		for ( $i = 0; $i < 3; $i++ ) { Database::insert_view( $post_id, 'post' ); }

		Sync::sync();

		$this->assertEquals( 3, (int) get_post_meta( $post_id, 'mai_views', true ) );
	}

	/**
	 * The three reads made before anything is written.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function failing_reads(): array {
		return [
			'new views'      => [ 'COUNT(*) as cnt' ],
			'trending'       => [ 'trending_count' ],
			'older than the window' => [ 'viewed_at <= DATE_SUB' ],
		];
	}

	/**
	 * @dataProvider failing_reads
	 */
	public function test_failed_read_changes_nothing_and_counts_next_run( string $marker ): void {
		global $wpdb;

		$post_id  = self::factory()->post->create();
		$previous = time() - HOUR_IN_SECONDS;

		update_option( 'mai_analytics_synced', $previous, false );
		update_post_meta( $post_id, 'mai_trending', 7 );
		update_option( 'mai_analytics_post_type_trending', [ 'post' => 4 ], false );
		Database::insert_view( $post_id, 'post' );
		Database::insert_view( $post_id, 'post' );

		$table      = Database::get_table_name();
		$suppressed = $wpdb->suppress_errors( true );
		$break      = function ( $query ) use ( $table, $marker ) {
			if ( str_contains( $query, $marker ) ) {
				return str_replace( $table, 'mai_analytics_missing_table', $query );
			}

			return $query;
		};

		add_filter( 'query', $break );
		Sync::sync();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( $previous, (int) get_option( 'mai_analytics_synced' ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views' ) );
		$this->assertSame( '7', get_post_meta( $post_id, 'mai_trending', true ) );
		$this->assertSame( [ 'post' => 4 ], get_option( 'mai_analytics_post_type_trending' ) );

		// The lock stays until it expires, so a retry right away does nothing.
		Sync::sync();
		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_views' ) );

		delete_transient( 'mai_analytics_syncing' );
		Sync::sync();

		$this->assertSame( 2, (int) get_post_meta( $post_id, 'mai_views_web', true ) );
		$this->assertSame( 2, (int) get_post_meta( $post_id, 'mai_trending', true ) );
	}

	public function test_sync_increments_existing_views(): void {
		$post_id = self::factory()->post->create();

		// mai_views is a computed total (max(web+app, trending)), not an
		// independently incremented counter — pre-seed the source of truth.
		update_post_meta( $post_id, 'mai_views_web', 10 );

		Database::insert_view( $post_id, 'post' );
		Sync::sync();

		$this->assertEquals( 11, (int) get_post_meta( $post_id, 'mai_views', true ) );
	}

	public function test_sync_calculates_trending(): void {
		$post_id = self::factory()->post->create();

		for ( $i = 0; $i < 5; $i++ ) { Database::insert_view( $post_id, 'post' ); }

		Sync::sync();

		$this->assertEquals( 5, (int) get_post_meta( $post_id, 'mai_trending', true ) );
	}

	public function test_sync_updates_term_meta(): void {
		$term_id = self::factory()->category->create();

		Database::insert_view( $term_id, 'term' );
		Database::insert_view( $term_id, 'term' );
		Sync::sync();

		$this->assertEquals( 2, (int) get_term_meta( $term_id, 'mai_views', true ) );
		$this->assertEquals( 2, (int) get_term_meta( $term_id, 'mai_trending', true ) );
	}

	public function test_sync_updates_user_meta(): void {
		$user_id = self::factory()->user->create();

		Database::insert_view( $user_id, 'user' );
		Sync::sync();

		$this->assertEquals( 1, (int) get_user_meta( $user_id, 'mai_views', true ) );
	}

	public function test_sync_prunes_old_rows(): void {
		global $wpdb;
		$table   = Database::get_table_name();
		$post_id = self::factory()->post->create();

		$wpdb->insert( $table, [
			'object_id'   => $post_id,
			'object_type' => 'post',
			'viewed_at'   => gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) ),
			'source'      => 'web',
		] );

		Database::insert_view( $post_id, 'post' );
		Sync::sync();

		$this->assertEquals( 1, (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) );
	}

	public function test_sync_updates_synced_option(): void {
		$post_id = self::factory()->post->create();
		Database::insert_view( $post_id, 'post' );

		$before = time();
		Sync::sync();

		$synced = (int) get_option( 'mai_analytics_synced' );
		$this->assertGreaterThanOrEqual( $before, $synced );
	}

	public function test_concurrent_sync_blocked(): void {
		set_transient( 'mai_analytics_syncing', 1, 60 );

		$post_id = self::factory()->post->create();
		Database::insert_view( $post_id, 'post' );
		Sync::sync();

		// Views should NOT be synced because the lock was held.
		$this->assertEquals( 0, (int) get_post_meta( $post_id, 'mai_views', true ) );
	}

	public function test_sync_splits_views_by_source(): void {
		$post_id = self::factory()->post->create();

		// Insert web and app views.
		Database::insert_view( $post_id, 'post', 'web' );
		Database::insert_view( $post_id, 'post', 'web' );
		Database::insert_view( $post_id, 'post', 'web' );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );

		Sync::sync();

		$web   = (int) get_post_meta( $post_id, 'mai_views_web', true );
		$app   = (int) get_post_meta( $post_id, 'mai_views_app', true );
		$total = (int) get_post_meta( $post_id, 'mai_views', true );

		$this->assertEquals( 3, $web );
		$this->assertEquals( 2, $app );
		$this->assertEquals( 5, $total );
	}

	public function test_sync_computes_total_from_web_and_app(): void {
		$post_id = self::factory()->post->create();

		// Pre-set some existing meta from a previous sync.
		update_post_meta( $post_id, 'mai_views_web', 10 );
		update_post_meta( $post_id, 'mai_views_app', 5 );
		update_post_meta( $post_id, 'mai_views', 15 );

		// Insert new views of each source.
		Database::insert_view( $post_id, 'post', 'web' );
		Database::insert_view( $post_id, 'post', 'app' );
		Database::insert_view( $post_id, 'post', 'app' );

		Sync::sync();

		$web   = (int) get_post_meta( $post_id, 'mai_views_web', true );
		$app   = (int) get_post_meta( $post_id, 'mai_views_app', true );
		$total = (int) get_post_meta( $post_id, 'mai_views', true );

		// Web: 10 + 1 = 11, App: 5 + 2 = 7, Total: 11 + 7 = 18.
		$this->assertEquals( 11, $web );
		$this->assertEquals( 7, $app );
		$this->assertEquals( $web + $app, $total );
	}

	public function test_trending_uses_days_not_hours(): void {
		global $wpdb;
		$table   = Database::get_table_name();
		$post_id = self::factory()->post->create();

		// Insert a view 2 days ago (within the default 7-day window).
		$wpdb->insert( $table, [
			'object_id'   => $post_id,
			'object_type' => 'post',
			'object_key'  => '',
			'viewed_at'   => gmdate( 'Y-m-d H:i:s', strtotime( '-2 days' ) ),
			'source'      => 'web',
		] );

		// Insert a view 10 days ago (outside the default 7-day window).
		$wpdb->insert( $table, [
			'object_id'   => $post_id,
			'object_type' => 'post',
			'object_key'  => '',
			'viewed_at'   => gmdate( 'Y-m-d H:i:s', strtotime( '-10 days' ) ),
			'source'      => 'web',
		] );

		// Insert a recent view to also test the current window.
		Database::insert_view( $post_id, 'post', 'web' );

		Sync::sync();

		$trending = (int) get_post_meta( $post_id, 'mai_trending', true );

		// Only the 2-day-old and the current view should count (2 within the 7-day window).
		// The 10-day-old view is outside the window.
		$this->assertEquals( 2, $trending );
	}

	public function test_delete_meta_removes_post_meta(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'mai_trending', 42 );

		\Mai\Analytics\Sync::delete_meta( $post_id, 'post', 'mai_trending' );

		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_trending' ) );
	}

	public function test_self_hosted_decay_deletes_not_zeroes(): void {
		update_option( 'mai_analytics_settings', [ 'data_source' => 'self_hosted' ] );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, 'mai_trending', 20 ); // previously trending

		// A view 10 days ago: outside the 7-day trending window but inside 14-day retention,
		// so the inline decay loop sees it and must delete (not zero) the trending value.
		global $wpdb;
		$table = \Mai\Analytics\Database::get_table_name();
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO $table (object_id, object_type, object_key, source, viewed_at)
			 VALUES (%d, 'post', '', 'web', DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 DAY))",
			$post_id
		) );

		\Mai\Analytics\Sync::sync();

		$this->assertFalse( metadata_exists( 'post', $post_id, 'mai_trending' ) );
	}

	/**
	 * An object of each type, with its meta type.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function meta_types(): array {
		return [
			'post' => [ 'post' ],
			'term' => [ 'term' ],
			'user' => [ 'user' ],
		];
	}

	/**
	 * Makes an object of the given meta type.
	 *
	 * @param string $type 'post', 'term' or 'user'.
	 *
	 * @return int The object ID.
	 */
	private function make_object( string $type ): int {
		return match ( $type ) {
			'post' => self::factory()->post->create(),
			'term' => self::factory()->term->create( [ 'taxonomy' => 'category' ] ),
			'user' => self::factory()->user->create(),
		};
	}

	/**
	 * @dataProvider meta_types
	 */
	public function test_increment_adds_to_the_stored_value_even_when_the_cache_is_empty( string $type ): void {
		$id = $this->make_object( $type );
		add_metadata( $type, $id, 'mai_views_web', 10, true );

		// What core caches for an object when its meta read failed
		// (wp-includes/meta.php, update_meta_cache()).
		wp_cache_set( $id, [], $type . '_meta' );

		Sync::update_meta( $id, $type, 'mai_views_web', 'increment', 5 );

		$this->assertSame( '15', get_metadata( $type, $id, 'mai_views_web', true ) );
		$this->assertCount( 1, get_metadata( $type, $id, 'mai_views_web' ) );
	}

	/**
	 * @dataProvider meta_types
	 */
	public function test_increment_fires_the_updated_meta_action( string $type ): void {
		$id      = $this->make_object( $type );
		$meta_id = add_metadata( $type, $id, 'mai_views_web', 10, true );
		$calls   = [];
		$watch   = function ( $mid, $oid, $key, $value ) use ( &$calls ) {
			$calls[] = [ (int) $mid, (int) $oid, $key, (string) $value ];
		};

		add_action( "updated_{$type}_meta", $watch, 10, 4 );
		Sync::update_meta( $id, $type, 'mai_views_web', 'increment', 5 );
		remove_action( "updated_{$type}_meta", $watch, 10 );

		$this->assertSame( [ [ $meta_id, $id, 'mai_views_web', '15' ] ], $calls );
	}

	/**
	 * @dataProvider meta_types
	 */
	public function test_increment_adds_the_row_when_there_is_none( string $type ): void {
		$id = $this->make_object( $type );

		Sync::update_meta( $id, $type, 'mai_views_app', 'increment', 4 );

		$this->assertSame( '4', get_metadata( $type, $id, 'mai_views_app', true ) );
		$this->assertCount( 1, get_metadata( $type, $id, 'mai_views_app' ) );
	}

	public function test_failed_increment_keeps_the_stored_value(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'mai_views_web', 10 );

		$suppressed = $wpdb->suppress_errors( true );
		$break      = function ( $query ) use ( $wpdb ) {
			if ( str_starts_with( $query, "UPDATE {$wpdb->postmeta} SET meta_value = IF(" ) ) {
				return str_replace( $wpdb->postmeta, 'mai_analytics_missing_table', $query );
			}

			return $query;
		};

		add_filter( 'query', $break );
		Sync::update_meta( $post_id, 'post', 'mai_views_web', 'increment', 5 );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		wp_cache_delete( $post_id, 'post_meta' );

		$this->assertSame( '10', get_post_meta( $post_id, 'mai_views_web', true ) );
		$this->assertCount( 1, get_post_meta( $post_id, 'mai_views_web' ) );
	}

	public function test_recompute_total_keeps_the_total_when_its_read_fails(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'mai_views_web', 100 );
		update_post_meta( $post_id, 'mai_views', 100 );

		$suppressed = $wpdb->suppress_errors( true );
		$break      = function ( $query ) use ( $wpdb ) {
			if ( str_starts_with( $query, "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}" ) ) {
				return str_replace( $wpdb->postmeta, 'mai_analytics_missing_table', $query );
			}

			return $query;
		};

		add_filter( 'query', $break );
		\Mai\Analytics\Stats::recompute_total( $post_id, 'post' );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		// The failed read left nothing cached, so the next read sees the database.
		$this->assertSame( '100', get_post_meta( $post_id, 'mai_views', true ) );
	}

	public function test_sync_keeps_lifetime_views_when_the_meta_cache_is_empty(): void {
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, 'mai_views_web', 100 );
		update_post_meta( $post_id, 'mai_views', 100 );

		for ( $i = 0; $i < 3; $i++ ) { Database::insert_view( $post_id, 'post' ); }

		// What core caches for an object when its meta read failed.
		wp_cache_set( $post_id, [], 'post_meta' );

		Sync::sync();

		$this->assertSame( '103', get_post_meta( $post_id, 'mai_views_web', true ) );
		$this->assertSame( '103', get_post_meta( $post_id, 'mai_views', true ) );
	}
}
