<?php
/**
 * Counting attempts per visitor.
 *
 * @package Classifence
 */

namespace Classifence\Protection;

defined( 'ABSPATH' ) || exit;

/**
 * Attempts per key (an address, or an address and user name) in a window,
 * and blocks for a while, kept in transients: in memory with a persistent
 * object cache, otherwise in the options table, where WordPress deletes them
 * once they expire.
 */
class Counter {

	/**
	 * Transient name prefix, such as classifence_rl_.
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Create a counter.
	 *
	 * @param string $prefix Transient name prefix.
	 */
	public function __construct( $prefix ) {
		$this->prefix = (string) $prefix;
	}

	/**
	 * Count one attempt.
	 *
	 * @param string $key    Whose attempt.
	 * @param int    $window Seconds the count lasts, from the first attempt.
	 * @param int    $now    A Unix time.
	 * @return int Attempts in the window, this one included.
	 */
	public function hit( $key, $window, $now ) {
		$name = $this->name( 'n', $key );
		$data = get_transient( $name );
		if ( ! is_array( $data ) || ! isset( $data['count'], $data['since'] ) || $now - (int) $data['since'] >= $window ) {
			$data = array(
				'count' => 0,
				'since' => $now,
			);
		}
		++$data['count'];
		set_transient( $name, $data, max( 1, (int) $window - ( $now - (int) $data['since'] ) ) );
		return (int) $data['count'];
	}

	/**
	 * Forget the attempts.
	 *
	 * @param string $key Whose attempts.
	 * @return void
	 */
	public function reset( $key ) {
		delete_transient( $this->name( 'n', $key ) );
	}

	/**
	 * Block a key for a while.
	 *
	 * @param string $key     Whose.
	 * @param int    $seconds How long.
	 * @param int    $now     A Unix time.
	 * @return void
	 */
	public function block( $key, $seconds, $now ) {
		set_transient( $this->name( 'b', $key ), $now + (int) $seconds, (int) $seconds );
	}

	/**
	 * Seconds left of a block, 0 when not blocked.
	 *
	 * @param string $key Whose.
	 * @param int    $now A Unix time.
	 * @return int
	 */
	public function blocked_for( $key, $now ) {
		$until = get_transient( $this->name( 'b', $key ) );
		return is_numeric( $until ) ? max( 0, (int) $until - $now ) : 0;
	}

	/**
	 * A transient's name; hashed, so no address is stored in a name.
	 *
	 * @param string $kind n (count) or b (block).
	 * @param string $key  Whose.
	 * @return string
	 */
	private function name( $kind, $key ) {
		return $this->prefix . $kind . '_' . md5( (string) $key );
	}
}
