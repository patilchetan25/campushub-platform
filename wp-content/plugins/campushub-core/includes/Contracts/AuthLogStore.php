<?php
/**
 * Contract for recording authentication events.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only log of authentication events.
 */
interface AuthLogStore {

	/**
	 * Record one event.
	 *
	 * @param string $event    Event type, e.g. login_failed.
	 * @param string $username Account name, or '' when it isn't a known account.
	 * @param string $client   Client identifier (IP or IPv6 /64).
	 * @param string $now      UTC 'Y-m-d H:i:s'.
	 */
	public function record( string $event, string $username, string $client, string $now ): void;

	/**
	 * Delete events older than a cut-off.
	 *
	 * @param string $before UTC 'Y-m-d H:i:s'.
	 * @return int Rows deleted.
	 */
	public function prune( string $before ): int;
}
