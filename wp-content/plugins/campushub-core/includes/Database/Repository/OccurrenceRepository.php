<?php
/**
 * Reads and writes the campushub_occurrences table.
 *
 * @package CampusHub
 */

namespace CampusHub\Database\Repository;

use CampusHub\Contracts\OccurrenceReader;
use CampusHub\Contracts\OccurrenceStore;

defined( 'ABSPATH' ) || exit;

/**
 * All SQL for the occurrences table lives here.
 */
final class OccurrenceRepository implements OccurrenceStore, OccurrenceReader {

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
	 * Hide an event's occurrences from listings and new RSVPs, keeping the rows and their RSVPs.
	 *
	 * Unpublishing is reversible (draft, trash), so the row and its id must survive: RSVPs point at it.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function hide_for_event( int $event_id ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table.
		$this->wpdb->update( $this->table(), array( 'status' => 'hidden' ), array( 'event_id' => $event_id ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * Permanently remove an event's occurrences and every RSVP that points at them.
	 *
	 * Both deletes run in one transaction so a failure can't leave orphaned RSVPs behind.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function delete_for_event( int $event_id ): void {
		$wpdb = $this->wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables.
		$wpdb->query( 'START TRANSACTION' );

		// RSVPs first, then the occurrences they point at.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE r FROM %i AS r INNER JOIN %i AS o ON o.id = r.occurrence_id WHERE o.event_id = %d',
				$wpdb->prefix . 'campushub_rsvps',
				$this->table(),
				$event_id
			)
		);

		if ( '' === $wpdb->last_error ) {
			$wpdb->delete( $this->table(), array( 'event_id' => $event_id ), array( '%d' ) );
		}

		if ( '' === $wpdb->last_error ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable
	}

	/**
	 * Scheduled occurrences starting in [$from, $to), oldest first.
	 *
	 * @param string $from   UTC 'Y-m-d H:i:s', inclusive.
	 * @param string $to     UTC 'Y-m-d H:i:s', exclusive.
	 * @param int    $limit  Max rows.
	 * @param int    $offset Rows to skip.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_between( string $from, string $to, int $limit, int $offset ): array {
		$wpdb = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; caching comes later.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, event_id, title, starts_at, ends_at, all_day, status, capacity, rsvp_count
				FROM %i
				WHERE status = %s AND starts_at >= %s AND starts_at < %s
				ORDER BY starts_at ASC, id ASC
				LIMIT %d OFFSET %d',
				$this->table(),
				'scheduled',
				$from,
				$to,
				$limit,
				$offset
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Number of scheduled occurrences starting in [$from, $to).
	 *
	 * @param string $from UTC 'Y-m-d H:i:s', inclusive.
	 * @param string $to   UTC 'Y-m-d H:i:s', exclusive.
	 */
	public function count_between( string $from, string $to ): int {
		$wpdb = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; caching comes later.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status = %s AND starts_at >= %s AND starts_at < %s',
				$this->table(),
				'scheduled',
				$from,
				$to
			)
		);
	}
}
