<?php
/**
 * Records a lightweight, capped feed of cache flush/purge events by listening
 * to W3TC's public flush actions.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * A tiny ring-buffer of recent flush events, stored in a NON-autoloaded option.
 *
 * Efficiency notes:
 *  - We only touch the DB when a flush actually happens (flushes are rare).
 *  - Events are buffered in memory during the request and written ONCE on
 *    shutdown, so a bulk operation that flushes many posts is a single write.
 *  - The option is never autoloaded, so it adds nothing to normal page loads.
 */
class Activity_Log {

	const OPTION      = 'w3tcci_activity';
	const MAX_ENTRIES = 50;

	const COUNTS_OPTION = 'w3tcci_activity_counts';
	const COUNTS_DAYS   = 14;

	/**
	 * Events collected during the current request.
	 *
	 * @var array[]
	 */
	private $buffer = array();

	/**
	 * Per-day, per-hook tallies collected during the current request. The feed
	 * above is a capped ring buffer, so on busy sites it only covers the last
	 * few minutes — these counters are what let you judge flush VOLUME.
	 *
	 * @var array<string,array<string,int>>
	 */
	private $count_buffer = array();

	/**
	 * Whether we've already scheduled the shutdown flush.
	 *
	 * @var bool
	 */
	private $shutdown_hooked = false;

	/**
	 * Map of W3TC action => human label.
	 *
	 * @var array<string,string>
	 */
	private $events = array(
		'w3tc_flush_all'         => 'Flush all caches',
		'w3tc_flush_post'        => 'Flush post',
		'w3tc_flush_posts'       => 'Flush all posts',
		'w3tc_flush_url'         => 'Flush URL',
		'w3tc_flush_group'       => 'Flush group',
		'w3tc_flush_dbcache'     => 'Flush database cache',
		'w3tc_flush_objectcache' => 'Flush object cache',
		'w3tc_flush_minify'      => 'Flush minify cache',
	);

	/**
	 * Register listeners.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! apply_filters( 'w3tcci_activity_log_enabled', true ) ) {
			return;
		}

		foreach ( array_keys( $this->events ) as $hook ) {
			add_action(
				$hook,
				function () use ( $hook ) {
					$this->record( $hook, func_get_args() );
				},
				999,
				3
			);
		}
	}

	/**
	 * Buffer an event and make sure it gets persisted on shutdown.
	 *
	 * @param string $hook Action name.
	 * @param array  $args Hook arguments.
	 * @return void
	 */
	private function record( $hook, $args ) {
		$this->buffer[] = array(
			'time'    => time(),
			'event'   => isset( $this->events[ $hook ] ) ? $this->events[ $hook ] : $hook,
			'hook'    => $hook,
			'detail'  => $this->describe( $hook, $args ),
			'user_id' => get_current_user_id(),
		);

		$day = wp_date( 'Y-m-d' );
		if ( ! isset( $this->count_buffer[ $day ][ $hook ] ) ) {
			$this->count_buffer[ $day ][ $hook ] = 0;
		}
		++$this->count_buffer[ $day ][ $hook ];

		// Also bust the snapshot cache so the next dashboard view is fresh.
		( new Collector() )->bust_cache();

		if ( ! $this->shutdown_hooked ) {
			$this->shutdown_hooked = true;
			add_action( 'shutdown', array( $this, 'persist' ), 0 );
		}
	}

	/**
	 * Build a human-readable detail for an event. For post flushes we resolve
	 * the post title (falling back to the ID) so the feed reads "Some Yacht
	 * (#399753, charter_yacht)" rather than a bare number.
	 *
	 * Resolved at record time — the post still exists during the flush — so the
	 * stored feed needs no further lookups when displayed.
	 *
	 * @param string $hook Action name.
	 * @param array  $args Hook arguments.
	 * @return string
	 */
	private function describe( $hook, $args ) {
		$first = empty( $args ) ? null : $args[0];

		if ( 'w3tc_flush_post' === $hook && is_numeric( $first ) ) {
			$id    = (int) $first;
			$title = html_entity_decode( wp_strip_all_tags( (string) get_the_title( $id ) ), ENT_QUOTES );
			$title = trim( $title );
			$type  = get_post_type( $id );

			if ( '' !== $title ) {
				return $type
					? sprintf( '%s (#%d, %s)', $title, $id, $type )
					: sprintf( '%s (#%d)', $title, $id );
			}
			return '#' . $id;
		}

		return $this->summarise_arg( $args );
	}

	/**
	 * Reduce hook args to a short, safe scalar detail.
	 *
	 * @param array $args Hook arguments.
	 * @return string
	 */
	private function summarise_arg( $args ) {
		if ( empty( $args ) ) {
			return '';
		}
		$first = $args[0];
		if ( is_scalar( $first ) ) {
			return (string) $first;
		}
		return '';
	}

	/**
	 * Merge buffered events into the stored ring buffer (single DB write).
	 *
	 * @return void
	 */
	public function persist() {
		if ( empty( $this->buffer ) ) {
			return;
		}

		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		// Newest first, capped.
		$stored = array_merge( array_reverse( $this->buffer ), $stored );
		$stored = array_slice( $stored, 0, self::MAX_ENTRIES );

		update_option( self::OPTION, $stored, false );

		$this->buffer = array();

		$this->persist_counts();
	}

	/**
	 * Merge buffered tallies into the stored daily counters, pruned to the
	 * last COUNTS_DAYS days (single DB write, non-autoloaded option).
	 *
	 * @return void
	 */
	private function persist_counts() {
		if ( empty( $this->count_buffer ) ) {
			return;
		}

		$counts = get_option( self::COUNTS_OPTION, array() );
		if ( ! is_array( $counts ) ) {
			$counts = array();
		}

		foreach ( $this->count_buffer as $day => $hooks ) {
			foreach ( $hooks as $hook => $n ) {
				$counts[ $day ][ $hook ] = ( isset( $counts[ $day ][ $hook ] ) ? $counts[ $day ][ $hook ] : 0 ) + $n;
			}
		}

		// Prune to the newest COUNTS_DAYS days (keys are Y-m-d, so they sort).
		krsort( $counts );
		$counts = array_slice( $counts, 0, self::COUNTS_DAYS, true );

		update_option( self::COUNTS_OPTION, $counts, false );

		$this->count_buffer = array();
	}

	/**
	 * Read the stored feed (newest first).
	 *
	 * @return array[]
	 */
	public static function get_entries() {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Read the stored daily counters, newest day first.
	 *
	 * @return array<string,array<string,int>>
	 */
	public static function get_counts() {
		$counts = get_option( self::COUNTS_OPTION, array() );
		if ( ! is_array( $counts ) ) {
			return array();
		}
		krsort( $counts );
		return $counts;
	}
}
