<?php

namespace Mai\Analytics;

class Sync {

	/**
	 * Aggregates buffer table views into meta, recalculates trending, and prunes old rows.
	 *
	 * Views are split by source (web/app) into separate meta keys, with a computed total.
	 * Trending is a single merged key from all sources.
	 *
	 * @since 1.3.8 Returns why the sync did not run, or null when it ran.
	 *
	 * @return ErrorCode|null ErrorCode::Busy when another sync holds the lock,
	 *                        ErrorCode::DatabaseError when a buffer read failed
	 *                        and nothing was changed, or null when it ran.
	 */
	public static function sync(): ?ErrorCode {
		// Prevent concurrent syncs from double-counting.
		if ( get_transient( 'mai_analytics_syncing' ) ) {
			return ErrorCode::Busy;
		}

		set_transient( 'mai_analytics_syncing', 1, 5 * MINUTE_IN_SECONDS );

		// Capture both timestamps once. $last_sync is the previous boundary so
		// the buffer query picks up the right rows. $started_at is written to
		// the option at start AND at finish: writing it at start keeps fallback
		// staleness checks quiet during the run, and writing the SAME value at
		// finish closes the race window where buffer rows inserted during sync
		// would otherwise fall behind a "now-at-finish" boundary and be missed.
		$started_at = time();
		$stored     = get_option( 'mai_analytics_synced', false );
		$last_sync  = (int) $stored;
		update_option( 'mai_analytics_synced', $started_at, false );

		global $wpdb;

		$table          = Database::get_table_name();
		$last_sync_date = $last_sync ? gmdate( 'Y-m-d H:i:s', $last_sync ) : '1970-01-01 00:00:00';
		$trending_days  = Settings::get( 'trending_window' );
		$retention_days = Settings::get( 'retention' );

		// Ensure retention covers the trending window.
		if ( $retention_days < $trending_days ) {
			$retention_days = $trending_days;
		}

		// Every read comes before any write, so a failed read changes nothing.
		// New views since the last sync, by source.
		$new_views = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_id, object_type, object_key, source, COUNT(*) as cnt
				 FROM $table
				 WHERE viewed_at > %s
				 GROUP BY object_id, object_type, object_key, source",
				$last_sync_date
			)
		);

		if ( $wpdb->last_error ) {
			return self::stop_after_read_error( $stored, 'new views', $wpdb->last_error );
		}

		// The trending window (all sources merged).
		$trending = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_id, object_type, object_key, COUNT(*) as trending_count
				 FROM $table
				 WHERE viewed_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)
				 GROUP BY object_id, object_type, object_key",
				$trending_days
			)
		);

		if ( $wpdb->last_error ) {
			return self::stop_after_read_error( $stored, 'the trending window', $wpdb->last_error );
		}

		// Objects with views older than the window, whose trending may need clearing.
		$all_in_buffer = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT object_id, object_type
				 FROM $table
				 WHERE object_type != 'post_type'
				 AND viewed_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)
				 AND viewed_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)",
				$trending_days,
				$retention_days
			)
		);

		if ( $wpdb->last_error ) {
			return self::stop_after_read_error( $stored, 'the views older than the trending window', $wpdb->last_error );
		}

		// 1. Increment lifetime views by source for new views since last sync.
		if ( $new_views ) {
			$pt_views     = get_option( 'mai_analytics_post_type_views', [] );
			$pt_views_web = get_option( 'mai_analytics_post_type_views_web', [] );
			$pt_views_app = get_option( 'mai_analytics_post_type_views_app', [] );

			foreach ( $new_views as $row ) {
				$cnt = (int) $row->cnt;

				if ( 'post_type' === $row->object_type ) {
					$pt_views[ $row->object_key ] = ( $pt_views[ $row->object_key ] ?? 0 ) + $cnt;

					if ( 'app' === $row->source ) {
						$pt_views_app[ $row->object_key ] = ( $pt_views_app[ $row->object_key ] ?? 0 ) + $cnt;
					} else {
						$pt_views_web[ $row->object_key ] = ( $pt_views_web[ $row->object_key ] ?? 0 ) + $cnt;
					}
				} else {
					// Increment source-specific meta, routed through the Stats store.
					if ( 'app' === $row->source ) {
						Stats::add_app( (int) $row->object_id, $row->object_type, $cnt );
					} else {
						Stats::add_web( (int) $row->object_id, $row->object_type, $cnt );
					}

					// Recompute total. Floor at the current trending value so
					// the math invariant (total >= trending) holds even under
					// edge cases (e.g., the trending recompute below could
					// briefly leave trending > web+app if the buffer rebuilds
					// older data than the lifetime counters reflect).
					Stats::recompute_total( (int) $row->object_id, $row->object_type );
				}
			}

			update_option( 'mai_analytics_post_type_views', $pt_views, false );
			update_option( 'mai_analytics_post_type_views_web', $pt_views_web, false );
			update_option( 'mai_analytics_post_type_views_app', $pt_views_app, false );
		}

		// 2. Recalculate trending from the window read above.
		$has_trending = [];
		$pt_trending  = [];

		if ( $trending ) {
			foreach ( $trending as $row ) {
				if ( 'post_type' === $row->object_type ) {
					$pt_trending[ $row->object_key ] = (int) $row->trending_count;
					$has_trending[ 'post_type:' . $row->object_key ] = true;
				} else {
					$has_trending[ $row->object_type . ':' . $row->object_id ] = true;
					Stats::set_trending( (int) $row->object_id, $row->object_type, (int) $row->trending_count );
				}
			}
		}

		// Zero out post_type trending for archives that fell out of the window.
		$existing_pt_trending = get_option( 'mai_analytics_post_type_trending', [] );

		foreach ( $existing_pt_trending as $key => $count ) {
			if ( ! isset( $pt_trending[ $key ] ) ) {
				$pt_trending[ $key ] = 0;
			}
		}

		update_option( 'mai_analytics_post_type_trending', $pt_trending, false );

		// Zero out trending for non-archive objects that fell out of the trending window.
		if ( $all_in_buffer ) {
			foreach ( $all_in_buffer as $row ) {
				if ( ! isset( $has_trending[ $row->object_type . ':' . $row->object_id ] ) ) {
					// Delete rather than store a zero. The buffer is authoritative, so a
					// post absent from the current window genuinely is not trending.
					Stats::set_trending( (int) $row->object_id, $row->object_type, 0 );
				}
			}
		}

		// 3. Prune old rows beyond retention.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table WHERE viewed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)",
				$retention_days
			)
		);

		// 4. Record sync time and release lock. Write $started_at (not time()
		// at finish) so any buffer row inserted during this run is on the
		// "after boundary" side of the next sync's query.
		update_option( 'mai_analytics_synced', $started_at, false );
		delete_transient( 'mai_analytics_syncing' );

		return null;
	}

	/**
	 * Stops a sync whose buffer read failed, before anything was written.
	 *
	 * Puts the last sync time back, so the next run counts the same views, and
	 * logs why. The lock is left to expire on its own, so the fallbacks, which
	 * now see a stale sync, wait out its five minutes instead of retrying a
	 * failing sync on every view and admin page load.
	 *
	 * @since 1.3.8
	 *
	 * @param mixed  $stored The last sync time as stored before this run, or false.
	 * @param string $what   What could not be read, for the log.
	 * @param string $error  The database error.
	 *
	 * @return ErrorCode ErrorCode::DatabaseError, for sync() to return.
	 */
	private static function stop_after_read_error( mixed $stored, string $what, string $error ): ErrorCode {
		mai_analytics_logger()->error( sprintf( 'Sync could not read %s from the buffer: %s. Nothing was changed, and the views will be counted on the next run.', $what, $error ) );

		if ( false === $stored ) {
			delete_option( 'mai_analytics_synced' );
		} else {
			update_option( 'mai_analytics_synced', $stored, false );
		}

		return ErrorCode::DatabaseError;
	}

	/**
	 * Decodes the `mai_analytics_provider_error` option into its message and
	 * capture time. Stored as JSON `{message, time}` so surfaces (admin
	 * notice, Health tab, CLI) can show how fresh the error is.
	 *
	 * Storage moved from a transient to a regular option so error state
	 * survives `wp transient delete-all` / cache flushes / plugin activity
	 * that routinely nukes transients on production sites. Without this,
	 * the dashboard error notice could silently disappear while the
	 * provider was still broken.
	 *
	 * @return array{message:string,time:int}
	 */
	public static function get_last_error(): array {
		$raw = get_option( 'mai_analytics_provider_error', '' );

		if ( ! $raw ) {
			return [ 'message' => '', 'time' => 0 ];
		}

		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;

		if ( is_array( $decoded ) && isset( $decoded['message'] ) ) {
			return [
				'message' => (string) $decoded['message'],
				'time'    => (int) ( $decoded['time'] ?? 0 ),
			];
		}

		return [ 'message' => '', 'time' => 0 ];
	}

	/**
	 * Stores a provider error message with the current timestamp so the
	 * dashboard notice, Health tab, and circuit breaker can read it.
	 *
	 * Single owner of the error-state shape (option name, JSON encoding,
	 * autoload flag) so providers and admin endpoints don't drift. The
	 * `autoload=false` matters: error state is read on cron and admin
	 * requests, not every page load.
	 *
	 * @param string $message The error message to store.
	 *
	 * @return void
	 */
	public static function set_provider_error( string $message ): void {
		update_option(
			'mai_analytics_provider_error',
			wp_json_encode( [ 'message' => $message, 'time' => time() ] ),
			false
		);
	}

	/**
	 * Clears the stored provider error so the dashboard notice disappears
	 * and the circuit breaker re-opens. Called by providers on a successful
	 * call and by the admin "dismiss" endpoint.
	 *
	 * @return void
	 */
	public static function clear_provider_error(): void {
		delete_option( 'mai_analytics_provider_error' );
	}

	/**
	 * Whether the most recent provider error is recent enough that
	 * `ProviderSync::sync()` and `prepare_warm_state()` should short-circuit
	 * rather than hammer a known-broken provider.
	 *
	 * Threshold is filterable via `mai_analytics_provider_error_backoff`
	 * (default 5 * MINUTE_IN_SECONDS); set to 0 to disable the breaker
	 * entirely.
	 *
	 * @return bool
	 */
	public static function is_provider_error_fresh(): bool {
		return self::seconds_until_provider_error_clear() > 0;
	}

	/**
	 * Seconds remaining before the circuit breaker re-opens. Returns 0
	 * when no fresh error is on file or the breaker is disabled
	 * (`mai_analytics_provider_error_backoff` filter set to 0). Used by
	 * `ProviderSync::sync()` to schedule a catchup for shortly after the
	 * window expires instead of waiting for the next 15-min cron tick.
	 *
	 * @return int
	 */
	public static function seconds_until_provider_error_clear(): int {
		$backoff = (int) apply_filters( 'mai_analytics_provider_error_backoff', 5 * MINUTE_IN_SECONDS );

		if ( $backoff <= 0 ) {
			return 0;
		}

		$last = self::get_last_error();

		if ( empty( $last['message'] ) ) {
			return 0;
		}

		$elapsed = time() - (int) $last['time'];

		return max( 0, $backoff - $elapsed );
	}

	/**
	 * Gets a meta value for a post, term, or user.
	 *
	 * @param int    $object_id   The post, term, or user ID.
	 * @param string $object_type The object type: 'post', 'term', or 'user'.
	 * @param string $key         The meta key to retrieve.
	 *
	 * @return mixed The meta value, or empty string if not found.
	 */
	public static function get_meta( int $object_id, string $object_type, string $key ): mixed {
		return match ( $object_type ) {
			'post' => get_post_meta( $object_id, $key, true ),
			'term' => get_term_meta( $object_id, $key, true ),
			'user' => get_user_meta( $object_id, $key, true ),
			default => '',
		};
	}

	/**
	 * Updates a meta value for a post, term, or user.
	 *
	 * @since 1.4.0 Increments in SQL, so a failed meta read can't replace the stored count.
	 *
	 * @param int    $object_id   The post, term, or user ID.
	 * @param string $object_type The object type: 'post', 'term', or 'user'.
	 * @param string $key         The meta key to update.
	 * @param string $mode        The update mode: 'increment' or 'replace'.
	 * @param int    $value       The value to increment by or replace with.
	 *
	 * @return void
	 */
	public static function update_meta( int $object_id, string $object_type, string $key, string $mode, int $value ): void {
		$functions = [
			'post' => 'update_post_meta',
			'term' => 'update_term_meta',
			'user' => 'update_user_meta',
		];

		if ( ! isset( $functions[ $object_type ] ) ) {
			return;
		}

		if ( 'increment' === $mode ) {
			self::increment_meta( $object_id, $object_type, $key, $value );
			return;
		}

		call_user_func( $functions[ $object_type ], $object_id, $key, $value );
	}

	/**
	 * Adds to a meta value in one UPDATE, adding the row when there is none.
	 *
	 * Reading the value, adding and writing it back would turn a failed read
	 * into a lost count: core caches an empty list for an object whose meta
	 * read failed (wp-includes/meta.php, update_meta_cache()), so the read
	 * gives 0 and the write replaces the lifetime count with this run's delta.
	 * A failed UPDATE keeps the stored value and loses only this delta.
	 *
	 * @since 1.4.0
	 *
	 * @param int    $object_id   The post, term, or user ID.
	 * @param string $object_type The object type: 'post', 'term', or 'user'.
	 * @param string $key         The meta key.
	 * @param int    $delta       The amount to add.
	 *
	 * @return void
	 */
	private static function increment_meta( int $object_id, string $object_type, string $key, int $delta ): void {
		global $wpdb;

		$table = _get_meta_table( $object_type );

		if ( ! $table ) {
			return;
		}

		// The column name follows core's rule (wp-includes/meta.php, update_metadata()).
		$column = sanitize_key( $object_type . '_id' );

		// A value that isn't a whole number counts as 0, as the PHP cast did,
		// instead of failing the UPDATE in strict mode.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET meta_value = IF( meta_value REGEXP '^[0-9]+$', meta_value, 0 ) + %d WHERE {$column} = %d AND meta_key = %s",
				$delta,
				$object_id,
				$key
			)
		);

		wp_cache_delete( $object_id, $object_type . '_meta' );

		if ( false === $updated ) {
			mai_analytics_logger()->error( sprintf( 'Sync could not add %d to %s for %s %d: %s. The stored count was kept.', $delta, $key, $object_type, $object_id, $wpdb->last_error ) );
			return;
		}

		if ( 0 === $updated ) {
			add_metadata( $object_type, $object_id, $key, $delta, true );
			return;
		}

		// Tell listeners, as update_metadata() does (wp-includes/meta.php:353).
		// Core's own listeners bump the cache's last_changed key, and search
		// plugins such as ElasticPress reindex from it.
		$id_column = 'user' === $object_type ? 'umeta_id' : 'meta_id';
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$id_column} AS meta_id, meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s",
				$object_id,
				$key
			)
		);

		foreach ( (array) $rows as $row ) {
			/** This action is documented in wp-includes/meta.php */
			do_action( "updated_{$object_type}_meta", (int) $row->meta_id, $object_id, $key, $row->meta_value );
		}
	}

	/**
	 * Deletes a meta value for a post, term, or user.
	 *
	 * @since 1.2.0
	 *
	 * @param int    $object_id   The post, term, or user ID.
	 * @param string $object_type The object type: 'post', 'term', or 'user'.
	 * @param string $key         The meta key to delete.
	 *
	 * @return void
	 */
	public static function delete_meta( int $object_id, string $object_type, string $key ): void {
		match ( $object_type ) {
			'post' => delete_post_meta( $object_id, $key ),
			'term' => delete_term_meta( $object_id, $key ),
			'user' => delete_user_meta( $object_id, $key ),
			default => null,
		};
	}
}
