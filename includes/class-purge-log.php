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
			// Drop the backtrace from the payload — it's large and not needed
			// for an at-a-glance view.
			foreach ( $lines as $line ) {
				$result['entries'][] = array(
					'date'     => isset( $line['date'] ) ? $line['date'] : '',
					'message'  => isset( $line['message'] ) ? $line['message'] : '',
					'username' => isset( $line['username'] ) ? $line['username'] : '',
				);
			}
		}

		return $result;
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
