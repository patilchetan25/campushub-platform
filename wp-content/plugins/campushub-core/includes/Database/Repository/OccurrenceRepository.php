<?php
/**
 * Reads and writes the campushub_occurrences table.
 *
 * @package CampusHub
 */

namespace CampusHub\Database\Repository;

use CampusHub\Contracts\OccurrenceStore;

defined( 'ABSPATH' ) || exit;

/**
 * All SQL for the occurrences table lives here.
 */
final class OccurrenceRepository implements OccurrenceStore {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Full table name, including the site prefix.
	 */
	public function table(): string {
		return $this->wpdb->prefix . 'campushub_occurrences';
	}

	/**
	 * ID of the occurrence row for an event, or null if there is none.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function find_id_by_event( int $event_id ): ?int {
		// Local $wpdb so PHPCS can see this is a prepared query.
		$wpdb = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table, write path only.
		$id = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE event_id = %d LIMIT 1', $this->table(), $event_id )
		);

		return null === $id ? null : (int) $id;
	}

	/**
	 * Insert or update the occurrence row for an event.
	 *
	 * @param int   $event_id Event post ID.
	 * @param array $row      Column => value (title, starts_at, ends_at, capacity, status).
	 */
	public function save_for_event( int $event_id, array $row ): void {
		$row['event_id'] = $event_id;
		$existing_id     = $this->find_id_by_event( $event_id );

		if ( null === $existing_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			$this->wpdb->insert( $this->table(), $row );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$this->wpdb->update( $this->table(), $row, array( 'id' => $existing_id ) );
	}

	/**
	 * Remove all occurrence rows for an event.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function delete_for_event( int $event_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$this->wpdb->delete( $this->table(), array( 'event_id' => $event_id ), array( '%d' ) );
	}
}
