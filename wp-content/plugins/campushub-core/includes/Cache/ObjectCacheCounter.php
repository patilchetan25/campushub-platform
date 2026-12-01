<?php
/**
 * Counters stored in the persistent object cache (Redis).
 *
 * @package CampusHub
 */

namespace CampusHub\Cache;

use CampusHub\Contracts\CounterStore;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic counters on top of wp_cache_add() / wp_cache_incr().
 */
final class ObjectCacheCounter implements CounterStore {

	private const GROUP = 'campushub_rate_limit';

	/**
	 * Add 1 to a counter, creating it with a lifetime if it doesn't exist.
	 *
	 * @param string $key Counter name.
	 * @param int    $ttl Lifetime in seconds for a new counter.
	 * @return int|null New value, or null if no shared store is available.
	 */
	public function increment( string $key, int $ttl ): ?int {
		// Without a persistent cache, counters reset on every request, so they'd be meaningless.
		if ( ! wp_using_ext_object_cache() ) {
			return null;
		}

		// Creates the counter only if it's missing (Redis SET NX), so concurrent requests can't reset it.
		wp_cache_add( $key, 0, self::GROUP, $ttl );

		// Atomic in Redis (INCRBY): two simultaneous requests always get two different numbers.
		$count = wp_cache_incr( $key, 1, self::GROUP );

		return false === $count ? null : (int) $count;
	}
}
