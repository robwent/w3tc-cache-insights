<?php
/**
 * Primer settings, stored in one non-autoloaded option.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the primer's per-site configuration.
 */
class Primer_Settings {

	const OPTION = 'w3tcci_primer_settings';

	/**
	 * Defaults. Priming ships OFF — a fresh install stays a read-only
	 * insights dashboard until this is enabled and a cron is added.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'               => false,
			// 'public' = plain request to the site URL (right for non-APO/
			// non-CF sites and the shared-hosting fallback). 'loopback' =
			// CURLOPT_RESOLVE to origin_ip with real SNI/Host — required where
			// an edge (Cloudflare APO / cache-everything) caches HTML.
			'request_mode'          => 'public',
			'origin_ip'             => '127.0.0.1',
			// Loopback only. 0 = the URL's own port (443/80). Set it where a
			// reverse proxy that caches HTML sits on 443 in front of the web
			// server (cPanel + Engintron: Apache on 8443/8080), so priming
			// requests reach the server that writes W3TC's cache files.
			'origin_port'           => 0,
			// Captured from $_SERVER on settings reads (web request only —
			// CLI has no server vars); offered in the UI as an alternative
			// for hosts whose vhost doesn't answer on loopback.
			'detected_ip'           => '',
			// Loopback targets present CF-origin/self-signed certs.
			'verify_tls'            => false,
			// 1-min load average above which a run stops. 0 = auto
			// (0.75 × core count); negative disables the check.
			'max_load'              => 0.0,
			'batch_size'            => 100,
			'delay_ms'              => 250,
			// Refresh a page when its cache age exceeds this % of
			// pgcache.lifetime (never when lifetime is 0).
			'refresh_threshold_pct' => 95,
			// Cold URLs whose last prime attempt failed (404/301, transport
			// error, or 200 excluded from caching) are retried only after
			// this many hours, not every tick. 0 = always retry.
			'retry_failed_hours'    => 12,
			'user_agent'            => 'W3TC-Cache-Primer/' . W3TCCI_VERSION . ' (+https://github.com/robwent/w3tc-cache-insights)',
			// Empty = auto-detect (Yoast/Rank Math sitemap_index.xml, else
			// core wp-sitemap.xml).
			'sitemap_url'           => '',
			// Re-ingest the sitemap when the inventory is older than this.
			'sitemap_ttl_hours'     => 12,
			// URL the end-to-end self-test requests. Empty = home URL.
			'self_test_url'         => '',
			// 'system' (WP-CLI on a real cron, preferred) or 'wpcron'
			// (fallback for hosts without CLI/cron access).
			'scheduler'             => 'system',
			'request_timeout'       => 60,
		);
	}

	/**
	 * All settings, merged over defaults.
	 *
	 * Bypasses the object cache: settings are saved from wp-admin and read
	 * by CLI runs (and vice versa), and on persistent-object-cache sites
	 * one side's stale cache would silently ignore the other side's writes.
	 *
	 * @return array
	 */
	public static function all() {
		$stored = Primer_Store::fresh_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Merge + persist updates (unknown keys are dropped, values coerced to
	 * the default's type).
	 *
	 * @param array $updates key => value.
	 * @return array The stored settings after the update.
	 */
	public static function update( $updates ) {
		$defaults = self::defaults();
		$current  = self::all();

		foreach ( $updates as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}

			if ( is_bool( $defaults[ $key ] ) ) {
				$current[ $key ] = (bool) $value;
			} elseif ( is_int( $defaults[ $key ] ) ) {
				$current[ $key ] = (int) $value;
			} elseif ( is_float( $defaults[ $key ] ) ) {
				$current[ $key ] = (float) $value;
			} else {
				$current[ $key ] = sanitize_text_field( (string) $value );
			}
		}

		if ( ! in_array( $current['request_mode'], array( 'public', 'loopback' ), true ) ) {
			$current['request_mode'] = 'public';
		}
		if ( $current['origin_port'] < 0 || $current['origin_port'] > 65535 ) {
			$current['origin_port'] = 0;
		}
		if ( ! in_array( $current['scheduler'], array( 'system', 'wpcron' ), true ) ) {
			$current['scheduler'] = 'system';
		}

		update_option( self::OPTION, $current, false );

		return $current;
	}

	/**
	 * The sitemap URL to ingest: the configured one, else Yoast's index when
	 * Yoast or Rank Math is active, else core's wp-sitemap.xml.
	 *
	 * @return string
	 */
	public static function sitemap_url() {
		$configured = (string) self::get( 'sitemap_url' );
		if ( '' !== $configured ) {
			return $configured;
		}

		if ( defined( 'WPSEO_VERSION' ) ) {
			return home_url( '/sitemap_index.xml' );
		}

		// Rank Math only replaces core sitemaps when its Sitemap module is on.
		if ( class_exists( '\\RankMath\\Helper' ) && is_callable( array( '\\RankMath\\Helper', 'is_module_active' ) ) && \RankMath\Helper::is_module_active( 'sitemap' ) ) {
			return home_url( '/sitemap_index.xml' );
		}

		return home_url( '/wp-sitemap.xml' );
	}

	/**
	 * The effective load ceiling: explicit value, or 0.75 × detected cores
	 * when set to auto (0). Negative = check disabled (returns 0.0).
	 *
	 * @return float 0.0 disables the check.
	 */
	public static function effective_max_load() {
		$configured = (float) self::get( 'max_load' );

		if ( $configured < 0 ) {
			return 0.0;
		}
		if ( $configured > 0 ) {
			return $configured;
		}

		$cores = 4;
		if ( is_readable( '/proc/cpuinfo' ) ) {
			$found = preg_match_all( '/^processor\s*:/m', (string) @file_get_contents( '/proc/cpuinfo' ) ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
			if ( $found > 0 ) {
				$cores = $found;
			}
		}

		return round( $cores * 0.75, 2 );
	}

	/**
	 * Remember the server IP seen during a web request, as a loopback-target
	 * suggestion for the settings UI. No-op under CLI (no server vars) or
	 * when unchanged.
	 *
	 * @return void
	 */
	public static function capture_detected_ip() {
		$ip = '';
		foreach ( array( 'SERVER_ADDR', 'LOCAL_ADDR' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
				$ip = (string) rest_is_ip_address( wp_unslash( $_SERVER[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				break;
			}
		}

		if ( '' !== $ip && false !== $ip && $ip !== self::get( 'detected_ip' ) ) {
			self::update( array( 'detected_ip' => $ip ) );
		}
	}
}
