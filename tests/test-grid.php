<?php

use Mai\Analytics\Cron;
use Mai\Analytics\MaiGrid;

// Mai Engine isn't loaded here. This stands in for its mai_get_version(), and gives
// the version a test puts in $GLOBALS['mai_test_engine_version'], or '' when unset.
if ( ! function_exists( 'mai_get_version' ) ) {
	function mai_get_version() {
		return $GLOBALS['mai_test_engine_version'] ?? '';
	}
}

/**
 * MaiGrid with the Mai Engine version set by the test, since Mai Engine isn't loaded here.
 */
class Test_Grid_Engine_Version extends MaiGrid {

	public ?string $version = '2.41.0';

	protected function engine_version(): ?string {
		return $this->version;
	}
}

class Test_Grid extends WP_UnitTestCase {

	private MaiGrid $grid;

	private Test_Grid_Engine_Version $lifetime;

	public function setUp(): void {
		parent::setUp();
		Cron::add_schedule_filter();
		$this->grid     = new MaiGrid();
		$this->lifetime = new Test_Grid_Engine_Version();
		wp_schedule_event( time(), 'mai_analytics_15min', 'mai_analytics_cron_sync' );
	}

	public function tearDown(): void {
		unset( $GLOBALS['mai_test_engine_version'] );
		delete_option( 'mai_analytics_settings' );
		wp_clear_scheduled_hook( 'mai_analytics_cron_sync' );
		parent::tearDown();
	}

	public function test_trending_choice_added(): void {
		$field = [ 'choices' => [ 'date' => 'Date' ] ];
		set_current_screen( 'edit-post' );

		$result = $this->grid->add_trending_choice( $field );

		$this->assertArrayHasKey( 'trending', $result['choices'] );
		$this->assertStringContainsString( 'Mai Analytics', $result['choices']['trending'] );
	}

	public function test_views_choice_added_first(): void {
		$field = [ 'choices' => [ 'date' => 'Date' ] ];
		set_current_screen( 'edit-post' );

		$result = $this->grid->add_views_choice( $field );
		$keys   = array_keys( $result['choices'] );

		$this->assertEquals( 'views', $keys[0] );
	}

	public function test_query_modified_for_trending(): void {
		$result = $this->grid->handle_query( [], [ 'query_by' => 'trending' ] );

		$this->assertEquals( 'mai_trending', $result['meta_key'] );
		$this->assertEquals( 'meta_value_num', $result['orderby'] );
		$this->assertEquals( 'DESC', $result['order'] );
	}

	public function test_query_modified_for_views(): void {
		$result = $this->grid->handle_query( [], [ 'orderby' => 'views' ] );

		$this->assertEquals( 'mai_views', $result['meta_key'] );
		$this->assertEquals( 'meta_value_num', $result['orderby'] );
	}

	public function test_query_unmodified_for_other(): void {
		$result = $this->grid->handle_query( [ 'orderby' => 'date' ], [ 'orderby' => 'date' ] );

		$this->assertArrayNotHasKey( 'meta_key', $result );
	}

	public function test_lifetime_trending_uses_sync_interval(): void {
		$this->assertSame( 900, $this->lifetime->cache_lifetime( 14400, [ 'meta_key' => 'mai_trending' ] ) );
	}

	public function test_lifetime_views_unchanged(): void {
		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, [ 'meta_key' => 'mai_views' ] ) );
	}

	public function test_lifetime_other_meta_key_and_none_unchanged(): void {
		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, [ 'meta_key' => '_thumbnail_id' ] ) );
		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, [ 'post_type' => 'post' ] ) );
	}

	public function test_lifetime_keeps_shorter_incoming(): void {
		$this->assertSame( 600, $this->lifetime->cache_lifetime( 600, [ 'meta_key' => 'mai_trending' ] ) );
	}

	public function test_lifetime_no_soft_deadline_gets_interval(): void {
		$this->assertSame( 900, $this->lifetime->cache_lifetime( 0, [ 'meta_key' => 'mai_trending' ] ) );
		$this->assertSame( 900, $this->lifetime->cache_lifetime( -1, [ 'meta_key' => 'mai_trending' ] ) );
	}

	public function test_lifetime_follows_changed_schedule(): void {
		$this->set_schedule_interval( 1800 );

		$this->assertSame( 1800, $this->lifetime->cache_lifetime( 14400, [ 'meta_key' => 'mai_trending' ] ) );
	}

	public function test_lifetime_fallback_when_not_scheduled(): void {
		$this->set_schedule_interval( 1800 );
		wp_clear_scheduled_hook( 'mai_analytics_cron_sync' );

		$this->assertSame( 900, $this->lifetime->cache_lifetime( 14400, [ 'meta_key' => 'mai_trending' ] ) );
	}

	public function test_lifetime_uses_saved_interval_when_schedule_gone(): void {
		wp_clear_scheduled_hook( 'mai_analytics_cron_sync' );

		$crons = _get_cron_array();
		$crons[ time() + 60 ]['mai_analytics_cron_sync'][ md5( serialize( [] ) ) ] = [
			'schedule' => 'mai_test_gone',
			'args'     => [],
			'interval' => 1800,
		];
		ksort( $crons );
		_set_cron_array( $crons );

		$this->assertSame( 1800, $this->lifetime->cache_lifetime( 14400, [ 'meta_key' => 'mai_trending' ] ) );
	}

	public function test_lifetime_unchanged_when_tracking_disabled(): void {
		update_option( 'mai_analytics_settings', [ 'data_source' => 'disabled' ] );

		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, [ 'meta_key' => 'mai_trending' ] ) );
	}

	public function test_lifetime_needs_engine_2_41(): void {
		$vars = [ 'meta_key' => 'mai_trending' ];

		$this->lifetime->version = '2.40.0';
		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, $vars ) );

		$this->lifetime->version = null;
		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, $vars ) );

		$this->lifetime->version = '2.41.0-beta.5';
		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, $vars ) );

		$this->lifetime->version = '2.42.0-beta.2';
		$this->assertSame( 900, $this->lifetime->cache_lifetime( 14400, $vars ) );
	}

	public function test_lifetime_casts_its_input(): void {
		$this->assertSame( 900, $this->lifetime->cache_lifetime( '14400', [ 'meta_key' => 'mai_trending' ] ) );
		$this->assertSame( 14400, $this->lifetime->cache_lifetime( 14400, 'not an array' ) );
	}

	public function test_lifetime_reads_mai_engine_version(): void {
		$grid = new MaiGrid();
		$vars = [ 'meta_key' => 'mai_trending' ];

		$GLOBALS['mai_test_engine_version'] = '2.41.0';
		$this->assertSame( 900, $grid->cache_lifetime( 14400, $vars ) );

		$GLOBALS['mai_test_engine_version'] = '2.40.0';
		$this->assertSame( 14400, $grid->cache_lifetime( 14400, $vars ) );
	}

	public function test_lifetime_matches_the_query_handle_query_builds(): void {
		$GLOBALS['mai_test_engine_version'] = '2.41.0';

		$trending = $this->grid->handle_query( [ 'post_type' => [ 'post' ] ], [ 'query_by' => 'trending' ] );
		$views    = $this->grid->handle_query( [ 'post_type' => [ 'post' ] ], [ 'orderby' => 'views' ] );

		$this->assertSame( 900, apply_filters( 'mai_query_cache_ttl', 14400, $trending ) );
		$this->assertSame( 14400, apply_filters( 'mai_query_cache_ttl', 14400, $views ) );
	}

	public function test_lifetime_filter_registered(): void {
		global $wp_filter;

		$grid     = new MaiGrid();
		$callback = [ $grid, 'cache_lifetime' ];

		$this->assertSame( 10, has_filter( 'mai_query_cache_ttl', $callback ) );

		$id = _wp_filter_build_unique_id( 'mai_query_cache_ttl', $callback, 10 );

		$this->assertSame( 2, $wp_filter['mai_query_cache_ttl']->callbacks[10][ $id ]['accepted_args'] );
	}

	public function test_loop_order_args_views_follows_the_direction(): void {
		$this->assertSame(
			[
				'meta_key' => 'mai_views',
				'orderby'  => [ 'meta_value_num' => 'DESC' ],
			],
			MaiGrid::loop_order_args( [], 'mai_views', 'desc' )
		);

		$this->assertSame(
			[
				'meta_key' => 'mai_views',
				'orderby'  => [ 'meta_value_num' => 'ASC' ],
			],
			MaiGrid::loop_order_args( [], 'mai_views', 'asc' )
		);
	}

	public function test_loop_order_args_trending_is_always_descending(): void {
		$this->assertSame(
			[
				'meta_key' => 'mai_trending',
				'orderby'  => [ 'meta_value_num' => 'DESC' ],
			],
			MaiGrid::loop_order_args( [], 'mai_trending', 'desc', true )
		);

		$this->assertSame(
			[
				'meta_key' => 'mai_trending',
				'orderby'  => [ 'meta_value_num' => 'DESC' ],
			],
			MaiGrid::loop_order_args( [], 'mai_trending', 'asc', true )
		);
	}

	public function test_loop_order_args_keeps_other_args(): void {
		$args = MaiGrid::loop_order_args( [ 'post_type' => 'post', 'orderby' => [ 'date' => 'DESC' ] ], 'mai_views', 'asc' );

		$this->assertSame( 'post', $args['post_type'] );
		$this->assertSame( [ 'meta_value_num' => 'ASC' ], $args['orderby'] );
	}

	public function test_registers_on_the_query_loop_init_hook(): void {
		$this->assertNotFalse( has_action( 'mai_query_loop_init', [ $this->grid, 'register_loop_orders' ] ) );
	}

	public function test_register_loop_orders_does_nothing_without_query_loop(): void {
		// Mai Query Loop isn't loaded here, so the guard must stop it before it touches the class.
		$this->grid->register_loop_orders( new stdClass() );

		$this->assertFalse( class_exists( 'Mai\QueryLoop\Orders\CallbackOrder' ) );
	}

	/**
	 * Changes the sync schedule's interval, as a site could through cron_schedules.
	 *
	 * @param int $interval The interval in seconds.
	 *
	 * @return void
	 */
	private function set_schedule_interval( int $interval ): void {
		add_filter(
			'cron_schedules',
			function ( array $schedules ) use ( $interval ): array {
				$schedules['mai_analytics_15min']['interval'] = $interval;
				return $schedules;
			},
			20
		);
	}
}
