<?php
/**
 * Maps public URLs to their W3TC Disk: Enhanced cache files.
 *
 * The mapping mirrors W3TC's own key construction (PgCache_ContentGrabber::
 * _get_page_key() for enhanced mode, as enumerated by PgCache_Flush::
 * _flush_url()): {host}/{path}/_index[_slash][_groups][_ssl].html[_gzip],
 * stored under the page_enhanced directory. We deliberately track only the
 * PRIMARY variant — the uncompressed default-group file a real cold visitor's
 * render writes (compression variants are written in the same render) — and
 * the round-trip self-test (request a URL, stat the file) proves the mapping
 * against the running config before any run trusts it.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * URL → cache-file mapping and filesystem checks for the primer.
 */
class Cache_Map {

	/**
	 * Resolve a W3TC cache sub-directory, preferring W3TC's own helper and
	 * constants, falling back to the documented layout. (Shared with
	 * Collector, which delegates here.)
	 *
	 * @param string $section Cache section, e.g. 'page_enhanced'.
	 * @return string
	 */
	public static function dir( $section ) {
		if ( 'page_enhanced' === $section && defined( 'W3TC_CACHE_PAGE_ENHANCED_DIR' ) ) {
			return W3TC_CACHE_PAGE_ENHANCED_DIR;
		}

		if ( class_exists( '\W3TC\Util_Environment' ) && method_exists( '\W3TC\Util_Environment', 'cache_dir' ) ) {
			return \W3TC\Util_Environment::cache_dir( $section );
		}

		$base = defined( 'W3TC_CACHE_DIR' ) ? W3TC_CACHE_DIR : WP_CONTENT_DIR . '/cache';
		return $base . DIRECTORY_SEPARATOR . $section;
	}

	/**
	 * Whether priming is possible: page cache on and using Disk: Enhanced
	 * (the only engine whose entries map to real files).
	 *
	 * @return true|string True when supported, otherwise the reason why not.
	 */
	public static function supported() {
		$config = w3tc_config();

		if ( ! $config->get_boolean( 'pgcache.enabled' ) ) {
			return __( 'Page cache is disabled.', 'w3tc-cache-insights' );
		}
		if ( 'file_generic' !== (string) $config->get_string( 'pgcache.engine' ) ) {
			return __( 'Priming requires the Disk: Enhanced page cache engine.', 'w3tc-cache-insights' );
		}

		return true;
	}

	/**
	 * The configured page-cache lifetime (seconds), clamped like W3TC does.
	 * 0 means pages never expire by age.
	 *
	 * @return int
	 */
	public static function lifetime() {
		$lifetime = (int) w3tc_config()->get_integer( 'pgcache.lifetime' );
		if ( $lifetime < 0 ) {
			$lifetime = 0;
		}
		if ( defined( 'W3TC_CACHE_FILE_EXPIRE_MAX' ) && $lifetime > W3TC_CACHE_FILE_EXPIRE_MAX ) {
			$lifetime = W3TC_CACHE_FILE_EXPIRE_MAX;
		}
		return $lifetime;
	}

	/**
	 * Absolute path of the primary cache file for a URL, or null for URLs we
	 * can't map (no host, unsupported scheme).
	 *
	 * Mirrors _get_page_key_urlpart(): lowercase host+path, urldecoded,
	 * double slashes collapsed, /index.php stripped, query dropped, `_slash`
	 * marker for trailing slash, `_ssl` for https, `.html` postfix (`.xml`
	 * for feed URLs when nginx_handle_xml is on). Default (empty) mobile/
	 * referrer/cookie groups — the primary variant.
	 *
	 * @param string $url Absolute URL.
	 * @return string|null
	 */
	public static function file_for( $url ) {
		$parts = wp_parse_url( $url );

		if ( empty( $parts['host'] ) || ( isset( $parts['scheme'] ) && ! in_array( $parts['scheme'], array( 'http', 'https' ), true ) ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$path = isset( $parts['path'] ) ? $parts['path'] : '/';

		$key = strtolower( $host . $path );
		$key = urldecode( $key );
		$key = preg_replace( '~[/\\\\]+~', '/', $key );
		$key = str_replace( '/index.php', '/', $key );

		$slash = ( '/' === substr( $key, -1 ) ) ? '_slash' : '';
		$key   = trim( $key, '/' ) . '/';

		$ssl = ( isset( $parts['scheme'] ) ? 'https' === $parts['scheme'] : is_ssl() ) ? '_ssl' : '';

		$postfix = '.html';
		if ( w3tc_config()->get_boolean( 'pgcache.cache.nginx_handle_xml' )
			&& defined( 'W3TC_FEED_REGEXP' )
			&& isset( $parts['path'] )
			&& preg_match( W3TC_FEED_REGEXP, $parts['path'] ) ) {
			$postfix = '.xml';
		}

		return self::dir( 'page_enhanced' ) . DIRECTORY_SEPARATOR . $key . '_index' . $slash . $ssl . $postfix;
	}

	/**
	 * Whether a URL's primary cache file exists (the page is warm).
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	public static function is_cached( $url ) {
		$file = self::file_for( $url );
		return null !== $file && file_exists( $file );
	}

	/**
	 * Age of a URL's primary cache file in seconds, or null when cold.
	 *
	 * @param string $url Absolute URL.
	 * @return int|null
	 */
	public static function age( $url ) {
		$file = self::file_for( $url );
		if ( null === $file ) {
			return null;
		}

		$mtime = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		return false === $mtime ? null : max( 0, time() - (int) $mtime );
	}

	/**
	 * Delete every live variant of ONE page so its next request re-renders.
	 *
	 * All variants of a URL live as `_index*` files directly in the page's
	 * own directory (child pages live in subdirectories, which are never
	 * touched). `_old` copies and `.htaccess` are left alone. This is the
	 * refresh half of "unlink + immediately re-request" — callers must
	 * re-request the URL right after.
	 *
	 * @param string $url Absolute URL.
	 * @return int Number of files removed.
	 */
	public static function unlink_variants( $url ) {
		$file = self::file_for( $url );
		if ( null === $file ) {
			return 0;
		}

		$dir = dirname( $file );
		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$removed = 0;
		$dh      = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		if ( ! $dh ) {
			return 0;
		}

		$entry = readdir( $dh );
		while ( false !== $entry ) {
			if ( 0 === strpos( $entry, '_index' ) && '_old' !== substr( $entry, -4 ) ) {
				$full = $dir . DIRECTORY_SEPARATOR . $entry;
				if ( is_file( $full ) && @unlink( $full ) ) { // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
					++$removed;
				}
			}
			$entry = readdir( $dh );
		}
		closedir( $dh );

		return $removed;
	}
}
