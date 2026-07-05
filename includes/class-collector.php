<?php
/**
 * Reads current cache state from W3TC using only its "live snapshot" surface —
 * never the Pro/debug-only history counters.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Gathers what W3TC is currently caching.
 */
class Collector {

	const SNAPSHOT_TRANSIENT = 'w3tcci_snapshot';

	/**
	 * Cache modules we understand, mapped to their config prefix, display
	 * label and (for disk engines) the cache sub-directory / "section".
	 *
	 * @var array<string,array<string,string>>
	 */
	private $modules = array(
		'pgcache'     => array(
			'label'   => 'Page Cache',
			'section' => 'page_enhanced',
		),
		'dbcache'     => array(
			'label'   => 'Database Cache',
			'section' => 'db',
		),
		'objectcache' => array(
			'label'   => 'Object Cache',
			'section' => 'object',
		),
		'minify'      => array(
			'label'   => 'Minify',
			'section' => 'minify',
		),
	);

	/**
	 * Engine codes that live on disk (measurable by a directory walk).
	 *
	 * @var string[]
	 */
	private $disk_engines = array( 'file', 'file_generic' );

	/**
	 * Cheap, always-instant overview: which modules are on and what engine
	 * each uses. No filesystem or network access — safe to call on any load.
	 *
	 * @return array
	 */
	public function get_overview() {
		$config  = w3tc_config();
		$modules = array();

		foreach ( $this->modules as $key => $meta ) {
			$enabled = $config->get_boolean( $key . '.enabled' );
			$engine  = (string) $config->get_string( $key . '.engine' );

			$modules[ $key ] = array(
				'key'          => $key,
				'label'        => $meta['label'],
				'enabled'      => $enabled,
				'engine'       => $engine,
				'engine_label' => $this->engine_label( $engine, $key ),
				'type'         => $this->engine_type( $engine ),
			);
		}

		return array(
			'w3tc_version'         => Plugin::w3tc_version(),
			'w3tc_version_tested'  => W3TCCI_MIN_W3TC_VERSION,
			'modules'              => $modules,
		);
	}

	/**
	 * Full snapshot including sizes / entry counts / backend stats.
	 *
	 * The expensive parts (disk walks) are throttled behind a transient so a
	 * dashboard refresh — or an accidental hammering of the REST route — never
	 * translates into repeated full-tree scans. Pass $force to bypass.
	 *
	 * @param bool $force Recompute even if a cached snapshot exists.
	 * @return array
	 */
	public function get_snapshot( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::SNAPSHOT_TRANSIENT );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$overview = $this->get_overview();
		$deadline = time() + (int) apply_filters( 'w3tcci_walk_timeout', 10 );

		foreach ( $overview['modules'] as $key => &$module ) {
			if ( 'disk' === $module['type'] && $module['enabled'] ) {
				$size = $this->measure_disk_module( $this->modules[ $key ]['section'], $deadline );

				$module['bytes']            = $size['bytes'];
				$module['items']            = $size['items'];
				$module['bytes_human']      = size_format( $size['bytes'], 2 );
				$module['timeout_occurred'] = $size['timeout_occurred'];
			}
		}
		unset( $module );

		$snapshot = array(
			'generated_at' => time(),
			'cached'       => false,
			'w3tc_version' => $overview['w3tc_version'],
			'modules'      => $overview['modules'],
			'backends'     => $this->get_memory_backends(),
		);

		$ttl = max( 30, (int) apply_filters( 'w3tcci_snapshot_ttl', 300 ) );
		set_transient( self::SNAPSHOT_TRANSIENT, $snapshot, $ttl );

		return $snapshot;
	}

	/**
	 * Clear the throttling transient (e.g. after a manual purge, or on demand).
	 *
	 * @return void
	 */
	public function bust_cache() {
		delete_transient( self::SNAPSHOT_TRANSIENT );
	}

	/**
	 * List the pages currently held in the disk page cache, reconstructing a
	 * URL from each file's path. Only possible for the disk (file_generic)
	 * engine — memory engines hash their keys and can't be enumerated this way.
	 *
	 * Files are grouped by reconstructed URL so the gzip / ssl / mobile variants
	 * of one page collapse into a single row. Bounded by a file cap and a
	 * wall-clock timeout so a huge cache never hangs the request.
	 *
	 * @param int $limit Max URLs to return (after sorting newest-first).
	 * @return array{supported:bool,reason:string,truncated:bool,total:int,urls:array}
	 */
	public function get_page_cache_urls( $limit = 200 ) {
		$config = w3tc_config();
		$engine = (string) $config->get_string( 'pgcache.engine' );

		if ( ! $config->get_boolean( 'pgcache.enabled' ) ) {
			return $this->pages_result( false, __( 'Page cache is disabled.', 'w3tc-cache-insights' ) );
		}
		if ( ! $this->is_enhanced_engine( $engine ) ) {
			return $this->pages_result( false, $this->enhanced_only_reason( $engine ) );
		}

		$dir = $this->cache_dir( 'page_enhanced' );
		if ( ! is_dir( $dir ) ) {
			return $this->pages_result( true, '' );
		}

		$deadline  = time() + (int) apply_filters( 'w3tcci_walk_timeout', 10 );
		$file_cap  = (int) apply_filters( 'w3tcci_pages_file_cap', 5000 );
		$urls      = array();
		$processed = 0;
		$truncated = false;

		try {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $it as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}

				$name = $file->getFilename();

				// Skip W3TC housekeeping + stale copies + non-page files.
				if ( '.htaccess' === $name || '_old' === substr( $name, -4 ) ) {
					continue;
				}
				if ( ! preg_match( '/\.(html|xml)$/', $name ) ) {
					continue;
				}

				$parsed = $this->parse_page_file( $dir, $file->getPathname() );
				if ( null === $parsed ) {
					continue;
				}

				$key   = $parsed['url'];
				$bytes = (int) $file->getSize();
				$mtime = (int) $file->getMTime();

				if ( ! isset( $urls[ $key ] ) ) {
					$urls[ $key ] = array(
						'url'      => $parsed['url'],
						'bytes'    => 0,
						'variants' => 0,
						'mtime'    => 0,
						'flags'    => array(),
					);
				}

				$urls[ $key ]['bytes']   += $bytes;
				$urls[ $key ]['variants'] += 1;
				$urls[ $key ]['mtime']    = max( $urls[ $key ]['mtime'], $mtime );
				$urls[ $key ]['flags']    = array_values( array_unique( array_merge( $urls[ $key ]['flags'], $parsed['flags'] ) ) );

				++$processed;
				if ( 0 === $processed % 500 && time() > $deadline ) {
					$truncated = true;
					break;
				}
				if ( $processed >= $file_cap ) {
					$truncated = true;
					break;
				}
			}
		} catch ( \Throwable $e ) {
			return $this->pages_result( true, '', $truncated, $urls, $limit );
		}

		return $this->pages_result( true, '', $truncated, $urls, $limit );
	}

	/**
	 * Shape + sort the page-cache result.
	 *
	 * @param bool   $supported Whether listing applies to this engine.
	 * @param string $reason    Why not, if unsupported.
	 * @param bool   $truncated Whether the walk was cut short.
	 * @param array  $urls      URL => aggregate map.
	 * @param int    $limit     Max rows to return.
	 * @return array
	 */
	private function pages_result( $supported, $reason, $truncated = false, $urls = array(), $limit = 200 ) {
		$total = count( $urls );

		// Newest first.
		usort(
			$urls,
			static function ( $a, $b ) {
				return $b['mtime'] <=> $a['mtime'];
			}
		);

		$urls = array_slice( $urls, 0, max( 1, $limit ) );

		foreach ( $urls as &$row ) {
			$row['bytes_human'] = size_format( $row['bytes'], 2 );
			$row['cached_at']   = $row['mtime'];
		}
		unset( $row );

		return array(
			'supported' => (bool) $supported,
			'reason'    => $reason,
			'truncated' => (bool) $truncated,
			'total'     => $total,
			'shown'     => count( $urls ),
			'urls'      => array_values( $urls ),
		);
	}

	/**
	 * Reconstruct a URL (and variant flags) from a page_enhanced cache file.
	 *
	 * Layout: {host}/{path-as-dirs}/_index[_slash][_variant..][_ssl][_gzip].html
	 *
	 * @param string $root     page_enhanced root dir.
	 * @param string $pathname Absolute file path.
	 * @return array{url:string,flags:string[]}|null
	 */
	private function parse_page_file( $root, $pathname ) {
		$rel = ltrim( str_replace( '\\', '/', substr( $pathname, strlen( $root ) ) ), '/' );
		$rel = str_replace( '\\', '/', $rel );

		$parts = explode( '/', $rel );
		if ( count( $parts ) < 2 ) {
			return null; // Need at least host + file.
		}

		$host     = array_shift( $parts );
		$filename = array_pop( $parts );
		$dirs     = $parts; // URL path segments.

		// Strip extension.
		$is_feed  = ( '.xml' === substr( $filename, -4 ) );
		$filename = preg_replace( '/\.(html|xml)$/', '', $filename );

		// Filename always begins with "_index"; the rest are markers/variants.
		$markers = array();
		if ( 0 === strpos( $filename, '_index' ) ) {
			$rest = substr( $filename, strlen( '_index' ) );
			if ( '' !== $rest ) {
				$markers = array_filter( explode( '_', $rest ) );
			}
		}

		$flags     = array();
		$has_slash = false;
		foreach ( $markers as $m ) {
			switch ( $m ) {
				case 'slash':
					$has_slash = true;
					break;
				case 'ssl':
					$flags['ssl'] = 'ssl';
					break;
				case 'gzip':
				case 'br':
					$flags['compressed'] = 'compressed';
					break;
				case 'preview':
					$flags['preview'] = 'preview';
					break;
				default:
					// Mobile/referrer/cookie group — keep as a generic variant tag.
					$flags[ 'variant:' . $m ] = 'variant';
					break;
			}
		}

		$scheme = isset( $flags['ssl'] ) ? 'https' : 'http';
		$path   = '/' . implode( '/', $dirs );
		if ( count( $dirs ) > 0 && $has_slash ) {
			$path = rtrim( $path, '/' ) . '/';
		}
		if ( 0 === count( $dirs ) ) {
			$path = '/';
		}

		$url = $scheme . '://' . $host . $path;
		if ( $is_feed ) {
			$flags['feed'] = 'feed';
		}

		return array(
			'url'   => $url,
			'flags' => array_keys( $flags ),
		);
	}

	/**
	 * One level of the disk page-cache "explorer" tree. The cache mirrors the
	 * URL structure, so each folder maps to a URL path segment and its recursive
	 * rollup (pages / size / expired / stale copies) tells you how many pages of
	 * that branch — e.g. a post type sharing a slug prefix — are cached.
	 *
	 * Reads only ONE directory level per call (children listed here); the
	 * per-child rollups recurse, but share a global file budget so even a huge
	 * branch can't hang the request.
	 *
	 * @param string $rel Path relative to the page_enhanced root ('' = root).
	 * @return array
	 */
	public function get_tree( $rel = '' ) {
		$config = w3tc_config();
		$engine = (string) $config->get_string( 'pgcache.engine' );

		if ( ! $config->get_boolean( 'pgcache.enabled' ) ) {
			return $this->tree_result( false, __( 'Page cache is disabled.', 'w3tc-cache-insights' ) );
		}
		if ( ! $this->is_enhanced_engine( $engine ) ) {
			return $this->tree_result( false, $this->enhanced_only_reason( $engine ) );
		}

		$root = $this->cache_dir( 'page_enhanced' );
		if ( ! is_dir( $root ) ) {
			return $this->tree_result( true, '' );
		}

		$rel  = $this->safe_rel( $rel );
		$base = '' === $rel ? $root : $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $rel );

		if ( ! is_dir( $base ) ) {
			return $this->tree_result( false, __( 'Path not found in cache.', 'w3tc-cache-insights' ) );
		}

		$lifetime    = $this->page_cache_lifetime();
		$budget      = array( 'files' => (int) apply_filters( 'w3tcci_tree_file_budget', 20000 ) );
		$max_folders = (int) apply_filters( 'w3tcci_tree_max_folders', 500 );

		$folders           = array();
		$level_pages       = array();
		$level_stale_bytes = 0;

		$dh = @opendir( $base ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		if ( $dh ) {
			$entry = readdir( $dh );
			while ( false !== $entry ) {
				if ( '.' === $entry || '..' === $entry || '.htaccess' === $entry ) {
					$entry = readdir( $dh );
					continue;
				}

				$full = $base . DIRECTORY_SEPARATOR . $entry;

				if ( is_dir( $full ) ) {
					$r = $this->rollup( $full, $lifetime, $budget );

					$folders[] = array(
						'name'         => $entry,
						'path'         => '' === $rel ? $entry : $rel . '/' . $entry,
						'pages'             => $r['pages'],
						'bytes'             => $r['bytes'],
						'bytes_human'       => size_format( $r['bytes'], 2 ),
						'expired'           => $r['expired'],
						'stale_pages'       => $r['stale_pages'],
						'orphaned'          => $r['orphaned'],
						'stale_bytes'       => $r['stale_bytes'],
						'stale_bytes_human' => size_format( $r['stale_bytes'], 2 ),
						'newest_mtime'      => $r['newest'],
						'truncated'         => $r['truncated'],
					);
				} elseif ( '_old' === substr( $entry, -4 ) ) {
					// A stale copy of the page that lives at THIS level.
					$level_stale_bytes += (int) @filesize( $full ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
				} elseif ( preg_match( '/^_index.*\.(html|xml)$/', $entry ) ) {
					$parsed = $this->parse_page_file( $root, $full );
					if ( null !== $parsed ) {
						$url = $parsed['url'];
						if ( ! isset( $level_pages[ $url ] ) ) {
							$level_pages[ $url ] = array(
								'url'      => $url,
								'bytes'    => 0,
								'variants' => 0,
								'mtime'    => 0,
								'flags'    => array(),
							);
						}
						$level_pages[ $url ]['bytes']   += (int) @filesize( $full ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
						$level_pages[ $url ]['variants'] += 1;
						$level_pages[ $url ]['mtime']    = max( $level_pages[ $url ]['mtime'], (int) @filemtime( $full ) );
						$level_pages[ $url ]['flags']    = array_values( array_unique( array_merge( $level_pages[ $url ]['flags'], $parsed['flags'] ) ) );
					}
				}

				$entry = readdir( $dh );
			}
			closedir( $dh );
		}

		// Finalise page rows.
		$pages = array();
		foreach ( $level_pages as $p ) {
			$expired = ( $lifetime > 0 && ( time() - $p['mtime'] ) > $lifetime );
			$pages[] = array(
				'url'         => $p['url'],
				'bytes'       => $p['bytes'],
				'bytes_human' => size_format( $p['bytes'], 2 ),
				'variants'    => $p['variants'],
				'cached_at'   => $p['mtime'],
				'flags'       => $p['flags'],
				'expired'     => $expired,
			);
		}

		// Biggest branches first — that's what "how many of X are cached" wants.
		usort(
			$folders,
			static function ( $a, $b ) {
				return $b['pages'] <=> $a['pages'] ?: strcmp( $a['name'], $b['name'] );
			}
		);

		// Summary over the WHOLE level (all folders, pre-slice, + level pages).
		$summary = array(
			'pages'       => 0,
			'expired'     => 0,
			'stale_pages' => 0,
			'orphaned'    => 0,
			'stale_bytes' => $level_stale_bytes,
			'bytes'       => $level_stale_bytes,
		);
		foreach ( $folders as $f ) {
			$summary['pages']       += $f['pages'];
			$summary['expired']     += $f['expired'];
			$summary['stale_pages'] += $f['stale_pages'];
			$summary['orphaned']    += $f['orphaned'];
			$summary['stale_bytes'] += $f['stale_bytes'];
			$summary['bytes']       += $f['bytes'];
		}
		foreach ( $pages as $p ) {
			++$summary['pages'];
			if ( $p['expired'] ) {
				++$summary['expired'];
			}
			$summary['bytes'] += $p['bytes'];
		}
		$summary['live']              = max( 0, $summary['pages'] - $summary['expired'] );
		$summary['bytes_human']       = size_format( $summary['bytes'], 2 );
		$summary['stale_bytes_human'] = size_format( $summary['stale_bytes'], 2 );

		$folders_total = count( $folders );
		$folders       = array_slice( $folders, 0, max( 1, $max_folders ) );

		return array(
			'supported'        => true,
			'reason'           => '',
			'path'             => $rel,
			'breadcrumb'       => $this->breadcrumb( $rel ),
			'lifetime'         => $lifetime,
			'summary'          => $summary,
			'folders'          => $folders,
			'folders_total'    => $folders_total,
			'folders_shown'    => count( $folders ),
			'pages'            => $pages,
			'budget_exhausted' => $budget['files'] <= 0,
		);
	}

	/**
	 * Recursively roll up a directory subtree under a shared file budget.
	 *
	 * A "page" is counted once per directory that directly contains at least one
	 * primary index file (all variants of a URL live in one directory), so the
	 * count reflects distinct cached URLs, not variant files.
	 *
	 * Stale accounting, all measured per-directory (a directory = one cached URL):
	 *  - `stale_pages`: LIVE pages that also carry an `_old` regeneration backup.
	 *  - `orphaned`:    directories whose live primary is gone, leaving ONLY
	 *                   `_old` copies — dead weight from a purge/expiry.
	 *  - `stale_bytes`: total disk used by every `_old` file (both cases).
	 *
	 * @param string $dir      Directory to walk.
	 * @param int    $lifetime Page cache lifetime in seconds (0 = never expires).
	 * @param array  $budget   Shared budget, passed by reference: ['files'=>int].
	 * @return array{pages:int,bytes:int,expired:int,stale_pages:int,orphaned:int,stale_bytes:int,newest:int,truncated:bool}
	 */
	private function rollup( $dir, $lifetime, &$budget ) {
		$res = array(
			'pages'       => 0,
			'bytes'       => 0,
			'expired'     => 0,
			'stale_pages' => 0,
			'orphaned'    => 0,
			'stale_bytes' => 0,
			'newest'      => 0,
			'truncated'   => false,
		);

		if ( $budget['files'] <= 0 ) {
			$res['truncated'] = true;
			return $res;
		}

		$dh = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		if ( ! $dh ) {
			return $res;
		}

		$dir_primary_mtime = -1;
		$dir_has_old       = false;

		$entry = readdir( $dh );
		while ( false !== $entry ) {
			if ( '.' === $entry || '..' === $entry || '.htaccess' === $entry ) {
				$entry = readdir( $dh );
				continue;
			}

			$full = $dir . DIRECTORY_SEPARATOR . $entry;

			if ( is_dir( $full ) ) {
				$child = $this->rollup( $full, $lifetime, $budget );
				$res['pages']       += $child['pages'];
				$res['bytes']       += $child['bytes'];
				$res['expired']     += $child['expired'];
				$res['stale_pages'] += $child['stale_pages'];
				$res['orphaned']    += $child['orphaned'];
				$res['stale_bytes'] += $child['stale_bytes'];
				$res['newest']       = max( $res['newest'], $child['newest'] );
				if ( $child['truncated'] ) {
					$res['truncated'] = true;
				}
			} else {
				$fsize         = (int) @filesize( $full ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
				$res['bytes'] += $fsize;
				--$budget['files'];

				if ( '_old' === substr( $entry, -4 ) ) {
					$dir_has_old         = true;
					$res['stale_bytes'] += $fsize;
				} elseif ( preg_match( '/^_index.*\.(html|xml)$/', $entry ) ) {
					$mt                = (int) @filemtime( $full ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
					$res['newest']     = max( $res['newest'], $mt );
					$dir_primary_mtime = max( $dir_primary_mtime, $mt );
				}
			}

			if ( $budget['files'] <= 0 ) {
				$res['truncated'] = true;
				break;
			}

			$entry = readdir( $dh );
		}

		closedir( $dh );

		// A directory holding a primary index file IS a cached page. One that
		// holds only `_old` copies is an orphan — the live page is gone.
		if ( $dir_primary_mtime >= 0 ) {
			++$res['pages'];
			if ( $lifetime > 0 && ( time() - $dir_primary_mtime ) > $lifetime ) {
				++$res['expired'];
			}
			if ( $dir_has_old ) {
				++$res['stale_pages'];
			}
		} elseif ( $dir_has_old ) {
			++$res['orphaned'];
		}

		return $res;
	}

	/**
	 * The configured page-cache lifetime (seconds), clamped like W3TC does.
	 * 0 means "never expires by age" (pages only leave on flush).
	 *
	 * @return int
	 */
	private function page_cache_lifetime() {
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
	 * Sanitise a caller-supplied relative path (strip traversal / empties).
	 *
	 * @param string $rel Raw path.
	 * @return string
	 */
	private function safe_rel( $rel ) {
		$rel   = str_replace( '\\', '/', (string) $rel );
		$parts = array_filter(
			explode( '/', $rel ),
			static function ( $p ) {
				return '' !== $p && '.' !== $p && '..' !== $p;
			}
		);
		return implode( '/', $parts );
	}

	/**
	 * Build breadcrumb nodes for a relative path.
	 *
	 * @param string $rel Relative path.
	 * @return array<int,array{name:string,path:string}>
	 */
	private function breadcrumb( $rel ) {
		$crumbs = array(
			array(
				'name' => __( 'All', 'w3tc-cache-insights' ),
				'path' => '',
			),
		);

		$acc = '';
		foreach ( explode( '/', $rel ) as $seg ) {
			if ( '' === $seg ) {
				continue;
			}
			$acc      = '' === $acc ? $seg : $acc . '/' . $seg;
			$crumbs[] = array(
				'name' => $seg,
				'path' => $acc,
			);
		}

		return $crumbs;
	}

	/**
	 * Shape an unsupported / empty tree response.
	 *
	 * @param bool   $supported Whether the explorer applies.
	 * @param string $reason    Explanation when not.
	 * @return array
	 */
	private function tree_result( $supported, $reason ) {
		return array(
			'supported'        => (bool) $supported,
			'reason'           => $reason,
			'path'             => '',
			'breadcrumb'       => $this->breadcrumb( '' ),
			'lifetime'         => 0,
			'summary'          => null,
			'folders'          => array(),
			'folders_total'    => 0,
			'folders_shown'    => 0,
			'pages'            => array(),
			'budget_exhausted' => false,
		);
	}

	/**
	 * Whether the page cache engine is Disk: Enhanced — the only one whose
	 * on-disk files are human-readable and reversible to URLs.
	 *
	 * @param string $engine Engine code.
	 * @return bool
	 */
	private function is_enhanced_engine( $engine ) {
		return 'file_generic' === $engine;
	}

	/**
	 * Explain why URL-level listing isn't available for a non-Enhanced engine.
	 *
	 * @param string $engine Engine code.
	 * @return string
	 */
	private function enhanced_only_reason( $engine ) {
		if ( 'file' === $engine ) {
			return __( 'This site uses Disk: Basic, which stores the cache under hashed filenames — the original URLs can\'t be recovered. Switch Page Cache to "Disk: Enhanced" to browse cached pages here.', 'w3tc-cache-insights' );
		}
		return __( 'Page listing is only available for the Disk: Enhanced page cache. The current engine hashes its keys, so cached entries can\'t be enumerated as URLs (size and hit-rate stats above still apply).', 'w3tc-cache-insights' );
	}

	/**
	 * Size every sub-directory of the W3TC cache folder — including the
	 * housekeeping ones (tmp, log, config) the per-module view doesn't cover.
	 * Engine-agnostic; answers "what's actually in wp-content/cache".
	 *
	 * @param bool $force Recompute even if a cached result exists.
	 * @return array
	 */
	public function get_cache_directory( $force = false ) {
		$transient = 'w3tcci_cachedir';

		if ( ! $force ) {
			$cached = get_transient( $transient );
			if ( is_array( $cached ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$base = defined( 'W3TC_CACHE_DIR' ) ? W3TC_CACHE_DIR : WP_CONTENT_DIR . '/cache';

		$result = array(
			'generated_at' => time(),
			'cached'       => false,
			'base'         => $base,
			'dirs'         => array(),
			'total_bytes'  => 0,
			'total_human'  => size_format( 0 ),
			'timeout'      => false,
		);

		if ( ! is_dir( $base ) ) {
			return $result;
		}

		$deadline = time() + (int) apply_filters( 'w3tcci_walk_timeout', 10 );
		$dh       = @opendir( $base ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged

		if ( $dh ) {
			$entry = readdir( $dh );
			while ( false !== $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					$entry = readdir( $dh );
					continue;
				}

				$full = $base . DIRECTORY_SEPARATOR . $entry;
				if ( is_dir( $full ) ) {
					$size = $this->dirsize(
						$full,
						array(
							'bytes'            => 0,
							'items'            => 0,
							'timeout_occurred' => false,
						),
						$deadline
					);

					$result['dirs'][]      = array(
						'name'        => $entry,
						'label'       => $this->cache_dir_label( $entry ),
						'bytes'       => $size['bytes'],
						'bytes_human' => size_format( $size['bytes'], 2 ),
						'items'       => $size['items'],
						'timeout'     => $size['timeout_occurred'],
					);
					$result['total_bytes'] += $size['bytes'];
					if ( $size['timeout_occurred'] ) {
						$result['timeout'] = true;
					}
				}

				$entry = readdir( $dh );
			}
			closedir( $dh );
		}

		usort(
			$result['dirs'],
			static function ( $a, $b ) {
				return $b['bytes'] <=> $a['bytes'];
			}
		);

		$result['total_human'] = size_format( $result['total_bytes'], 2 );

		$ttl = max( 30, (int) apply_filters( 'w3tcci_snapshot_ttl', 300 ) );
		set_transient( $transient, $result, $ttl );

		return $result;
	}

	/**
	 * Friendly purpose label for a W3TC cache sub-directory.
	 *
	 * @param string $name Directory name.
	 * @return string
	 */
	private function cache_dir_label( $name ) {
		$labels = array(
			'page_enhanced' => __( 'Page Cache (Disk: Enhanced)', 'w3tc-cache-insights' ),
			'page'          => __( 'Page Cache (Disk: Basic)', 'w3tc-cache-insights' ),
			'db'            => __( 'Database Cache', 'w3tc-cache-insights' ),
			'object'        => __( 'Object Cache', 'w3tc-cache-insights' ),
			'minify'        => __( 'Minify', 'w3tc-cache-insights' ),
			'fragment'      => __( 'Fragment Cache', 'w3tc-cache-insights' ),
			'tmp'           => __( 'Temporary files', 'w3tc-cache-insights' ),
			'log'           => __( 'Debug / purge logs', 'w3tc-cache-insights' ),
			'config'        => __( 'Configuration', 'w3tc-cache-insights' ),
		);

		return isset( $labels[ $name ] ) ? $labels[ $name ] : '';
	}

	/**
	 * Delete `_old` regeneration copies under a path (default: the whole page
	 * cache). Live primaries, gzip variants and `.htaccess` are never touched —
	 * only files whose name ends in `_old`. Empty directories left behind
	 * (orphans that held nothing but `_old` files) are removed too.
	 *
	 * Bounded by a wall-clock timeout; if it can't finish it returns
	 * `truncated = true` so the caller can run it again.
	 *
	 * @param string $rel Path relative to the page_enhanced root ('' = all).
	 * @return array
	 */
	public function clean_old_files( $rel = '' ) {
		$engine = (string) w3tc_config()->get_string( 'pgcache.engine' );

		$result = array(
			'ok'                => false,
			'reason'            => '',
			'deleted'           => 0,
			'bytes_freed'       => 0,
			'bytes_freed_human' => size_format( 0 ),
			'dirs_removed'      => 0,
			'truncated'         => false,
		);

		if ( ! apply_filters( 'w3tcci_allow_cleanup', true ) ) {
			$result['reason'] = __( 'Cleanup is disabled on this site.', 'w3tc-cache-insights' );
			return $result;
		}
		if ( ! $this->is_enhanced_engine( $engine ) ) {
			$result['reason'] = $this->enhanced_only_reason( $engine );
			return $result;
		}

		$root = $this->cache_dir( 'page_enhanced' );
		$rel  = $this->safe_rel( $rel );
		$base = '' === $rel ? $root : $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $rel );

		if ( ! is_dir( $base ) ) {
			$result['reason'] = __( 'Path not found in cache.', 'w3tc-cache-insights' );
			return $result;
		}

		$deadline = time() + (int) apply_filters( 'w3tcci_cleanup_timeout', 20 );
		$stats    = array(
			'deleted'      => 0,
			'bytes_freed'  => 0,
			'dirs_removed' => 0,
			'truncated'    => false,
		);

		// The top directory itself is never removed, only its _old contents.
		$this->delete_old_recursive( $base, $deadline, $stats, true );

		// Freed space changes the measured sizes — drop the cached readings.
		$this->bust_cache();
		delete_transient( 'w3tcci_cachedir' );

		$result['ok']                = true;
		$result['deleted']           = $stats['deleted'];
		$result['bytes_freed']       = $stats['bytes_freed'];
		$result['bytes_freed_human'] = size_format( $stats['bytes_freed'], 2 );
		$result['dirs_removed']      = $stats['dirs_removed'];
		$result['truncated']         = $stats['truncated'];

		return $result;
	}

	/**
	 * Recursively delete `_old` files and prune directories they leave empty.
	 *
	 * @param string $dir      Directory to process.
	 * @param int    $deadline Unix timestamp deadline.
	 * @param array  $stats    Accumulator, by reference.
	 * @param bool   $is_top   True for the initial call (its dir is never rmdir'd).
	 * @return void
	 */
	private function delete_old_recursive( $dir, $deadline, &$stats, $is_top = false ) {
		if ( $stats['truncated'] ) {
			return;
		}

		$dh = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		if ( ! $dh ) {
			return;
		}

		$entry = readdir( $dh );
		while ( false !== $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				$entry = readdir( $dh );
				continue;
			}

			$full = $dir . DIRECTORY_SEPARATOR . $entry;

			if ( is_dir( $full ) ) {
				$this->delete_old_recursive( $full, $deadline, $stats );
			} elseif ( '_old' === substr( $entry, -4 ) ) {
				$size = (int) @filesize( $full ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
				if ( @unlink( $full ) ) { // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
					++$stats['deleted'];
					$stats['bytes_freed'] += $size;
				}
				if ( 0 === $stats['deleted'] % 500 && time() > $deadline ) {
					$stats['truncated'] = true;
					break;
				}
			}

			$entry = readdir( $dh );
		}

		closedir( $dh );

		// Prune a directory that our deletions left empty (an orphan that held
		// only `_old` files). Never prune the operation's starting directory.
		if ( ! $is_top && ! $stats['truncated'] && $this->is_dir_empty( $dir ) ) {
			if ( @rmdir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
				++$stats['dirs_removed'];
			}
		}
	}

	/**
	 * Whether a directory contains no entries (ignoring . and ..).
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	private function is_dir_empty( $dir ) {
		$dh = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		if ( ! $dh ) {
			return false;
		}
		$empty = true;
		$entry = readdir( $dh );
		while ( false !== $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$empty = false;
				break;
			}
			$entry = readdir( $dh );
		}
		closedir( $dh );
		return $empty;
	}

	/**
	 * Live stats for whichever memory backends (Redis / Memcached / APCu) W3TC
	 * is configured to use, via its own source-discovery filter. Returns an
	 * empty array on file-only installs. No debug logging required.
	 *
	 * @return array
	 */
	private function get_memory_backends() {
		$class = '\W3TC\UsageStatistics_Sources';

		if ( ! class_exists( $class ) || ! method_exists( $class, 'w3tc_usage_statistics_metric_values' ) ) {
			return array();
		}

		try {
			$values = $class::w3tc_usage_statistics_metric_values( array() );
		} catch ( \Throwable $e ) {
			return array();
		}

		$out = array();
		foreach ( array( 'redis', 'memcached', 'apc' ) as $engine ) {
			if ( empty( $values[ $engine ] ) || ! is_array( $values[ $engine ] ) ) {
				continue;
			}
			$out[ $engine ] = $this->normalise_backend( $engine, $values[ $engine ] );
		}

		return $out;
	}

	/**
	 * Turn a raw W3TC backend snapshot into a display-friendly, engine-agnostic
	 * shape. We keep the raw values too so nothing is lost.
	 *
	 * @param string $engine   Engine code.
	 * @param array  $snapshot Raw snapshot from W3TC.
	 * @return array
	 */
	private function normalise_backend( $engine, $snapshot ) {
		$size = isset( $snapshot['size_used'] ) ? (int) $snapshot['size_used'] : null;

		// W3TC snapshots vary by engine: redis uses get_calls/get_hits, apc
		// uses get_total/get_hits. Accept either.
		$calls = null;
		if ( isset( $snapshot['get_calls'] ) ) {
			$calls = (int) $snapshot['get_calls'];
		} elseif ( isset( $snapshot['get_total'] ) ) {
			$calls = (int) $snapshot['get_total'];
		}
		$hits = isset( $snapshot['get_hits'] ) ? (int) $snapshot['get_hits'] : null;

		$hit_rate = null;
		if ( null !== $calls && $calls > 0 && null !== $hits ) {
			$hit_rate = round( ( $hits / $calls ) * 100, 1 );
		}

		return array(
			'engine'      => $engine,
			'label'       => $this->engine_label( $engine, '' ),
			'size_used'   => $size,
			'size_human'  => null !== $size ? size_format( $size, 2 ) : null,
			'items'       => isset( $snapshot['items'] ) ? (int) $snapshot['items'] : null,
			'get_calls'   => $calls,
			'get_hits'    => $hits,
			'hit_rate'    => $hit_rate,
			'raw'         => $snapshot,
		);
	}

	/**
	 * Measure a disk cache directory: total bytes and file count, with a
	 * wall-clock guard so we never block a request on a huge tree.
	 *
	 * Mirrors W3TC's own Cache_File::get_stats_size() approach (timeout checked
	 * every 1000 files) but is self-contained, so it keeps working even if that
	 * internal method changes.
	 *
	 * @param string $section  Cache sub-directory name.
	 * @param int    $deadline Unix timestamp after which we bail out.
	 * @return array{bytes:int,items:int,timeout_occurred:bool}
	 */
	private function measure_disk_module( $section, $deadline ) {
		$dir  = $this->cache_dir( $section );
		$size = array(
			'bytes'            => 0,
			'items'            => 0,
			'timeout_occurred' => false,
		);

		if ( ! is_dir( $dir ) ) {
			return $size;
		}

		return $this->dirsize( $dir, $size, $deadline );
	}

	/**
	 * Recursive directory measurement with a timeout guard.
	 *
	 * @param string $path     Directory.
	 * @param array  $size     Accumulator.
	 * @param int    $deadline Unix timestamp deadline.
	 * @return array
	 */
	private function dirsize( $path, $size, $deadline ) {
		$dir = @opendir( $path ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged

		if ( ! $dir ) {
			return $size;
		}

		$entry = readdir( $dir );
		while ( ! $size['timeout_occurred'] && false !== $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				$entry = readdir( $dir );
				continue;
			}

			$full = $path . DIRECTORY_SEPARATOR . $entry;

			if ( is_dir( $full ) ) {
				$size = $this->dirsize( $full, $size, $deadline );
			} else {
				$size['bytes'] += (int) @filesize( $full ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
				++$size['items'];

				// time() is relatively costly; only check periodically.
				if ( 0 === $size['items'] % 1000 ) {
					$size['timeout_occurred'] = ( time() > $deadline );
				}
			}

			$entry = readdir( $dir );
		}

		closedir( $dir );

		return $size;
	}

	/**
	 * Resolve a W3TC cache sub-directory, preferring W3TC's own helper/constants
	 * and falling back to the documented layout.
	 *
	 * @param string $section Section name.
	 * @return string
	 */
	private function cache_dir( $section ) {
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
	 * Human label for an engine code, reusing W3TC's mapping when available.
	 *
	 * @param string $engine Engine code.
	 * @param string $module Module key (affects a couple of labels in W3TC).
	 * @return string
	 */
	private function engine_label( $engine, $module ) {
		if ( '' === $engine ) {
			return '';
		}

		if ( class_exists( '\W3TC\Cache' ) && method_exists( '\W3TC\Cache', 'engine_name' ) ) {
			$name = \W3TC\Cache::engine_name( $engine, $module );
			if ( ! empty( $name ) ) {
				return $name;
			}
		}

		return ucwords( str_replace( '_', ' ', $engine ) );
	}

	/**
	 * Classify an engine as disk / memory / other for display + measurement.
	 *
	 * @param string $engine Engine code.
	 * @return string
	 */
	private function engine_type( $engine ) {
		if ( '' === $engine ) {
			return 'none';
		}
		if ( in_array( $engine, $this->disk_engines, true ) ) {
			return 'disk';
		}
		return 'memory';
	}
}
