<?php

namespace Mai\Analytics;

class MaiGrid {

	/**
	 * The trending grid lifetime in seconds when the sync's interval can't be found,
	 * such as when it isn't scheduled.
	 * It is 15 minutes, the sync's own schedule (`src/Cron.php`, `add_schedule()`).
	 *
	 * @since 1.4.2
	 */
	private const FALLBACK_LIFETIME = 900;

	/**
	 * Registers ACF field modifications and query filters for Mai Grid integration.
	 */
	public function __construct() {
		// Mai Post Grid.
		add_filter( 'acf/load_field/key=mai_grid_block_query_by',                 [ $this, 'add_trending_choice' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_posts_orderby',            [ $this, 'add_views_choice' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_post_taxonomies',          [ $this, 'add_show_conditional_logic' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_post_taxonomies_relation', [ $this, 'add_show_conditional_logic' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_posts_orderby',            [ $this, 'add_hide_conditional_logic' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_posts_order',              [ $this, 'add_hide_conditional_logic' ] );

		// Mai Tax Grid.
		add_filter( 'acf/load_field/key=mai_grid_block_tax_query_by',  [ $this, 'add_trending_choice' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_tax_orderby',   [ $this, 'add_views_choice' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_tax_orderby',   [ $this, 'add_hide_conditional_logic' ] );
		add_filter( 'acf/load_field/key=mai_grid_block_tax_order',     [ $this, 'add_hide_conditional_logic' ] );

		// Query modifications (priority 30, after Mai Trending Post at 20).
		add_filter( 'mai_post_grid_query_args', [ $this, 'handle_query' ], 30, 2 );
		add_filter( 'mai_term_grid_query_args', [ $this, 'handle_query' ], 30, 2 );

		// Mai Engine's grid cache: trending grids refresh with the sync.
		add_filter( 'mai_query_cache_ttl', [ $this, 'cache_lifetime' ], 10, 2 );

		// Mai Query Loop's orders, for converted grids sorted by views or trending.
		add_action( 'mai_query_loop_init', [ $this, 'register_loop_orders' ] );
	}

	/**
	 * Registers the Views and Trending orders with Mai Query Loop.
	 *
	 * Runs on `mai_query_loop_init`, which is after `init`, so the labels translate then.
	 *
	 * @since TBD
	 *
	 * @param \Mai\QueryLoop\Registries $registries Mai Query Loop's filter types and orders.
	 *
	 * @return void
	 */
	public function register_loop_orders( $registries ): void {
		if ( ! class_exists( 'Mai\QueryLoop\Orders\CallbackOrder' ) ) {
			return;
		}

		$registries->orders()->register(
			new \Mai\QueryLoop\Orders\CallbackOrder(
				key: 'mai-analytics/views',
				label: __( 'Views', 'mai-analytics' ),
				apply: fn( array $args, \Mai\QueryLoop\Order $order, \Mai\QueryLoop\Context $context ): array => self::loop_order_args( $args, 'mai_views', $order->direction ),
			)
		);

		$registries->orders()->register(
			new \Mai\QueryLoop\Orders\CallbackOrder(
				key: 'mai-analytics/trending',
				label: __( 'Trending', 'mai-analytics' ),
				apply: fn( array $args, \Mai\QueryLoop\Order $order, \Mai\QueryLoop\Context $context ): array => self::loop_order_args( $args, 'mai_trending', $order->direction, true ),
			)
		);
	}

	/**
	 * Adds the views or trending order to a Mai Query Loop's query args.
	 *
	 * Matches what `handle_query()` sets for Mai Post Grid. Views follows the loop's
	 * direction. Trending is always descending, whatever the direction.
	 *
	 * @since TBD
	 *
	 * @param array  $args        The query args so far.
	 * @param string $meta_key    The meta key to order by, `mai_views` or `mai_trending`.
	 * @param string $direction   The loop's direction, `asc` or `desc`.
	 * @param bool   $always_desc Whether to order descending whatever the direction.
	 *
	 * @return array The query args with `meta_key` and `orderby` set.
	 */
	public static function loop_order_args( array $args, string $meta_key, string $direction, bool $always_desc = false ): array {
		$args['meta_key'] = $meta_key;
		$args['orderby']  = [ 'meta_value_num' => $always_desc || 'desc' === strtolower( $direction ) ? 'DESC' : 'ASC' ];

		return $args;
	}

	/**
	 * Adds "Trending (Mai Analytics)" as a "Get Entries By" choice.
	 *
	 * @param array $field The ACF field configuration.
	 *
	 * @return array The modified field with the trending choice added.
	 */
	public function add_trending_choice( array $field ): array {
		if ( ! is_admin() ) {
			return $field;
		}

		$field['choices']['trending'] = __( 'Trending', 'mai-analytics' ) . ' (Mai Analytics)';

		return $field;
	}

	/**
	 * Adds "Views (Mai Analytics)" as an "Order By" choice.
	 *
	 * @param array $field The ACF field configuration.
	 *
	 * @return array The modified field with the views choice added.
	 */
	public function add_views_choice( array $field ): array {
		if ( ! is_admin() ) {
			return $field;
		}

		$field['choices'] = array_merge(
			[ 'views' => __( 'Views', 'mai-analytics' ) . ' (Mai Analytics)' ],
			$field['choices']
		);

		return $field;
	}

	/**
	 * Adds conditional logic to show taxonomy fields when trending is selected.
	 *
	 * @param array $field The ACF field configuration.
	 *
	 * @return array The modified field with additional conditional logic rules.
	 */
	public function add_show_conditional_logic( array $field ): array {
		if ( ! is_admin() || empty( $field['conditional_logic'] ) ) {
			return $field;
		}

		$conditions = [];

		foreach ( $field['conditional_logic'] as $values ) {
			$condition = $values;

			if ( isset( $condition['field'] ) && 'mai_grid_block_query_by' === $condition['field'] ) {
				$condition['value']    = 'trending';
				$condition['operator'] = '==';
			}

			$conditions[] = $condition;
		}

		if ( $conditions ) {
			$field['conditional_logic'] = [ $field['conditional_logic'], $conditions ];
		}

		return $field;
	}

	/**
	 * Adds conditional logic to hide orderby/order when trending is selected.
	 *
	 * @param array $field The ACF field configuration.
	 *
	 * @return array The modified field with hide-when-trending conditional logic.
	 */
	public function add_hide_conditional_logic( array $field ): array {
		if ( ! is_admin() ) {
			return $field;
		}

		$key = str_contains( $field['key'], '_tax_' ) ? 'mai_grid_block_tax_query_by' : 'mai_grid_block_query_by';

		$field['conditional_logic'][] = [
			'field'    => $key,
			'operator' => '!=',
			'value'    => 'trending',
		];

		return $field;
	}

	/**
	 * Modifies Mai Grid query args for views/trending ordering.
	 *
	 * @param array $query_args The existing WP_Query or WP_Term_Query arguments.
	 * @param array $args       The Mai Grid block settings.
	 *
	 * @return array The modified query arguments.
	 */
	public function handle_query( array $query_args, array $args ): array {
		if ( isset( $args['query_by'] ) && 'trending' === $args['query_by'] ) {
			$query_args['meta_key'] = 'mai_trending';
			$query_args['orderby']  = 'meta_value_num';
			$query_args['order']    = 'DESC';
		}

		if ( isset( $args['orderby'] ) && 'views' === $args['orderby'] ) {
			$query_args['meta_key'] = 'mai_views';
			$query_args['orderby']  = 'meta_value_num';
		}

		return $query_args;
	}

	/**
	 * Shortens the cache lifetime of Mai Post Grids set to Trending to the sync interval.
	 *
	 * Mai Engine keeps a grid's list of posts for this many seconds before it rebuilds it.
	 * Its cache doesn't watch meta, so without this a trending grid keeps its order for
	 * up to 4 hours after a sync changes `mai_trending`. Views-sorted grids keep their
	 * lifetime. Only Mai Engine 2.41.0 and later, where the value is a soft lifetime and an
	 * old entry is still served while it is rebuilt. On 2.40.0 it is the entry's expiry.
	 *
	 * @since 1.4.2
	 *
	 * @param mixed $ttl        The lifetime in seconds. 0 or less means no soft deadline.
	 * @param mixed $query_vars The grid's WP_Query vars.
	 *
	 * @return int The lifetime in seconds.
	 */
	public function cache_lifetime( mixed $ttl, mixed $query_vars ): int {
		$ttl = (int) $ttl;

		if ( ! is_array( $query_vars ) || 'mai_trending' !== ( $query_vars['meta_key'] ?? '' ) ) {
			return $ttl;
		}

		if ( 'disabled' === Settings::get( 'data_source' ) ) {
			return $ttl;
		}

		$version = $this->engine_version();

		if ( null === $version || ! version_compare( $version, '2.41.0', '>=' ) ) {
			return $ttl;
		}

		$interval = $this->sync_interval();

		return $ttl < 1 ? $interval : min( $ttl, $interval );
	}

	/**
	 * Gets the interval the sync runs on, in seconds.
	 *
	 * Follows core's order in `wp_reschedule_event()`: the schedule's registered interval,
	 * then the interval saved on the event, then the 15-minute fallback when neither gives
	 * one or no sync is scheduled.
	 *
	 * @since 1.4.2
	 *
	 * @return int The interval in seconds.
	 */
	private function sync_interval(): int {
		$event = wp_get_scheduled_event( 'mai_analytics_cron_sync' );

		if ( ! is_object( $event ) ) {
			return self::FALLBACK_LIFETIME;
		}

		$interval  = 0;
		$schedules = wp_get_schedules();

		if ( is_string( $event->schedule ) && isset( $schedules[ $event->schedule ]['interval'] ) ) {
			$interval = (int) $schedules[ $event->schedule ]['interval'];
		}

		if ( $interval < 1 && isset( $event->interval ) ) {
			$interval = (int) $event->interval;
		}

		return $interval >= 1 ? $interval : self::FALLBACK_LIFETIME;
	}

	/**
	 * Gets the running Mai Engine version.
	 *
	 * @since 1.4.2
	 *
	 * @return string|null The version, or null when Mai Engine isn't active.
	 */
	protected function engine_version(): ?string {
		return function_exists( 'mai_get_version' ) ? (string) mai_get_version() : null;
	}
}
