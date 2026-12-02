<?php
/**
 * Reads and writes the campushub_auth_log table.
 *
 * @package CampusHub
 */

namespace CampusHub\Database\Repository;

use CampusHub\Contracts\AuthLogStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append-only security log in a custom table.

/**
 * All SQL for the authentication log lives here.
 */
final class AuthLogRepository implements AuthLogStore {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Record one event.
	 *
	 * @param string $event    Event type.
	 * @param string $username Account name or ''.
	 * @param string $client   Client identifier.
	 * @param string $now      UTC 'Y-m-d H:i:s'.
	 */
	public function record( string $event, string $username, string $client, string $now ): void {
		$this->wpdb->insert(
			$this->table(),
			array(
				'event'      => $event,
				'username'   => $username,
				'client'     => $client,
				'created_at' => $now,
			),
			array( '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Delete events older than a cut-off.
	 *
	 * @param string $before UTC 'Y-m-d H:i:s'.
	 */
	public function prune( string $before ): int {
		$wpdb = $this->wpdb;

		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $this->table(), $before ) );
	}

	/**
	 * Full table name.
	 */
	private function table(): string {
		return $this->wpdb->prefix . 'campushub_auth_log';
	}
}
