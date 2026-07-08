<?php
/**
 * Reads W3TC's per-module purge log (file-based) when enabled.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Thin, guarded wrapper around W3TC's Util_DebugPurgeLog_Reader.
 */
class Purge_Log {

	/**
	 * Newest-first entries returned per module.
	 */
	const MAX_ENTRIES = 50;

	/**
	 * Modules that keep a purge log, and the config flag that enables it.
	 *
	 * @var array<string,string>
	 */
	private $modules = array(
		'pagecache'   => 'pgcache.debug_purge',
		'dbcache'     => 'dbcache.debug_purge',
		'objectcache' => 'objectcache.debug_purge',
	);

	/**
	 * Get recent purge entries for a module, plus whether logging is enabled.
	 *
	 * @param string $module One of the keys in $this->modules.
	 * @return array{enabled:bool,available:bool,entries:array}
	 */
	public function get( $module ) {
		$result = array(
			'enabled'   => false,
			'available' => false,
			'entries'   => array(),
		);

		if ( ! isset( $this->modules[ $module ] ) ) {
			return $result;
		}

		$result['enabled'] = w3tc_config()->get_boolean( $this->modules[ $module ] );

		$reader = '\W3TC\Util_DebugPurgeLog_Reader';
		if ( ! class_exists( $reader ) || ! method_exists( $reader, 'read' ) ) {
			return $result;
		}

		$result['available'] = true;

		if ( ! $result['enabled'] ) {
			return $result;
		}

		try {
			$lines = $reader::read( $module );
		} catch ( \Throwable $e ) {
			return $result;
		}

		if ( is_array( $lines ) ) {
			foreach ( array_slice( $lines, 0, self::MAX_ENTRIES ) as $line ) {
				$result['entries'][] = $this->format_entry( $line );
			}
		}

		return $result;
	}

	/**
	 * Split a raw log entry into an at-a-glance summary plus expandable detail.
	 *
	 * W3TC 2.10 writes each entry as ONE line: the operation, then key:value
	 * pairs (username/ip/ua/method/uri/role/purge_id), then the purged URLs,
	 * then the backtrace frames — all double-space separated. Older versions
	 * used tab-indented continuation lines, which the W3TC reader has already
	 * split into `username`/`postfix`/`backtrace` for us. Handle both.
	 *
	 * @param array $line One parsed line from Util_DebugPurgeLog_Reader.
	 * @return array{date:string,operation:string,username:string,uri:string,urls:array,backtrace:array}
	 */
	private function format_entry( $line ) {
		$message   = isset( $line['message'] ) ? $line['message'] : '';
		$username  = isset( $line['username'] ) ? trim( $line['username'] ) : '';
		$urls      = array();
		$backtrace = array();

		// Legacy multi-line format: reuse what the reader already parsed.
		if ( ! empty( $line['backtrace'] ) && is_array( $line['backtrace'] ) ) {
			foreach ( $line['backtrace'] as $frame ) {
				$backtrace[] = trim(
					( isset( $frame['number'] ) ? $frame['number'] : '' ) . ' ' .
					( isset( $frame['filename'] ) ? $frame['filename'] : '' ) . ': ' .
					( isset( $frame['function'] ) ? $frame['function'] : '' )
				);
			}
		}
		if ( ! empty( $line['postfix'] ) && is_array( $line['postfix'] ) ) {
			$urls = array_values( $line['postfix'] );
		}

		// Single-line format: peel the backtrace off the end of the message.
		$head   = $message;
		$bt_pos = strpos( $head, ' #0 ' );
		if ( false !== $bt_pos ) {
			$frames    = preg_split( '~\s{2,}(?=#\d+\s)~', trim( substr( $head, $bt_pos ) ) );
			$backtrace = array_merge( $backtrace, array_filter( array_map( 'trim', (array) $frames ) ) );
			$head      = substr( $head, 0, $bt_pos );
		}

		// Head: operation first, then double-space-separated tokens.
		$tokens    = preg_split( '~\s{2,}~', trim( $head ) );
		$operation = trim( array_shift( $tokens ) );
		$uri       = '';
		foreach ( $tokens as $token ) {
			if ( 0 === strpos( $token, 'http://' ) || 0 === strpos( $token, 'https://' ) ) {
				$urls[] = $token;
			} elseif ( '' === $username && preg_match( '~^username:(.+)$~', $token, $m ) ) {
				$username = trim( $m[1] );
			} elseif ( preg_match( '~^uri:(.+)$~', $token, $m ) ) {
				$uri = trim( $m[1] );
			}
			// ip/ua/method/role/purge_id stay in the raw log file only.
		}

		return array(
			'date'      => isset( $line['date'] ) ? $line['date'] : '',
			'operation' => $operation,
			'username'  => $username,
			'uri'       => $uri,
			'urls'      => $urls,
			'backtrace' => $backtrace,
		);
	}

	/**
	 * Get purge logs for every supported module.
	 *
	 * @return array<string,array>
	 */
	public function get_all() {
		$out = array();
		foreach ( array_keys( $this->modules ) as $module ) {
			$out[ $module ] = $this->get( $module );
		}
		return $out;
	}
}
