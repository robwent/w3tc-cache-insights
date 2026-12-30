<?php
/**
 * WP-CLI commands for the primer. Registered only under WP_CLI.
 *
 * The intended production setup is a real system cron running the prime
 * command — CLI PHP consumes no FPM workers and needs no HTTP loopback into
 * the web stack. Every-minute is fine (a tick with nothing to do is a
 * sub-second stat scan), but nothing breaks on a sparser schedule:
 *
 *     * * * * * cd /path/to/site && wp cache-insights prime >/dev/null 2>&1
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * `wp cache-insights <subcommand>`.
 */
class CLI {

	/**
	 * Run one priming tick: self-test, sitemap sync when stale, stat scan,
	 * gap-fill, then refresh nearly-expired pages.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<n>]
	 * : Max requests this run. Defaults to the batch_size setting.
	 *
	 * [--time-budget=<seconds>]
	 * : Stop after this many seconds. Default unlimited.
	 *
	 * [--force]
	 * : Run even while priming is disabled in settings.
	 *
	 * [--dry-run]
	 * : Scan and report only — no requests, no unlinks.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cache-insights prime
	 *     wp cache-insights prime --dry-run
	 *     wp cache-insights prime --batch=500 --force
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Named args.
	 * @return void
	 */
	public function prime( $args, $assoc_args ) {
		$run_args = array(
			'force'   => isset( $assoc_args['force'] ),
			'dry_run' => isset( $assoc_args['dry-run'] ),
		);
		if ( isset( $assoc_args['batch'] ) ) {
			$run_args['batch'] = (int) $assoc_args['batch'];
		}
		if ( isset( $assoc_args['time-budget'] ) ) {
			$run_args['time_budget'] = (int) $assoc_args['time-budget'];
		}

		$primer  = new Primer(
			static function ( $line ) {
				\WP_CLI::log( $line );
			}
		);
		$summary = $primer->run( $run_args );

		$outcome = sprintf(
			'inventory %d | cold %d | due refresh %d | primed %d | refreshed %d | errors %d',
			$summary['inventory'],
			$summary['cold'],
			$summary['due_refresh'],
			$summary['primed'],
			$summary['refreshed'],
			$summary['errors']
		);

		if ( '' !== $summary['aborted'] && 0 === $summary['primed'] + $summary['refreshed'] && $summary['cold'] > 0 ) {
			\WP_CLI::error( $summary['aborted'] . ' — ' . $outcome );
		}
		if ( '' !== $summary['aborted'] ) {
			\WP_CLI::warning( $summary['aborted'] );
		}
		\WP_CLI::success( $outcome );
	}

	/**
	 * Re-ingest the sitemap into the URL inventory and print the per-child
	 * breakdown.
	 *
	 * ## OPTIONS
	 *
	 * [--url=<sitemap-url>]
	 * : Override the configured/auto-detected sitemap URL for this run.
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Named args.
	 * @return void
	 */
	public function sitemap( $args, $assoc_args ) {
		$sitemap_url = isset( $assoc_args['url'] ) ? (string) $assoc_args['url'] : Primer_Settings::sitemap_url();

		\WP_CLI::log( 'Ingesting ' . $sitemap_url );

		$reader = new Sitemap_Reader();
		$result = Primer_Store::sync_sitemap( $reader->entries( $sitemap_url ) );

		foreach ( $reader->report() as $child ) {
			\WP_CLI::log( sprintf( '  %6d  %s', $child['count'], $child['url'] ) );
			if ( 0 === $child['count'] ) {
				\WP_CLI::warning( 'Child sitemap returned no URLs (fetch/parse failure?): ' . $child['url'] );
			}
		}

		if ( $result['failed'] ) {
			\WP_CLI::error( 'Sitemap returned no URLs (fetch/TLS/parse failure?) — inventory left untouched.' );
		}
		if ( $result['shrink_guarded'] ) {
			\WP_CLI::warning( 'Fetched set shrank suspiciously vs the current inventory — dropped URLs were NOT deactivated.' );
		}

		\WP_CLI::success( sprintf( '%d URLs in sitemap, %d marked as no longer listed.', $result['imported'], $result['removed'] ) );
	}

	/**
	 * Show inventory counts, live warm/cold state and recent runs.
	 *
	 * ## OPTIONS
	 *
	 * [--scan]
	 * : Also stat-scan the inventory for live warm/cold/refresh-due counts.
	 *
	 * @param array $args       Positional args (unused).
	 * @param array $assoc_args Named args.
	 * @return void
	 */
	public function status( $args, $assoc_args ) {
		Primer_Store::ensure_schema();

		$settings = Primer_Settings::all();
		$counts   = Primer_Store::counts();

		\WP_CLI::log( 'Enabled:        ' . ( $settings['enabled'] ? 'yes' : 'no' ) );
		\WP_CLI::log( 'Request mode:   ' . $settings['request_mode'] . ( 'loopback' === $settings['request_mode'] ? ' (' . $settings['origin_ip'] . ( ! empty( $settings['origin_port'] ) ? ':' . $settings['origin_port'] : '' ) . ')' : '' ) );
		\WP_CLI::log( 'Sitemap:        ' . Primer_Settings::sitemap_url() );
		\WP_CLI::log( 'Synced:         ' . ( Primer_Store::synced_at() ? gmdate( 'Y-m-d H:i:s', Primer_Store::synced_at() ) . ' UTC' : 'never' ) );
		\WP_CLI::log( 'Inventory:      ' . $counts['in_sitemap'] . ' in sitemap (' . $counts['total'] . ' total, ' . $counts['errored'] . ' erroring)' );
		\WP_CLI::log( 'Load ceiling:   ' . ( Primer_Settings::effective_max_load() ?: 'disabled' ) );

		if ( isset( $assoc_args['scan'] ) ) {
			$supported = Cache_Map::supported();
			if ( true !== $supported ) {
				\WP_CLI::error( $supported );
			}

			$lifetime    = Cache_Map::lifetime();
			$refresh_age = $lifetime > 0 ? (int) floor( $lifetime * (int) $settings['refresh_threshold_pct'] / 100 ) : 0;
			$warm        = 0;
			$cold        = 0;
			$failing     = 0;
			$due         = 0;
			$oldest      = 0;

			clearstatcache();
			foreach ( Primer_Store::inventory( (int) $settings['retry_failed_hours'] ) as $row ) {
				$age = Cache_Map::age( (string) $row['url'] );
				if ( null === $age ) {
					if ( ! empty( $row['failing_recent'] ) ) {
						++$failing;
					} else {
						++$cold;
					}
					continue;
				}
				++$warm;
				$oldest = max( $oldest, $age );
				if ( $refresh_age > 0 && $age >= $refresh_age ) {
					++$due;
				}
			}

			\WP_CLI::log( 'Warm:           ' . $warm );
			\WP_CLI::log( 'Cold:           ' . $cold );
			\WP_CLI::log( 'Failing:        ' . $failing . ' (recent failed attempt, in retry backoff)' );
			\WP_CLI::log( 'Due refresh:    ' . $due );
			\WP_CLI::log( 'Oldest cache:   ' . ( $oldest ? human_time_diff( time() - $oldest ) : '-' ) );
		}

		$runs = Primer_Store::runs();
		if ( $runs ) {
			\WP_CLI::log( 'Recent runs:' );
			foreach ( array_slice( $runs, 0, 5 ) as $run ) {
				\WP_CLI::log( sprintf(
					'  %s  primed %d, refreshed %d, errors %d%s',
					gmdate( 'Y-m-d H:i', (int) $run['started_at'] ),
					(int) $run['primed'],
					(int) $run['refreshed'],
					(int) $run['errors'],
					! empty( $run['aborted'] ) ? ' — ' . $run['aborted'] : ''
				) );
			}
		}
	}

	/**
	 * Run the end-to-end self-test: request a URL through the configured
	 * transport, then verify its cache file appeared.
	 *
	 * ## OPTIONS
	 *
	 * [<url>]
	 * : URL to test. Defaults to the self_test_url setting, else the home URL.
	 *
	 * @param array $args Positional args.
	 * @return void
	 */
	public function selftest( $args ) {
		$url  = isset( $args[0] ) ? (string) $args[0] : null;
		$test = Requester::self_test( Primer_Settings::all(), $url, true );

		\WP_CLI::log( 'URL:      ' . $test['url'] );
		\WP_CLI::log( 'Status:   ' . var_export( $test['status'], true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		\WP_CLI::log( 'Timing:   ' . $test['timing_ms'] . 'ms' );
		\WP_CLI::log( 'File:     ' . $test['file'] );
		\WP_CLI::log( 'Exists:   ' . ( $test['file_exists'] ? 'yes' : 'no' ) );

		if ( $test['ok'] ) {
			\WP_CLI::success( 'Transport, vhost routing and URL→cache-path mapping all check out.' );
		} else {
			\WP_CLI::error( $test['error'] );
		}
	}
}
