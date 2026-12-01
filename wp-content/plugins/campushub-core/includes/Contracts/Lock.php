<?php
/**
 * Contract for a mutual-exclusion lock.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Lets only one process run a section at a time.
 */
interface Lock {

	/**
	 * Try to take the lock without waiting.
	 *
	 * @return bool False if someone else holds it.
	 */
	public function acquire(): bool;

	/**
	 * Give the lock back.
	 */
	public function release(): void;
}
