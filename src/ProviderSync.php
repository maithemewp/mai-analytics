<?php

namespace Mai\Analytics;

class ProviderSync {

	/**
	 * Window names this class uses when calling WebViewProvider::get_views().
	 * The actual request ordering — trending first so a later all-time timeout
	 * doesn't lose the more time-sensitive number — is enforced by
	 * `build_default_windows()`, not by these constants' declaration order.
	 */
	private const WINDOW_TRENDING = 'trending';
	private const WINDOW_ALL_TIME = 'all_time';

	/**
	 * Hook scheduled by `sync()` when batches remain or the breaker is open.
	 * Handler lives in `Cron::maybe_provider_sync()` and re-enters `sync()`.
	 * Public so `Cron::__construct()` and `uninstall.php` can reference the
	 * same constant rather than re-spelling the string.
	 */
	public const CATCHUP_HOOK = 'mai_analytics_provider_catchup';

	/**
	 * Option that lists the objects a provider sync did not sync: those in a
	 * batch the provider failed, and those a stopped run never reached. Each
	 * entry is [ object_type, object_id, object_key ]. The next sync, usually
	 * the catchup, syncs them whether or not they were viewed again, and an
	 * entry leaves the list only once its sync succeeded. Not autoloaded.
	 *
	 * @since 1.4.0
	 */
	public const UNREACHED_OPTION = 'mai_analytics_provider_unreached';

	/**
	 * Most listed objects one sync takes. The rest stay listed for the next.
	 * 500 is five Matomo batches of 100, or 50 bulk requests at its default
	 * chunk of 10. The list itself is small: 10,000 entries measured 0.5 MB,
	 * written in 14 ms and read in 3 ms.
	 *
	 * @since 1.4.0
	 */
	public const UNREACHED_PER_RUN = 500;

	/**
	 * Builds the default trending+all-time windows pair for a sync/warm pass.
	 *
	 * @param int    $trending_days How many days back the trending window covers.
	 * @param string $today         End date for both windows (Y-m-d).
	 *
	 * @return array<string, array{0:string,1:string}>
	 */
	private static function build_default_windows( int $trending_days, string $today ): array {
		$trend_start = gmdate( 'Y-m-d', strtotime( "-{$trending_days} days" ) );

		return [
			self::WINDOW_TRENDING => [ $trend_start, $today ],
			self::WINDOW_ALL_TIME => [ '', $today ],
		];
	}

	/**
	 * Gets the active web view provider matching the current data_source setting.
	 *
	 * Calls the 'mai_analytics_providers' filter to collect registered provider instances,
	 * then returns the one whose slug matches Settings::get('data_source').
	 *
	 * @return WebViewProvider|null The matched provider, or null if none found.
	 */
	public static function get_provider(): ?WebViewProvider {
		$providers   = apply_filters( 'mai_analytics_providers', [] );
		$data_source = Settings::get( 'data_source' );

		foreach ( $providers as $provider ) {
			if ( $provider instanceof WebViewProvider && $provider->get_slug() === $data_source ) {
				return $provider;
			}
		}

		return null;
	}

	/**
	 * Main sync entry point called by cron.
	 *
	 * Fetches web views from the external provider for objects that have appeared in the
	 * buffer since last sync, merges with app buffer counts, and writes totals to meta.
	 *
	 * @param bool $force When true, bypass the circuit breaker and run even
	 *                    if a recent provider error is on file. Used by the
	 *                    `wp mai-analytics sync --force` CLI flag.
	 *
	 * @since 1.4.0 Returns why the sync did not run, or null when it ran.
	 *
	 * @return ErrorCode|null ErrorCode::Busy when another sync holds the lock,
	 *                        ErrorCode::ProviderRequestFailed when a recent
	 *                        provider error holds it back,
	 *                        ErrorCode::ProviderUnavailable when there is no
	 *                        usable provider (returned before taking the lock
	 *                        or moving the boundary), ErrorCode::DatabaseError when a
	 *                        buffer read failed and nothing was changed, or
	 *                        null when it ran. A provider failure during the run
	 *                        is recorded by the provider, see Sync::get_last_error().
	 */
	public static function sync( bool $force = false ): ?ErrorCode {
		// Concurrency lock.
		if ( get_transient( 'mai_analytics_provider_syncing' ) ) {
			return ErrorCode::Busy;
		}

		// Circuit breaker: skip this run rather than hammer a recently-failed
		// provider. Bail BEFORE setting the concurrency lock and BEFORE
		// updating `mai_analytics_provider_last_sync` — otherwise the next
		// cron tick would see "fresh sync" and skip the buffer rebuild even
		// after the provider recovers. Schedule a catchup for shortly after
		// the window expires so recovery happens in minutes rather than at
		// the next cron interval.
		$remaining = $force ? 0 : Sync::seconds_until_provider_error_clear();

		if ( $remaining > 0 ) {
			self::schedule_catchup( time() + $remaining + 60 );
			return ErrorCode::ProviderRequestFailed;
		}

		// Check the provider before taking the lock or moving the boundary. A run
		// with no usable provider (none selected, Jetpack or its Stats module off,
		// Site Kit's GA4 not set up, Matomo's settings missing) must
		// leave `mai_analytics_provider_last_sync` alone, or the views queued since
		// the last real sync would fall behind it and never be synced, and the app
		// views among them never counted.
		$provider = self::get_provider();

		if ( ! $provider || ! $provider->is_available() ) {
			return ErrorCode::ProviderUnavailable;
		}

		set_transient( 'mai_analytics_provider_syncing', 1, 15 * MINUTE_IN_SECONDS );

		// Capture both timestamps once. $last_sync is the previous boundary so
		// the buffer query picks up the right rows. $started_at is written to
		// the option at start AND at finish: writing it at start keeps fallback
		// staleness checks quiet during the run, and writing the SAME value at
		// finish closes the race window where buffer rows inserted during sync
		// would otherwise fall behind a "now-at-finish" boundary and never be
		// processed by future syncs.
		$started_at = time();
		$stored     = get_option( 'mai_analytics_provider_last_sync', false );
		$last_sync  = (int) $stored;
		update_option( 'mai_analytics_provider_last_sync', $started_at, false );

		// Provider handles its own API auth (e.g., SiteKit binds its GA4 client to
		// the Site Kit module owner itself, independent of the current user).
		// We just need a user context for meta writes during cron.
		if ( ! get_current_user_id() ) {
			$sync_user = Settings::get( 'sync_user' );

			if ( $sync_user ) {
				wp_set_current_user( (int) $sync_user );
			}
		}

		global $wpdb;

		$table          = Database::get_table_name();
		$last_sync_date = $last_sync ? gmdate( 'Y-m-d H:i:s', $last_sync ) : '1970-01-01 00:00:00';
		$trending_days  = (int) Settings::get( 'trending_window' );
		$retention_days = (int) Settings::get( 'retention' );

		// Ensure retention covers the trending window.
		if ( $retention_days < $trending_days ) {
			$retention_days = $trending_days;
		}

		// Objects an earlier run did not sync. A list that can't be read stops
		// the run with nothing changed, so it is never taken as an empty one.
		$listed = self::unreached_objects();

		if ( null === $listed ) {
			return self::stop_after_read_error( $stored, 'the list of objects an earlier run did not sync (' . self::UNREACHED_OPTION . ')', $wpdb->last_error ?: 'the stored value is not a list' );
		}

		$later = array_slice( $listed, self::UNREACHED_PER_RUN );

		// Get distinct objects from buffer since last sync.
		$queued = Database::get_distinct_objects_since( $last_sync_date );

		if ( $wpdb->last_error ) {
			return self::stop_after_read_error( $stored, 'the queued objects from the buffer', $wpdb->last_error );
		}

		// Listed objects first, then the queued ones not already among them.
		$objects = self::merge_objects( array_slice( $listed, 0, self::UNREACHED_PER_RUN ), (array) $queued );

		if ( ! $objects ) {
			self::finish_sync( $wpdb, $table, $retention_days, $started_at );
			return null;
		}

		// New app views since the last sync, read once for every object before
		// anything is written. A failure here stops the run with nothing
		// changed, so the next run counts them. Rows after $started_at are left
		// for the next run, which starts its count there.
		$app_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT object_id, object_type, object_key, COUNT(*) AS app_new
				 FROM $table
				 WHERE source = 'app'
				   AND viewed_at > %s
				   AND viewed_at <= %s
				 GROUP BY object_id, object_type, object_key",
				$last_sync_date,
				gmdate( 'Y-m-d H:i:s', $started_at )
			)
		);

		if ( $wpdb->last_error ) {
			return self::stop_after_read_error( $stored, 'the new app views from the buffer', $wpdb->last_error );
		}

		$app_new = [];

		foreach ( (array) $app_rows as $row ) {
			$app_new[ self::object_ref( $row ) ] = (int) $row->app_new;
		}

		$batch_size = $provider->get_batch_size();
		$batches    = array_chunk( $objects, $batch_size );
		$processed  = 0;
		$settled    = [];

		foreach ( $batches as $batch ) {
			// Stop if we've been running for 10 minutes.
			if ( ( time() - $started_at ) >= 600 ) {
				break;
			}

			$settled += self::process_batch( $provider, $batch, $wpdb, $table, $app_new, $trending_days );
			$processed++;

			// Bail mid-run if the batch we just ran tripped the breaker. The
			// catchup scheduled below will re-enter sync() and hit the
			// top-level breaker, retrying once the window passes.
			if ( ! $force && Sync::is_provider_error_fresh() ) {
				break;
			}
		}

		$reached   = $processed ? array_merge( ...array_slice( $batches, 0, $processed ) ) : [];
		$unreached = $processed < count( $batches ) ? array_merge( ...array_slice( $batches, $processed ) ) : [];

		// The boundary still moves to $started_at below, so add the app views
		// of the objects this run didn't reach now. They were read above, and
		// the next run counts only views after $started_at, so each is counted
		// once.
		if ( $unreached ) {
			self::add_unreached_app_views( $unreached, $app_new );
		}

		// List every object this run did not sync, and the listed ones it left
		// for later, so the catchup syncs them without waiting for a new view.
		$pending = [];

		foreach ( array_merge( $reached, $unreached ) as $obj ) {
			if ( ! isset( $settled[ self::object_ref( $obj ) ] ) ) {
				$pending[ self::object_ref( $obj ) ] = self::entry( $obj );
			}
		}

		foreach ( self::merge_objects( $later, [] ) as $obj ) {
			$pending[ self::object_ref( $obj ) ] ??= self::entry( $obj );
		}

		$pending = array_values( $pending );

		if ( $pending !== $listed ) {
			self::save_unreached( $pending );
		}

		// After a failed batch the breaker refuses any run until the backoff
		// ends, so book the catchup for then, as the breaker path above does.
		// With no fresh error that is a minute out.
		if ( $pending ) {
			self::schedule_catchup( time() + Sync::seconds_until_provider_error_clear() + 60 );
		}

		self::finish_sync( $wpdb, $table, $retention_days, $started_at );

		return null;
	}

	/**
	 * The objects an earlier provider sync did not sync, from UNREACHED_OPTION.
	 *
	 * Read straight from the options table, so a failed query is told apart
	 * from a missing option. An entry that is not [ type, ID, key ] is dropped
	 * and logged.
	 *
	 * @since 1.4.0
	 *
	 * @return array<int, array{0: string, 1: int, 2: string}>|null The entries,
	 *     [] when none are listed, or null when the option could not be read or
	 *     does not hold a list.
	 */
	public static function unreached_objects(): ?array {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::UNREACHED_OPTION ) );

		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}

		if ( null === $value ) {
			return [];
		}

		$stored = maybe_unserialize( (string) $value );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		$entries = [];
		$dropped = 0;

		foreach ( $stored as $entry ) {
			$entry = is_array( $entry ) ? array_values( $entry ) : [];

			if (
				3 !== count( $entry )
				|| ! in_array( $entry[0], [ 'post', 'term', 'user', 'post_type' ], true )
				|| ! is_numeric( $entry[1] ) || (int) $entry[1] < 0
				|| ! is_string( $entry[2] )
			) {
				$dropped++;
				continue;
			}

			$entries[] = [ $entry[0], (int) $entry[1], $entry[2] ];
		}

		if ( $dropped ) {
			mai_analytics_logger()->error( sprintf( 'Dropped %d entries from the option %s that were not an object type, ID and key.', $dropped, self::UNREACHED_OPTION ) );
		}

		return $entries;
	}

	/**
	 * Saves the list of objects a provider sync did not sync, and reads it
	 * back. An empty list deletes the option. Tries twice, then logs.
	 *
	 * @since 1.4.0
	 *
	 * @param array<int, array{0: string, 1: int, 2: string}> $entries The entries to keep.
	 *
	 * @return bool True when the stored list reads back as `$entries`.
	 */
	private static function save_unreached( array $entries ): bool {
		global $wpdb;

		$error = '';

		for ( $try = 1; $try <= 2; $try++ ) {
			// update_option() compares with its cached copy, which a failed
			// write may have left stale.
			wp_cache_delete( self::UNREACHED_OPTION, 'options' );

			if ( $entries ) {
				update_option( self::UNREACHED_OPTION, $entries, false );
			} else {
				delete_option( self::UNREACHED_OPTION );
			}

			$error = (string) $wpdb->last_error;

			if ( self::unreached_objects() === $entries ) {
				return true;
			}
		}

		mai_analytics_logger()->error( sprintf( 'Could not save the list of %d objects the provider sync did not sync (%s): %s. They sync again only when they are viewed again.', count( $entries ), self::UNREACHED_OPTION, $error ?: 'it did not read back as written' ) );

		return false;
	}

	/**
	 * Merges listed entries and buffer objects into one list of buffer-style
	 * objects, listed ones first, each object once.
	 *
	 * @since 1.4.0
	 *
	 * @param array<int, array{0: string, 1: int, 2: string}> $entries Listed entries.
	 * @param array<int, object>                              $queued  Buffer objects with object_id, object_type and object_key.
	 *
	 * @return array<int, object>
	 */
	private static function merge_objects( array $entries, array $queued ): array {
		$objects = [];

		foreach ( $entries as [ $type, $id, $key ] ) {
			$obj              = new \stdClass();
			$obj->object_id   = $id;
			$obj->object_type = $type;
			$obj->object_key  = $key;

			$objects[ self::object_ref( $obj ) ] = $obj;
		}

		foreach ( $queued as $obj ) {
			$objects[ self::object_ref( $obj ) ] ??= $obj;
		}

		return array_values( $objects );
	}

	/**
	 * A buffer object as a list entry.
	 *
	 * @since 1.4.0
	 *
	 * @param object $obj A row with object_id, object_type and object_key.
	 *
	 * @return array{0: string, 1: int, 2: string}
	 */
	private static function entry( object $obj ): array {
		return [ (string) $obj->object_type, (int) $obj->object_id, (string) $obj->object_key ];
	}

	/**
	 * Processes a single batch of objects: fetches provider views and merges with app buffer.
	 *
	 * @since 1.4.0 Takes the new app views, read once by sync(), instead of the
	 *              last sync date, and answers which objects it settled.
	 *
	 * @param WebViewProvider    $provider      The active provider instance.
	 * @param array              $batch         Array of buffer objects with object_id, object_type, object_key.
	 * @param \wpdb              $wpdb          The WordPress database instance.
	 * @param string             $table         The buffer table name.
	 * @param array<string, int> $app_new       New app views since the last sync, keyed by object_ref().
	 * @param int                $trending_days Number of days for the trending window.
	 *
	 * @return array<string, true> The objects settled, keyed by object_ref(): those
	 *                             synced (the same test that stamps them synced),
	 *                             and those with no path left to sync.
	 */
	private static function process_batch( WebViewProvider $provider, array $batch, \wpdb $wpdb, string $table, array $app_new, int $trending_days ): array {
		$settled  = [];
		$path_map = [];

		foreach ( $batch as $obj ) {
			$path = self::get_object_path( $obj );

			if ( ! $path ) {
				// Unresolvable path (object deleted between buffering and sync, an
				// unrecognized object_type, or a WP_Error from get_term_link()).
				// This object is excluded from the provider fetch below AND — see
				// the buffer-row DELETE later in this method — its queued 'web'
				// signal is still consumed. Logged so a systemic cause (e.g. a bad
				// object_type entering the buffer) is discoverable.
				mai_analytics_logger()->error( sprintf(
					'ProviderSync::process_batch() could not resolve a path for object_type=%s object_id=%d. Skipping the provider fetch for this object.',
					$obj->object_type,
					(int) $obj->object_id
				) );

				// Nothing is left to sync, so it never stays listed.
				$settled[ self::object_ref( $obj ) ] = true;

				continue;
			}

			$path_map[ $path ] = $obj;
		}

		if ( ! $path_map ) {
			return $settled;
		}

		$paths   = array_keys( $path_map );
		$today   = gmdate( 'Y-m-d' );
		$windows = self::build_default_windows( $trending_days, $today );

		// One bulk call for both windows. See WebViewProvider::get_views() for
		// the contract; ordering rationale lives on the WINDOW_* constants.
		//
		// Null means the request failed; an empty array means it succeeded and
		// nothing has views. Distinguishing them matters: treating "no views"
		// as failure would skip the synced-at stamp below, so a batch of
		// zero-view objects would be re-fetched on every pass forever.
		$web_views       = $provider->get_views( $paths, $windows );
		$provider_failed = null === $web_views;
		$web_views       = $web_views ?? [];

		// Options for post_type archives.
		$pt_views     = get_option( 'mai_analytics_post_type_views', [] );
		$pt_views_web = get_option( 'mai_analytics_post_type_views_web', [] );
		$pt_views_app = get_option( 'mai_analytics_post_type_views_app', [] );
		$pt_trending  = get_option( 'mai_analytics_post_type_trending', [] );
		$pt_synced    = get_option( 'mai_analytics_post_type_views_synced_at', [] );

		$pt_options_dirty = false;

		// Single timestamp shared by every write in this batch — clock drift
		// inside one provider call is meaningless, and a uniform value makes
		// the skip-recent semantics ("everything in this batch synced at T")
		// easier to reason about.
		$now = time();

		foreach ( $batch as $obj ) {
			$id   = (int) $obj->object_id;
			$type = $obj->object_type;
			$key  = $obj->object_key;
			$path = self::get_object_path( $obj );

			// Only overwrite when the provider succeeded; otherwise leave existing meta intact.
			// Providers are responsible for enforcing the math invariant
			// `all_time >= trending` per path before returning — see
			// Matomo::get_views() for the rationale.
			//
			// The `?? 0` is deliberate, not a missing-data bug. Providers omit
			// paths and windows with no views, so within a successful response
			// an absent key means the object genuinely has zero views for that
			// window, and that zero must be written. Providers guarantee this
			// is safe by returning null rather than a partial result whenever
			// any part of the request fails — see WebViewProvider::get_views().
			$web_total    = ( ! $provider_failed && $path ) ? (int) ( $web_views[ $path ][ self::WINDOW_ALL_TIME ] ?? 0 ) : null;
			$web_trending = ( ! $provider_failed && $path ) ? (int) ( $web_views[ $path ][ self::WINDOW_TRENDING ] ?? 0 ) : null;

			// App views since the last sync. An object missing from the map had none.
			$object_app_new = $app_new[ self::object_ref( $obj ) ] ?? 0;

			// App trending: count buffer rows in trending window.
			$app_trending = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*)
					 FROM $table
					 WHERE object_id = %d
					   AND object_type = %s
					   AND object_key = %s
					   AND source = 'app'
					   AND viewed_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)",
					$id,
					$type,
					$key,
					$trending_days
				)
			);

			// A failed count is not zero. Leave this object's trending as it is,
			// as for a provider failure, and say so.
			if ( $wpdb->last_error ) {
				mai_analytics_logger()->error( sprintf( 'Provider sync could not count app views in the trending window for object_type=%s object_id=%d: %s. Its trending was left as it was.', $type, $id, $wpdb->last_error ) );
				$app_trending = null;
			} else {
				$app_trending = (int) $app_trending;
			}

			if ( 'post_type' === $type ) {
				// Post type archives use options.
				if ( null !== $web_total ) {
					$pt_views_web[ $key ] = $web_total;
				}
				$pt_views_app[ $key ] = ( $pt_views_app[ $key ] ?? 0 ) + $object_app_new;
				$pt_views[ $key ]     = ( $pt_views_web[ $key ] ?? 0 ) + ( $pt_views_app[ $key ] ?? 0 );
				$pt_options_dirty     = true;

				// Guarded like $pt_views_web above. Coalescing a failed read to 0
				// would persist a zeroed archive rather than a stale one, and on a
				// site with no app traffic that wipes the count outright.
				if ( null !== $web_trending && null !== $app_trending ) {
					$pt_trending[ $key ] = $web_trending + $app_trending;
				}

				// Only mark synced when the provider returned data. On failure
				// we preserve existing meta but must NOT update the timestamp,
				// otherwise the next warm's skip-recent filter would silently
				// hide objects whose values are actually stale. A failed app
				// trending count leaves trending stale too.
				if ( null !== $web_total && null !== $app_trending ) {
					$pt_synced[ $key ] = $now;
					$settled[ self::object_ref( $obj ) ] = true;
				}
			} else {
				// Posts, terms, users use meta.
				if ( null !== $web_total ) {
					Stats::set_web( $id, $type, $web_total );
				}
				Stats::add_app( $id, $type, $object_app_new );

				// Only rewrite trending when the provider succeeded. The stored
				// value already contains the app count written by the last good
				// sync, and $app_trending is an absolute count over the window
				// rather than a delta, so folding it into the stored value would
				// re-add it on every failed run and compound without bound.
				// Leaving the value untouched keeps it stale rather than wrong,
				// which is the same trade the web meta above makes.
				//
				// Route through the store so 0 deletes the row instead of
				// bloating the meta_value+0 sort.
				if ( null !== $web_trending && null !== $app_trending ) {
					Stats::set_trending( $id, $type, $web_trending + $app_trending );
				}

				// Recompute total. Floor at trending so the math invariant
				// (total >= trending) holds even if the all-time number is
				// momentarily stale (provider outage, between syncs, etc.).
				Stats::recompute_total( $id, $type );

				// See pt_synced comment above — only mark synced on real success.
				if ( null !== $web_total && null !== $app_trending ) {
					Stats::mark_synced( $id, $type, $now );
					$settled[ self::object_ref( $obj ) ] = true;
				}
			}

			// An object with no path left is settled too.
			if ( ! $path ) {
				$settled[ self::object_ref( $obj ) ] = true;
			}

			// Delete processed web buffer rows for this object. Intentional even
			// when $path is null (path unresolved) or the provider call failed:
			// the buffer's only job is to flag "this object needs a sync," and
			// that job is done once we've attempted it, regardless of whether
			// the provider had data. An object the provider failed for is listed
			// in UNREACHED_OPTION by sync(), so the next sync fetches it again.
			// The provider is queried for the full all-time count, not a delta.
			//
			// This loop — and therefore this delete — only runs when at least
			// one object in the batch resolved a path. When EVERY object in
			// the batch is unresolvable, `$path_map` stays empty and the early
			// return above fires first, so an all-unresolvable batch's rows are
			// never reached here. They stay behind the boundary until
			// finish_sync() prunes them at retention (each still logged via the
			// error() call in the loop above).
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM $table
					 WHERE object_id = %d
					   AND object_type = %s
					   AND object_key = %s
					   AND source = 'web'",
					$id,
					$type,
					$key
				)
			);
		}

		if ( $pt_options_dirty ) {
			update_option( 'mai_analytics_post_type_views', $pt_views, false );
			update_option( 'mai_analytics_post_type_views_web', $pt_views_web, false );
			update_option( 'mai_analytics_post_type_views_app', $pt_views_app, false );
			update_option( 'mai_analytics_post_type_trending', $pt_trending, false );
			update_option( 'mai_analytics_post_type_views_synced_at', $pt_synced, false );
		}

		return $settled;
	}

	/**
	 * Schedules a catchup event, deduplicated against any already-pending
	 * catchup. Used by both the post-window breaker bail and the mid-run
	 * "batches remain" path so neither queues stacked events when sync()
	 * is invoked back-to-back.
	 *
	 * @param int $timestamp Unix time for the catchup to fire.
	 *
	 * @return void
	 */
	private static function schedule_catchup( int $timestamp ): void {
		if ( ! wp_next_scheduled( self::CATCHUP_HOOK ) ) {
			wp_schedule_single_event( $timestamp, self::CATCHUP_HOOK );
		}
	}

	/**
	 * Stops a sync whose buffer read failed, before anything was written.
	 *
	 * Puts the last sync time back, so the next run counts the same rows, and
	 * logs why. The lock is kept for five minutes rather than released, so the
	 * fallbacks, which now see a stale sync, wait instead of retrying a failing
	 * sync on every request. Self-hosted Sync::sync() does the same.
	 *
	 * @since 1.4.0
	 *
	 * @param mixed  $stored The last sync time as stored before this run, or false.
	 * @param string $what   What could not be read, for the log.
	 * @param string $error  The database error.
	 *
	 * @return ErrorCode ErrorCode::DatabaseError, for sync() to return.
	 */
	private static function stop_after_read_error( mixed $stored, string $what, string $error ): ErrorCode {
		mai_analytics_logger()->error( sprintf( 'Provider sync could not read %s: %s. Nothing was changed, and they will be counted on the next run.', $what, $error ) );

		if ( false === $stored ) {
			delete_option( 'mai_analytics_provider_last_sync' );
		} else {
			update_option( 'mai_analytics_provider_last_sync', $stored, false );
		}

		set_transient( 'mai_analytics_provider_syncing', 1, 5 * MINUTE_IN_SECONDS );

		return ErrorCode::DatabaseError;
	}

	/**
	 * Adds the new app views of objects a stopped run didn't reach.
	 *
	 * Only the app counts: their web counts come from the provider as all-time
	 * totals, so the next sync of each object catches those up.
	 *
	 * @since 1.4.0
	 *
	 * @param array              $objects Buffer objects with object_id, object_type and object_key.
	 * @param array<string, int> $app_new New app views since the last sync, keyed by object_ref().
	 *
	 * @return void
	 */
	private static function add_unreached_app_views( array $objects, array $app_new ): void {
		$pt_views     = get_option( 'mai_analytics_post_type_views', [] );
		$pt_views_web = get_option( 'mai_analytics_post_type_views_web', [] );
		$pt_views_app = get_option( 'mai_analytics_post_type_views_app', [] );
		$pt_dirty     = false;

		foreach ( $objects as $obj ) {
			$count = $app_new[ self::object_ref( $obj ) ] ?? 0;

			if ( ! $count ) {
				continue;
			}

			$id   = (int) $obj->object_id;
			$type = $obj->object_type;
			$key  = $obj->object_key;

			if ( 'post_type' === $type ) {
				$pt_views_app[ $key ] = ( $pt_views_app[ $key ] ?? 0 ) + $count;
				$pt_views[ $key ]     = ( $pt_views_web[ $key ] ?? 0 ) + $pt_views_app[ $key ];
				$pt_dirty             = true;
			} else {
				Stats::add_app( $id, $type, $count );
				Stats::recompute_total( $id, $type );
			}
		}

		if ( $pt_dirty ) {
			update_option( 'mai_analytics_post_type_views', $pt_views, false );
			update_option( 'mai_analytics_post_type_views_app', $pt_views_app, false );
		}
	}

	/**
	 * The key for one buffer object, so rows from different queries can be matched.
	 *
	 * @since 1.4.0
	 *
	 * @param object $row A row with object_id, object_type and object_key.
	 *
	 * @return string
	 */
	private static function object_ref( object $row ): string {
		return $row->object_type . ':' . (int) $row->object_id . ':' . $row->object_key;
	}

	/**
	 * Prunes buffer rows past retention, updates last sync time, and releases the concurrency lock.
	 *
	 * @since 1.4.0 Prunes web rows too. A web row an earlier run didn't reach
	 *              was otherwise never deleted.
	 *
	 * @param \wpdb  $wpdb           The WordPress database instance.
	 * @param string $table          The buffer table name.
	 * @param int    $retention_days Number of days to retain buffer rows.
	 * @param int    $started_at     Unix timestamp captured at sync start, written
	 *                               here as the boundary the next sync will use.
	 *
	 * @return void
	 */
	private static function finish_sync( \wpdb $wpdb, string $table, int $retention_days, int $started_at ): void {
		// Prune rows past retention, app and web alike. A synced web row is
		// deleted at once, so a web row this old is one no run reached.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM $table WHERE viewed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)",
				$retention_days
			)
		);

		// Write the START timestamp (not time() at finish), so any buffer row
		// inserted during this run is on the "after boundary" side of the next
		// sync's query and gets picked up rather than stranded.
		update_option( 'mai_analytics_provider_last_sync', $started_at, false );
		delete_transient( 'mai_analytics_provider_syncing' );
	}

	/**
	 * Gets the URL path for a buffer object.
	 *
	 * Resolves the object's permalink and extracts the path (plus query string,
	 * when present) so each object maps to a unique key. On plain-permalink
	 * sites every object's permalink is a bare `/?p=123`-style URL with the
	 * same path (`/`) and a distinguishing query string; dropping the query
	 * (as a prior version of this method did) collapsed every object onto
	 * one path — so process_warm_batch() (keyed by path) dropped all but the
	 * last colliding object, and process_batch() cross-contaminated every
	 * colliding object with the same (wrong) counts. Preserving the query
	 * keeps objects distinct there. On
	 * pretty-permalink sites there is no query string, so this is a no-op
	 * and behavior is unchanged. Returns null if the object type is
	 * unrecognized or the URL cannot be resolved.
	 *
	 * Note: this only prevents objects from being dropped/cross-contaminated
	 * during warm/sync. Whether the provider (e.g. Matomo) actually has
	 * matching view data for a query-string URL on a plain-permalink site is
	 * a separate, out-of-scope concern.
	 *
	 * @param object $obj Buffer row with object_id, object_type, and object_key properties.
	 *
	 * @return string|null The URL path, optionally with a query string (e.g.
	 *                      '/some-post/' or '/?p=123'), or null on failure.
	 */
	private static function get_object_path( object $obj ): ?string {
		$url = match ( $obj->object_type ) {
			'post'      => get_permalink( (int) $obj->object_id ),
			'term'      => get_term_link( (int) $obj->object_id ),
			'user'      => get_author_posts_url( (int) $obj->object_id ),
			'post_type' => get_post_type_archive_link( $obj->object_key ),
			default     => null,
		};

		if ( ! $url || is_wp_error( $url ) ) {
			return null;
		}

		$path  = wp_parse_url( $url, PHP_URL_PATH ) ?: '/';
		$query = wp_parse_url( $url, PHP_URL_QUERY );

		return $query ? "{$path}?{$query}" : $path;
	}

	/**
	 * Warm cache by fetching provider views for all (or filtered) objects and writing to meta.
	 *
	 * Yields progress arrays for each processed batch, suitable for CLI output or admin display.
	 *
	 * @param array $args Optional filters: 'type' (post|term|user|archive), 'ids' (int[]),
	 *                    'post_type' (string), 'taxonomy' (string), 'force' (bool, default
	 *                    false — when true, bypass the skip-recent filter and re-warm
	 *                    everything; otherwise objects synced within
	 *                    `mai_analytics_warm_skip_threshold` seconds — default 1 hour —
	 *                    are skipped).
	 *
	 * @return \Generator Yields arrays: ['batch' => int, 'total' => int, 'updated' => int,
	 *                    'iterated' => int, 'type' => string]. `iterated` counts every
	 *                    object the batch walked over; `updated` counts only those for
	 *                    which the provider returned data and we wrote new web meta.
	 *                    They diverge when a batch's provider call fails — meta is
	 *                    preserved and `iterated > updated` reflects the gap.
	 */
	public static function warm( array $args = [] ): \Generator {
		$state = self::prepare_warm_state( $args );

		if ( ! $state ) {
			return;
		}

		foreach ( $state['batches'] as $batch_index => $batch ) {
			$progress = self::process_warm_batch( $state, $batch_index, $batch );

			if ( $state['pt_dirty'] ) {
				self::persist_warm_pt_options( $state );
				$state['pt_dirty'] = false;
			}

			yield $progress;
		}
	}

	/**
	 * Processes exactly one warm batch by index and returns its progress payload.
	 *
	 * The admin Warm Stats button uses this so each REST request finishes well
	 * within Cloudflare's 100-second gateway window. Re-runs the prelude
	 * (`prepare_warm_state()`) each call — that's bounded by site size, not by
	 * the cursor — but does **not** re-run any earlier batch's provider HTTP
	 * call or per-object DB writes.
	 *
	 * @param int   $batch_index Zero-indexed batch to process.
	 * @param array $args        Same args accepted by warm().
	 *
	 * @return array|null Progress payload, or null when index is past the end.
	 */
	public static function warm_batch( int $batch_index, array $args = [] ): ?array {
		$state = self::prepare_warm_state( $args );

		if ( ! $state || ! isset( $state['batches'][ $batch_index ] ) ) {
			return null;
		}

		$progress = self::process_warm_batch( $state, $batch_index, $state['batches'][ $batch_index ] );

		if ( $state['pt_dirty'] ) {
			self::persist_warm_pt_options( $state );
		}

		return $progress;
	}

	/**
	 * Builds the shared state used by both warm() and warm_batch().
	 *
	 * Doing this work once per request instead of per-batch is the difference
	 * between the chunked endpoint scaling linearly (one prelude per batch
	 * request, T preludes total) and quadratically (T preludes × per-batch
	 * provider calls + DB writes for every preceding batch on every request).
	 *
	 * Returns null if there's nothing to warm.
	 *
	 * @param array $args See warm().
	 *
	 * @return array|null
	 */
	private static function prepare_warm_state( array $args ): ?array {
		$provider = self::get_provider();

		if ( ! $provider || ! $provider->is_available() ) {
			return null;
		}

		$force = ! empty( $args['force'] );

		// Circuit breaker — same rule as `sync()`. `force => true` bypasses
		// so admins clicking "Force re-warm" can verify recovery.
		if ( ! $force && Sync::is_provider_error_fresh() ) {
			return null;
		}

		// Provider handles its own API auth. We just need a user context for
		// meta writes during cron.
		if ( ! get_current_user_id() ) {
			$sync_user = Settings::get( 'sync_user' );

			if ( $sync_user ) {
				wp_set_current_user( (int) $sync_user );
			}
		}

		$trending_days = (int) Settings::get( 'trending_window' );
		$batch_size    = $provider->get_batch_size();

		// Skip-recent: filter to 0 disables; `force => true` bypasses entirely.
		$threshold   = (int) apply_filters( 'mai_analytics_warm_skip_threshold', HOUR_IN_SECONDS );
		$skip_cutoff = ( $threshold > 0 && ! $force ) ? ( time() - $threshold ) : null;

		$object_groups = self::collect_warm_objects(
			$args['type']      ?? null,
			$args['ids']       ?? [],
			$args['post_type'] ?? null,
			$args['taxonomy']  ?? null,
			$skip_cutoff
		);

		$all_objects  = [];
		$object_types = [];

		foreach ( $object_groups as $group_type => $items ) {
			foreach ( $items as $item ) {
				$all_objects[]  = $item;
				$object_types[] = $group_type;
			}
		}

		if ( ! $all_objects ) {
			return null;
		}

		$today = gmdate( 'Y-m-d' );

		return [
			'provider'      => $provider,
			'batches'       => array_chunk( $all_objects, $batch_size ),
			'type_batches'  => array_chunk( $object_types, $batch_size ),
			'today'         => $today,
			'trending_days' => $trending_days,
			'windows'       => self::build_default_windows( $trending_days, $today ),
			'pt_views'      => get_option( 'mai_analytics_post_type_views', [] ),
			'pt_views_web'  => get_option( 'mai_analytics_post_type_views_web', [] ),
			'pt_views_app'  => get_option( 'mai_analytics_post_type_views_app', [] ),
			'pt_trending'   => get_option( 'mai_analytics_post_type_trending', [] ),
			'pt_synced'     => get_option( 'mai_analytics_post_type_views_synced_at', [] ),
			'pt_dirty'      => false,
		];
	}

	/**
	 * Processes one warm batch in place against $state, returning the yield payload.
	 *
	 * Mutates $state['pt_views']/['pt_views_web']/['pt_trending']/['pt_dirty']
	 * by reference. The caller is responsible for persisting the pt_* options
	 * via `persist_warm_pt_options()` when the dirty flag is set.
	 *
	 * @param array $state       Shared state from prepare_warm_state(); mutated in place.
	 * @param int   $batch_index Zero-indexed batch position within $state['batches'].
	 * @param array $batch       The batch's flat list of buffer-style objects to process.
	 *
	 * @return array Progress payload with keys: batch, total, updated, iterated, type.
	 */
	private static function process_warm_batch( array &$state, int $batch_index, array $batch ): array {
		global $wpdb;

		$table        = Database::get_table_name();
		$path_map     = [];
		$iterated     = 0;
		$updated      = 0;
		$current_type = $state['type_batches'][ $batch_index ][0] ?? 'unknown';
		$now          = time();

		foreach ( $batch as $obj ) {
			$path = self::get_object_path( $obj );

			if ( ! $path ) {
				// Unresolvable path — see the matching branch in process_batch()
				// for the possible causes. Unlike process_batch(), warm doesn't
				// touch the buffer table, so this object is simply skipped for
				// this warm pass (not counted in $iterated/$updated) rather than
				// losing a queued signal. Logged so a systemic cause is discoverable.
				mai_analytics_logger()->error( sprintf(
					'ProviderSync::process_warm_batch() could not resolve a path for object_type=%s object_id=%d. Skipping this object.',
					$obj->object_type,
					(int) $obj->object_id
				) );

				continue;
			}

			$path_map[ $path ] = $obj;
		}

		if ( $path_map ) {
			$paths           = array_keys( $path_map );
			// Null means failed, empty array means succeeded with no views —
			// see the same distinction in process_batch().
			$web_views       = $state['provider']->get_views( $paths, $state['windows'] );
			$provider_failed = null === $web_views;
			$web_views       = $web_views ?? [];

			foreach ( $path_map as $path => $obj ) {
				$id   = (int) $obj->object_id;
				$type = $obj->object_type;
				$key  = $obj->object_key;

				// Providers enforce all_time >= trending themselves — see
				// Matomo::get_views() — so we just read what they returned.
				// `?? 0` is deliberate; see the note in process_batch().
				$web_total    = $provider_failed ? null : (int) ( $web_views[ $path ][ self::WINDOW_ALL_TIME ] ?? 0 );
				$web_trending = $provider_failed ? null : (int) ( $web_views[ $path ][ self::WINDOW_TRENDING ] ?? 0 );

				$app_trending = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*)
						 FROM $table
						 WHERE object_id = %d
						   AND object_type = %s
						   AND object_key = %s
						   AND source = 'app'
						   AND viewed_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)",
						$id,
						$type,
						$key,
						$state['trending_days']
					)
				);

				// A failed count is not zero. Mirrors process_batch().
				if ( $wpdb->last_error ) {
					mai_analytics_logger()->error( sprintf( 'Warm could not count app views in the trending window for object_type=%s object_id=%d: %s. Its trending was left as it was.', $type, $id, $wpdb->last_error ) );
					$app_trending = null;
				} else {
					$app_trending = (int) $app_trending;
				}

				if ( 'post_type' === $type ) {
					if ( null !== $web_total ) {
						$state['pt_views_web'][ $key ] = $web_total;
					}
					$app_count                    = (int) ( $state['pt_views_app'][ $key ] ?? 0 );
					$state['pt_views'][ $key ]    = ( $state['pt_views_web'][ $key ] ?? 0 ) + $app_count;
					$state['pt_dirty']            = true;

					// Guarded like $pt_views_web above. Mirrors process_batch().
					if ( null !== $web_trending && null !== $app_trending ) {
						$state['pt_trending'][ $key ] = $web_trending + $app_trending;
					}

					// Only mark synced when the provider returned data. On
					// failure we preserve existing meta but must NOT advance
					// the timestamp, otherwise the next warm's skip-recent
					// filter would hide objects whose values are stale. A failed
					// app trending count leaves trending stale too.
					if ( null !== $web_total && null !== $app_trending ) {
						$state['pt_synced'][ $key ] = $now;
					}
				} else {
					if ( null !== $web_total ) {
						Stats::set_web( $id, $type, $web_total );
					}

					// Only rewrite trending when the provider succeeded. See the
					// matching branch in process_batch() for why folding
					// $app_trending into the stored value compounds on failure.
					//
					// Route through the store so 0 deletes the row instead of
					// bloating the meta_value+0 sort.
					if ( null !== $web_trending && null !== $app_trending ) {
						Stats::set_trending( $id, $type, $web_trending + $app_trending );
					}

					// Recompute total. Floor at trending so the math invariant
					// (total >= trending) holds even if all-time is stale.
					Stats::recompute_total( $id, $type );

					// See pt_synced comment above — only mark synced on real success.
					if ( null !== $web_total && null !== $app_trending ) {
						Stats::mark_synced( $id, $type, $now );
					}
				}

				$iterated++;

				// Only count this object as "updated" when the provider
				// actually returned data for the batch. When the provider
				// call fails ($web_total === null), we preserve existing
				// meta — the right correctness behavior — but reporting it
				// as "updated" misled the admin status text into showing
				// honest progress where there was none. The same goes for a
				// failed app trending count.
				if ( null !== $web_total && null !== $app_trending ) {
					$updated++;
				}
			}
		}

		return [
			'batch'    => $batch_index + 1,
			'total'    => count( $state['batches'] ),
			'updated'  => $updated,
			'iterated' => $iterated,
			'type'     => $current_type,
		];
	}

	/**
	 * Builds the LEFT JOIN + WHERE fragment that excludes objects whose
	 * `mai_views_synced_at` is newer than $skip_cutoff. NULL meta rows
	 * (objects never synced) pass through.
	 *
	 * Returns ['', ''] when $skip_cutoff is null so callers can interpolate
	 * the fragments unconditionally.
	 *
	 * Security: $meta_table, $meta_col, and $source_expr are interpolated
	 * directly into SQL. Only the three known WP meta tables and their
	 * matching join columns are accepted; anything else short-circuits to
	 * `['', '']` so a future caller can't introduce SQL injection by
	 * threading user input through these args. $source_expr is constrained
	 * to a small allow-list of known column references for the same reason.
	 * Only $skip_cutoff is prepared via `$wpdb->prepare`.
	 *
	 * @param int|null $skip_cutoff Unix timestamp; rows with meta_value >= this are excluded.
	 * @param string   $meta_table  Meta table name, e.g. $wpdb->postmeta.
	 * @param string   $meta_col    Meta-side join column: 'post_id', 'term_id', or 'user_id'.
	 * @param string   $source_expr Source-side join expression, e.g. 'ID' or 't.term_id'.
	 *
	 * @return array{0:string,1:string} [join_sql, where_sql].
	 */
	private static function build_synced_filter( ?int $skip_cutoff, string $meta_table, string $meta_col, string $source_expr ): array {
		if ( null === $skip_cutoff ) {
			return [ '', '' ];
		}

		global $wpdb;

		$allowed_tables  = [ $wpdb->postmeta, $wpdb->termmeta, $wpdb->usermeta ];
		$allowed_cols    = [ 'post_id', 'term_id', 'user_id' ];
		$allowed_sources = [ 'ID', 't.term_id', 'post_author' ];

		if ( ! in_array( $meta_table, $allowed_tables, true )
			|| ! in_array( $meta_col, $allowed_cols, true )
			|| ! in_array( $source_expr, $allowed_sources, true ) ) {
			return [ '', '' ];
		}

		$join  = " LEFT JOIN $meta_table synced ON synced.$meta_col = $source_expr AND synced.meta_key = 'mai_views_synced_at'";
		$where = $wpdb->prepare(
			' AND ( synced.meta_value IS NULL OR CAST(synced.meta_value AS UNSIGNED) < %d )',
			$skip_cutoff
		);

		return [ $join, $where ];
	}

	/**
	 * Persists the post_type archive option arrays from $state.
	 *
	 * @param array $state Shared state from prepare_warm_state().
	 *
	 * @return void
	 */
	private static function persist_warm_pt_options( array $state ): void {
		update_option( 'mai_analytics_post_type_views', $state['pt_views'], false );
		update_option( 'mai_analytics_post_type_views_web', $state['pt_views_web'], false );
		update_option( 'mai_analytics_post_type_trending', $state['pt_trending'], false );
		update_option( 'mai_analytics_post_type_views_synced_at', $state['pt_synced'], false );
	}

	/**
	 * Collects objects to warm, optionally filtered by type, IDs, post type, or taxonomy.
	 *
	 * When no arguments are provided, returns all public posts, public taxonomy terms,
	 * authors with published posts, and public post type archives.
	 *
	 * @param string|null $type_filter Object type filter: 'post', 'term', 'user', or 'archive'.
	 * @param array       $ids_filter  Optional array of specific IDs to limit to.
	 * @param string|null $post_type   Optional post type slug to filter posts or archives.
	 * @param string|null $taxonomy    Optional taxonomy slug to filter terms.
	 * @param int|null    $skip_cutoff When set, exclude objects whose `mai_views_synced_at`
	 *                                 is >= this Unix timestamp. Filtered at the SQL level
	 *                                 via LEFT JOIN so skipped rows never reach PHP.
	 *
	 * @return array Associative array keyed by type label, each containing arrays of stdClass objects
	 *               with object_id, object_type, and object_key properties.
	 */
	private static function collect_warm_objects( ?string $type_filter, array $ids_filter, ?string $post_type, ?string $taxonomy, ?int $skip_cutoff = null ): array {
		global $wpdb;

		$groups = [];

		// Posts.
		if ( ! $type_filter || 'post' === $type_filter ) {
			$post_types = $post_type ? [ $post_type ] : get_post_types( [ 'public' => true ] );

			foreach ( $post_types as $pt ) {
				$where = $wpdb->prepare(
					"WHERE post_type = %s AND post_status = 'publish'",
					$pt
				);

				if ( $ids_filter ) {
					$placeholders = implode( ',', array_fill( 0, count( $ids_filter ), '%d' ) );
					$where       .= $wpdb->prepare( " AND ID IN ($placeholders)", ...$ids_filter );
				}

				[ $synced_join, $synced_where ] = self::build_synced_filter( $skip_cutoff, $wpdb->postmeta, 'post_id', 'ID' );
				$where                         .= $synced_where;

				// DESC so the most-recent posts (highest IDs) get processed
				// first. On publishing sites the recent posts are the ones the
				// user cares about seeing populated quickly; the long tail of
				// older posts can backfill over time.
				$posts = $wpdb->get_results(
					"SELECT ID FROM {$wpdb->posts} $synced_join $where ORDER BY ID DESC"
				);

				foreach ( $posts as $row ) {
					$obj              = new \stdClass();
					$obj->object_id   = $row->ID;
					$obj->object_type = 'post';
					$obj->object_key  = '';

					$groups['post'][] = $obj;
				}
			}
		}

		// Terms.
		if ( ! $type_filter || 'term' === $type_filter ) {
			$taxonomies = $taxonomy ? [ $taxonomy ] : get_taxonomies( [ 'public' => true ] );

			foreach ( $taxonomies as $tax ) {
				$where = $wpdb->prepare(
					"WHERE tt.taxonomy = %s",
					$tax
				);

				if ( $ids_filter ) {
					$placeholders = implode( ',', array_fill( 0, count( $ids_filter ), '%d' ) );
					$where       .= $wpdb->prepare( " AND t.term_id IN ($placeholders)", ...$ids_filter );
				}

				[ $synced_join, $synced_where ] = self::build_synced_filter( $skip_cutoff, $wpdb->termmeta, 'term_id', 't.term_id' );
				$where                         .= $synced_where;

				$terms = $wpdb->get_results(
					"SELECT t.term_id
					 FROM {$wpdb->terms} t
					 INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
					 $synced_join
					 $where
					 ORDER BY t.term_id DESC"
				);

				foreach ( $terms as $row ) {
					$obj              = new \stdClass();
					$obj->object_id   = $row->term_id;
					$obj->object_type = 'term';
					$obj->object_key  = '';

					$groups['term'][] = $obj;
				}
			}
		}

		// Users (authors with published posts).
		if ( ! $type_filter || 'user' === $type_filter ) {
			$where = '';

			if ( $ids_filter ) {
				$placeholders = implode( ',', array_fill( 0, count( $ids_filter ), '%d' ) );
				$where        = $wpdb->prepare( "AND post_author IN ($placeholders)", ...$ids_filter );
			}

			[ $synced_join, $synced_where ] = self::build_synced_filter( $skip_cutoff, $wpdb->usermeta, 'user_id', 'post_author' );
			$where                         .= $synced_where;

			$authors = $wpdb->get_results(
				"SELECT DISTINCT post_author
				 FROM {$wpdb->posts}
				 $synced_join
				 WHERE post_status = 'publish'
				   AND post_type IN ('" . implode( "','", array_map( 'esc_sql', get_post_types( [ 'public' => true ] ) ) ) . "')
				   $where
				 ORDER BY post_author ASC"
			);

			foreach ( $authors as $row ) {
				$obj              = new \stdClass();
				$obj->object_id   = $row->post_author;
				$obj->object_type = 'user';
				$obj->object_key  = '';

				$groups['user'][] = $obj;
			}
		}

		// Post type archives. Stored in an option (no meta row to JOIN on)
		// so the skip-recent filter is applied here in PHP — the candidate
		// list is bounded by registered post types, which is small.
		if ( ! $type_filter || 'archive' === $type_filter ) {
			$archive_types = $post_type ? [ $post_type ] : get_post_types( [ 'public' => true, 'has_archive' => true ] );
			$pt_synced_map = ( null !== $skip_cutoff ) ? get_option( 'mai_analytics_post_type_views_synced_at', [] ) : [];

			foreach ( $archive_types as $pt ) {
				if ( null !== $skip_cutoff ) {
					$synced_at = (int) ( $pt_synced_map[ $pt ] ?? 0 );

					if ( $synced_at >= $skip_cutoff ) {
						continue;
					}
				}

				$obj              = new \stdClass();
				$obj->object_id   = 0;
				$obj->object_type = 'post_type';
				$obj->object_key  = $pt;

				$groups['archive'][] = $obj;
			}
		}

		return $groups;
	}
}
