<?php
/**
 * The priming engine: converge the origin page_enhanced cache to warm.
 *
 * Per run: self-test → refresh inventory if stale → stat-scan the whole
 * inventory (the filesystem IS the cache state — no state column to drift)
 * → crawl true gaps first (cold for visitors right now), then refresh
 * nearly-expired pages (unlink + immediately re-request, so a page never
 * reaches the age where GC would leave it cold for a whole cron interval).
 * Load-aware throughout: sprint when idle, back off when busy.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates one priming run.
 */
class Primer {

	/**
	 * Progress callback (CLI verbosity), receives one line per event.
	 *
	 * @var callable|null
	 */
	private $on_progress = null;

	/**
	 * Held run-lock handle (flock), or null.
	 *
	 * @var resource|null
	 */
	private $lock_handle = null;

	/**
	 * Constructor.
	 *
	 * @param callable|null $on_progress Optional progress line consumer.
	 */
	public function __construct( $on_progress = null ) {
		$this->on_progress = $on_progress;
	}

	/**
	 * Execute one run.
	 *
	 * @param array $args {
	 *     Optional overrides.
	 *
	 *     @type int  $batch       Max requests this run (default: batch_size setting).
	 *     @type int  $time_budget Max seconds this run (0 = unlimited; WP-Cron uses a small budget).
	 *     @type bool $force       Run even when the enabled toggle is off (explicit CLI invocation).
	 *     @type bool $dry_run     Scan + report only, no requests, no unlinks.
	 * }
	 * @return array Run summary (also appended to the run history unless dry-run).
	 */
	public function run( $args = array() ) {
		$settings = Primer_Settings::all();
		$summary  = array(
			'started_at'    => time(),
			'finished_at'   => 0,
			'trigger'       => defined( 'WP_CLI' ) && WP_CLI ? 'cli' : 'wpcron',
			'dry_run'       => ! empty( $args['dry_run'] ),
			'inventory'     => 0,
			'cold'          => 0,
			'due_refresh'   => 0,
			'primed'        => 0,
			'refreshed'     => 0,
			'errors'        => 0,
			'failing_skipped' => 0,
			'load_backoffs' => 0,
			'aborted'       => '',
		);

		if ( empty( $settings['enabled'] ) && empty( $args['force'] ) ) {
			return $this->finish( $summary, 'priming is disabled in settings (use --force for a manual run)' );
		}

		$supported = Cache_Map::supported();
		if ( true !== $supported ) {
			return $this->finish( $summary, $supported );
		}

		Primer_Store::ensure_schema();

		// Overlap guard: a cold-convergence run can outlast the cron
		// interval (a batch of multi-second renders), and stacked runs would
		// double-crawl the same cold list and multiply load. flock is
		// released by the OS even if the process dies, so there are no stale
		// locks to manage. Dry-runs are read-only and skip the lock.
		if ( empty( $args['dry_run'] ) && ! $this->acquire_lock() ) {
			$summary['aborted']     = 'another priming run is already in progress';
			$summary['finished_at'] = time();
			$this->progress( 'Skipped: another priming run is already in progress.' );
			// Deliberately NOT logged to run history — during a long
			// convergence every skipped tick would flood the capped log.
			return $summary;
		}

		// 1. Self-test: prove transport + vhost + URL→path mapping before
		// trusting any scan result.
		if ( empty( $args['dry_run'] ) ) {
			$test = Requester::self_test( $settings );
			if ( ! $test['ok'] ) {
				return $this->finish( $summary, 'self-test failed: ' . $test['error'] . ' (url: ' . $test['url'] . ', expected file: ' . $test['file'] . ')' );
			}
			$this->progress( 'Self-test OK (' . $test['timing_ms'] . 'ms): ' . $test['url'] );
		}

		// 2. Inventory, re-ingested when stale.
		$max_age = max( 1, (int) $settings['sitemap_ttl_hours'] ) * HOUR_IN_SECONDS;
		if ( time() - Primer_Store::synced_at() > $max_age ) {
			$reader = new Sitemap_Reader();
			$synced = Primer_Store::sync_sitemap( $reader->entries( Primer_Settings::sitemap_url() ) );

			if ( $synced['failed'] ) {
				// Keep working from the existing inventory; retried next run.
				$this->progress( 'Sitemap sync FAILED (no URLs fetched) — keeping existing inventory' );
			} else {
				$this->progress( 'Sitemap sync: ' . $synced['imported'] . ' URLs' . ( $synced['shrink_guarded'] ? ' (shrink-guarded, kept previous inventory)' : '' ) );
			}
		}

		$inventory            = Primer_Store::inventory( (int) $settings['retry_failed_hours'] );
		$summary['inventory'] = count( $inventory );

		if ( 0 === $summary['inventory'] ) {
			return $this->finish( $summary, 'inventory is empty — check the sitemap URL' );
		}

		// 3. Stat scan. Missing primary = cold; age past the threshold =
		// due for refresh (only when the cache expires by age at all).
		// Cold rows whose last attempt recently failed (404/301 stale
		// sitemap rows, pages excluded from caching) sit out the backoff
		// window instead of burning a render every tick.
		$lifetime    = Cache_Map::lifetime();
		$refresh_age = $lifetime > 0 ? (int) floor( $lifetime * max( 1, min( 100, (int) $settings['refresh_threshold_pct'] ) ) / 100 ) : 0;

		$cold    = array();
		$refresh = array();

		clearstatcache();
		foreach ( $inventory as $row ) {
			$id  = (int) $row['id'];
			$url = (string) $row['url'];
			$age = Cache_Map::age( $url );

			if ( null === $age ) {
				if ( ! empty( $row['failing_recent'] ) ) {
					++$summary['failing_skipped'];
					continue;
				}
				$cold[ $id ] = $url;
			} elseif ( $refresh_age > 0 && $age >= $refresh_age ) {
				$refresh[ $id ] = $url;
			}
		}

		$summary['cold']        = count( $cold );
		$summary['due_refresh'] = count( $refresh );
		$this->progress( 'Scan: ' . $summary['inventory'] . ' URLs, ' . $summary['cold'] . ' cold, ' . $summary['due_refresh'] . ' due refresh, ' . $summary['failing_skipped'] . ' failing (in backoff)' );

		if ( ! empty( $args['dry_run'] ) ) {
			$summary['finished_at'] = time();
			return $summary;
		}

		// 4./5. Gap-fill, then refresh, under one shared budget.
		$budget   = isset( $args['batch'] ) ? max( 1, (int) $args['batch'] ) : max( 1, (int) $settings['batch_size'] );
		$deadline = ! empty( $args['time_budget'] ) ? time() + (int) $args['time_budget'] : 0;
		$max_load = Primer_Settings::effective_max_load();
		$delay_us = max( 0, (int) $settings['delay_ms'] ) * 1000;
		$made     = 0;

		// Transport circuit breaker: consecutive CURL-LEVEL failures mean
		// requests aren't reaching the origin at all — burning the rest of
		// the batch is pure load. Data/page-level failures (404/301 stale
		// rows, 200s that write no file because the page is excluded from
		// caching) do NOT count — those are per-URL conditions, handled by
		// the retry backoff. A genuinely edge-intercepted transport (all
		// 200-no-file) costs at most one batch per backoff window and shows
		// up unmissably in the run history as errors with zero primed.
		$transport_failures = 0;

		foreach ( array( 'prime' => $cold, 'refresh' => $refresh ) as $phase => $urls ) {
			foreach ( $urls as $id => $url ) {
				if ( $made >= $budget ) {
					$summary['aborted'] = 'request budget reached';
					break 2;
				}
				if ( $deadline && time() >= $deadline ) {
					$summary['aborted'] = 'time budget reached';
					break 2;
				}
				if ( $this->load_too_high( $max_load ) ) {
					++$summary['load_backoffs'];
					$summary['aborted'] = 'server load too high';
					break 2;
				}

				if ( $made > 0 && $delay_us > 0 ) {
					usleep( $delay_us );
				}

				if ( 'refresh' === $phase ) {
					Cache_Map::unlink_variants( $url );
				}

				$result = Requester::fetch( $url, $settings, true );
				++$made;

				$ok  = 200 === $result['status'] && Cache_Map::is_cached( $url );
				$err = $result['error'];
				if ( ! $ok && '' === $err && 200 === $result['status'] ) {
					$reason = Requester::diagnose( $result );
					$err    = '' !== $reason ? 'no cache file written: ' . $reason : 'no cache file written (page excluded from caching?)';
				}
				unset( $result['body'] );

				Primer_Store::record_result( $id, $result['status'], $result['timing_ms'], $ok ? '' : $err );

				if ( $ok ) {
					$transport_failures = 0;
					++$summary[ 'prime' === $phase ? 'primed' : 'refreshed' ];
					$this->progress( ucfirst( $phase ) . 'd (' . $result['timing_ms'] . 'ms): ' . $url );
				} else {
					++$summary['errors'];
					$this->progress( 'Failed [' . var_export( $result['status'], true ) . '] ' . $url . ( $err ? ' — ' . $err : '' ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

					if ( '' !== $result['error'] ) {
						if ( ++$transport_failures >= 3 ) {
							$summary['aborted'] = 'transport failure streak — prime requests are failing at the connection level';
							break 2;
						}
					}
				}
			}
		}

		$summary['finished_at'] = time();
		Primer_Store::log_run( $summary );
		$this->release_lock();

		return $summary;
	}

	/**
	 * Try to take the cross-process run lock (non-blocking).
	 *
	 * The lock file lives in the W3TC cache dir (always writable on a
	 * working W3TC site). If the file can't even be opened we proceed
	 * unlocked rather than deadlock priming forever on a permissions quirk.
	 *
	 * @return bool Whether this process may run.
	 */
	private function acquire_lock() {
		$dir = defined( 'W3TC_CACHE_DIR' ) ? W3TC_CACHE_DIR : WP_CONTENT_DIR . '/cache';
		if ( ! is_dir( $dir ) ) {
			$dir = get_temp_dir();
		}

		$handle = @fopen( rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR . 'w3tcci-prime.lock', 'c' ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			return true;
		}

		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			return false;
		}

		$this->lock_handle = $handle;
		return true;
	}

	/**
	 * Release the run lock (also released by the OS on process exit).
	 *
	 * @return void
	 */
	private function release_lock() {
		if ( $this->lock_handle ) {
			flock( $this->lock_handle, LOCK_UN );
			fclose( $this->lock_handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$this->lock_handle = null;
		}
	}

	/**
	 * Whether the 1-minute load average exceeds the ceiling. A ceiling of 0
	 * or a platform without a load API (Windows/Laragon) disables the check.
	 *
	 * @param float $max_load Load ceiling.
	 * @return bool
	 */
	private function load_too_high( $max_load ) {
		if ( $max_load <= 0 || ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}

		$load = sys_getloadavg();

		return is_array( $load ) && isset( $load[0] ) && (float) $load[0] > $max_load;
	}

	/**
	 * Close out an aborted run.
	 *
	 * @param array  $summary Summary so far.
	 * @param string $reason  Abort reason.
	 * @return array
	 */
	private function finish( $summary, $reason ) {
		$summary['aborted']     = $reason;
		$summary['finished_at'] = time();

		if ( empty( $summary['dry_run'] ) ) {
			Primer_Store::log_run( $summary );
		}
		$this->release_lock();
		$this->progress( 'Aborted: ' . $reason );

		return $summary;
	}

	/**
	 * Emit a progress line.
	 *
	 * @param string $line Message.
	 * @return void
	 */
	private function progress( $line ) {
		if ( null !== $this->on_progress ) {
			call_user_func( $this->on_progress, $line );
		}
	}
}
