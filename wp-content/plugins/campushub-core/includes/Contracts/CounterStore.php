<?php
/**
 * Contract for short-lived counters.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic counters that expire on their own.
 */
interface CounterStore {

	/**
	 * Add 1 to a counter, creating it with a lifetime if it doesn't exist.
	 *
	 * @param string $key Counter name.
	 * @param int    $ttl Lifetime in seconds for a new counter.
	 * @return int|null New value, or null if no shared store is available.
	 */
	public function increment( string $key, int $ttl ): ?int;
}
