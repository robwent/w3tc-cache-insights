<?php
/**
 * The primer's URL inventory table and run history.
 *
 * The table stores inventory + crawl history ONLY — there is deliberately no
 * cache-state column. Warm/cold is read from the filesystem (a stat per URL)
 * at run time, so it can never drift from reality.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Schema + queries for {prefix}w3tcci_urls and the run-summary log.
 */
class Primer_Store {

	const DB_VERSION        = 1;
	const DB_VERSION_OPTION = 'w3tcci_db_version';
	const RUNS_OPTION       = 'w3tcci_primer_runs';
	const MAX_RUNS          = 30;

	const SOURCE_SITEMAP = 'sitemap';

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'w3tcci_urls';
	}

	/**
	 * Read an option straight from the DB, bypassing the object cache.
	 *
	 * The primer writes these options from CLI and reads them from wp-admin
	 * (and vice versa). On persistent-object-cache sites a CLI write can
	 * stay invisible to the web side (stale per-option / notoptions cache
	 * entries that the CLI's invalidation never reliably clears), so the
	 * panel would report "synced never" against a populated inventory.
	 * These reads are admin/CLI-only and rare — correctness beats the
	 * saved query.
	 *
	 * @param string $option  Option name.
	 * @param mixed  $default Default when unset.
	 * @return mixed
	 */
	public static function fresh_option( $option, $default ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( $option, $default );
	}

	/**
	 * Create/upgrade the table (dbDelta). Called on activation and lazily
	 * from entry points, version-gated so it normally costs one option read.
	 *
	 * @return void
	 */
	public static function ensure_schema() {
		if ( (int) self::fresh_option( self::DB_VERSION_OPTION, 0 ) >= self::DB_VERSION ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				url varchar(2000) NOT NULL,
				url_hash char(40) NOT NULL,
				source varchar(20) NOT NULL DEFAULT 'sitemap',
				sitemap_type varchar(64) DEFAULT NULL,
				in_sitemap tinyint(1) NOT NULL DEFAULT 1,
				lastmod datetime DEFAULT NULL,
				last_primed_at datetime DEFAULT NULL,
				last_status smallint(5) unsigned DEFAULT NULL,
				last_timing_ms int(10) unsigned DEFAULT NULL,
				last_error varchar(255) DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY url_hash (url_hash),
				KEY in_sitemap (in_sitemap),
				KEY last_primed_at (last_primed_at)
			) {$charset};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * sha1 identity for a URL (varchar too long for a unique key).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function hash_for( $url ) {
		return sha1( $url );
	}

	/**
	 * Upsert sitemap entries and mark rows that dropped out of the sitemap,
	 * guarded against a partial sitemap response gutting the inventory.
	 *
	 * @param array $entries Arrays with url, lastmod (string|null), sitemap_type (string|null).
	 * @return array{imported:int,removed:int,shrink_guarded:bool,failed:bool}
	 */
	public static function sync_sitemap( $entries ) {
		global $wpdb;

		self::ensure_schema();

		// An empty fetch is a failure (site mid-deploy, TLS problem, wrong
		// URL) — keep the existing inventory AND the stale synced_at, so the
		// next run retries instead of trusting a bad read for hours.
		if ( empty( $entries ) ) {
			return array(
				'imported'       => 0,
				'removed'        => 0,
				'shrink_guarded' => false,
				'failed'         => true,
			);
		}

		$table = self::table();
		$seen  = array();
		$rows  = array();

		foreach ( $entries as $entry ) {
			$url  = (string) $entry['url'];
			$hash = self::hash_for( $url );

			if ( '' === $url || isset( $seen[ $hash ] ) ) {
				continue;
			}
			$seen[ $hash ] = true;

			$lastmod = null;
			if ( ! empty( $entry['lastmod'] ) ) {
				$ts      = strtotime( (string) $entry['lastmod'] );
				$lastmod = $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
			}

			$rows[] = array( $url, $hash, self::SOURCE_SITEMAP, isset( $entry['sitemap_type'] ) ? (string) $entry['sitemap_type'] : null, 1, $lastmod );
		}

		foreach ( array_chunk( $rows, 200 ) as $chunk ) {
			$placeholders = array();
			$values       = array();

			foreach ( $chunk as $row ) {
				$placeholders[] = '(%s,%s,%s,%s,%d,%s)';
				array_push( $values, ...$row );
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (url, url_hash, source, sitemap_type, in_sitemap, lastmod)
					VALUES " . implode( ',', $placeholders ) . '
					ON DUPLICATE KEY UPDATE
						url = VALUES(url), source = VALUES(source), sitemap_type = VALUES(sitemap_type),
						in_sitemap = VALUES(in_sitemap), lastmod = VALUES(lastmod)',
					$values
				)
			);
		}

		// Deactivate (never delete) rows no longer in the sitemap — unless
		// the fetched set shrank suspiciously (site mid-deploy, sitemap
		// hiccup), in which case keep the current inventory.
		$removed        = 0;
		$shrink_guarded = false;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$current = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE in_sitemap = 1" );

		if ( count( $seen ) >= $current * 0.5 ) {
			$hash_chunks = array_chunk( array_keys( $seen ), 500 );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "UPDATE {$table} SET in_sitemap = 0 WHERE in_sitemap = 1" );
			foreach ( $hash_chunks as $chunk ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET in_sitemap = 1 WHERE url_hash IN ({$in})", $chunk ) );
			}
			$removed = max( 0, $current - count( $seen ) );
		} else {
			$shrink_guarded = $current > 0;
		}

		update_option( 'w3tcci_sitemap_synced_at', time(), false );

		return array(
			'imported'       => count( $seen ),
			'removed'        => $removed,
			'shrink_guarded' => $shrink_guarded,
			'failed'         => false,
		);
	}

	/**
	 * When the inventory was last synced from the sitemap (0 = never).
	 *
	 * @return int Unix timestamp.
	 */
	public static function synced_at() {
		return (int) self::fresh_option( 'w3tcci_sitemap_synced_at', 0 );
	}

	/**
	 * Every in-sitemap URL — the scan set. ~80 bytes/URL, so even a 50k-page
	 * site is a few MB in a CLI process.
	 *
	 * Ordered never-primed-first, then stalest-first (the intranet
	 * crawler's proven ordering), so when a run is cut short by its budget
	 * or a load backoff, the next run naturally resumes where it left off
	 * instead of re-priming the same head of the list.
	 *
	 * Each row carries `failing_recent`: its last prime attempt was within
	 * $retry_hours AND failed (non-200, transport error, or 200 that wrote
	 * no cache file — a page excluded from caching). Cold-but-failing rows
	 * are retried on that slow clock instead of every tick, so a stale
	 * sitemap URL or an uncacheable page can't burn a render every minute
	 * forever. 0 hours = nothing is considered failing (retry always).
	 *
	 * @param int $retry_hours Backoff window for failed attempts.
	 * @return array<int,array{id:string,url:string,failing_recent:string}>
	 */
	public static function inventory( $retry_hours = 0 ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT id, url,
					( last_primed_at IS NOT NULL
						AND last_primed_at > UTC_TIMESTAMP() - INTERVAL %d HOUR
						AND ( last_status IS NULL OR last_status <> 200 OR last_error IS NOT NULL )
					) AS failing_recent
				FROM {$table} WHERE in_sitemap = 1
				ORDER BY last_primed_at IS NOT NULL, last_primed_at ASC, id ASC",
				max( 0, (int) $retry_hours )
			),
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * In-sitemap rows whose LAST prime attempt failed (any age — in or out
	 * of the retry backoff), newest attempt first. Powers the admin panel's
	 * "why is it failing" table: url, HTTP status, recorded error and the
	 * attempt time as a unix timestamp.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array{url:string,last_status:int|null,last_error:string|null,attempted_at:int}>
	 */
	public static function failing( $limit = 100 ) {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT url, last_status, last_error, last_primed_at
				FROM {$table}
				WHERE in_sitemap = 1 AND last_primed_at IS NOT NULL
					AND ( last_status IS NULL OR last_status <> 200 OR last_error IS NOT NULL )
				ORDER BY last_primed_at DESC
				LIMIT %d",
				max( 1, (int) $limit )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'url'          => (string) $row['url'],
				'last_status'  => null === $row['last_status'] ? null : (int) $row['last_status'],
				'last_error'   => $row['last_error'],
				'attempted_at' => (int) strtotime( $row['last_primed_at'] . ' UTC' ),
			);
		}
		return $out;
	}

	/**
	 * Record the outcome of one prime/refresh request.
	 *
	 * @param int      $id        Row id.
	 * @param int|null $status    HTTP status (null on transport error).
	 * @param int|null $timing_ms Request duration.
	 * @param string   $error     Transport error message, if any.
	 * @return void
	 */
	public static function record_result( $id, $status, $timing_ms, $error = '' ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'last_primed_at' => gmdate( 'Y-m-d H:i:s' ),
				'last_status'    => $status,
				'last_timing_ms' => $timing_ms,
				'last_error'     => '' === $error ? null : substr( $error, 0, 255 ),
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Inventory counts for status displays.
	 *
	 * @return array{total:int,in_sitemap:int,errored:int}
	 */
	public static function counts() {
		global $wpdb;
		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			"SELECT COUNT(*) AS total,
				SUM(in_sitemap = 1) AS in_sitemap,
				SUM(in_sitemap = 1 AND last_status IS NOT NULL AND (last_status = 0 OR last_status >= 400)) AS errored
			FROM {$table}",
			ARRAY_A
		);

		return array(
			'total'      => isset( $row['total'] ) ? (int) $row['total'] : 0,
			'in_sitemap' => isset( $row['in_sitemap'] ) ? (int) $row['in_sitemap'] : 0,
			'errored'    => isset( $row['errored'] ) ? (int) $row['errored'] : 0,
		);
	}

	/**
	 * Append a run summary to the capped history (non-autoloaded option).
	 *
	 * @param array $summary Run summary.
	 * @return void
	 */
	public static function log_run( $summary ) {
		$runs = self::runs();

		array_unshift( $runs, $summary );
		update_option( self::RUNS_OPTION, array_slice( $runs, 0, self::MAX_RUNS ), false );
	}

	/**
	 * Recent run summaries, newest first.
	 *
	 * @return array[]
	 */
	public static function runs() {
		$runs = self::fresh_option( self::RUNS_OPTION, array() );
		return is_array( $runs ) ? $runs : array();
	}
}
