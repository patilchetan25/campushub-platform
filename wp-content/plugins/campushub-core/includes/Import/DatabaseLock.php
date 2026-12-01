<?php
/**
 * Lock built on MariaDB/MySQL named locks.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use CampusHub\Contracts\Lock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock functions, not data queries.

/**
 * GET_LOCK() is atomic, shared by every PHP process using the database, and released automatically
 * if the process dies, so a crashed import can never leave a stale lock behind.
 */
final class DatabaseLock implements Lock {

	/**
	 * Server-wide lock name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $wpdb WordPress database object.
	 * @param string $key  What the lock protects, e.g. "import".
	 */
	public function __construct( private \wpdb $wpdb, string $key ) {
		// Named locks are shared by the whole database server, across databases, so include this
		// site's database and table prefix. md5 keeps it under MySQL's 64-character limit.
		$this->name = 'campushub_' . $key . '_' . md5( $wpdb->dbname . '|' . $wpdb->prefix );
	}

	/**
	 * Try to take the lock without waiting (timeout 0).
	 */
	public function acquire(): bool {
		$wpdb = $this->wpdb;

		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->name ) );
	}

	/**
	 * Give the lock back.
	 */
	public function release(): void {
		$wpdb = $this->wpdb;

		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
	}
}
