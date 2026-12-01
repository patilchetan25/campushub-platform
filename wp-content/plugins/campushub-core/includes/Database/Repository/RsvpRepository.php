<?php
/**
 * Reads and writes RSVPs and seat counts.
 *
 * @package CampusHub
 */

namespace CampusHub\Database\Repository;

use CampusHub\Contracts\RsvpStore;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom tables inside a transaction; caching would return stale seat counts.

/**
 * All SQL for RSVPs lives here. InnoDB row locks make the seat count safe under concurrency.
 */
final class RsvpRepository implements RsvpStore {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Start a database transaction.
	 */
	public function begin(): void {
		$this->run( 'START TRANSACTION' );
	}

	/**
	 * Make all changes since begin() permanent.
	 */
	public function commit(): void {
		$this->run( 'COMMIT' );
	}

	/**
	 * Undo all changes since begin().
	 */
	public function rollback(): void {
		$this->wpdb->query( 'ROLLBACK' );
	}

	/**
	 * Read an occurrence and lock its row until commit/rollback.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @return array{status: string, starts_at: string}|null
	 */
	public function lock_occurrence( int $occurrence_id ): ?array {
		$wpdb = $this->wpdb;

		// FOR UPDATE: other transactions trying to lock this row wait until we commit or roll back.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT status, starts_at FROM %i WHERE id = %d FOR UPDATE', $this->occurrences(), $occurrence_id ),
			ARRAY_A
		);
		$this->fail_on_error();

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Current RSVP status for a user, or null if they never RSVPed.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @param int $user_id       User ID.
	 */
	public function rsvp_status( int $occurrence_id, int $user_id ): ?string {
		$wpdb = $this->wpdb;

		$status = $wpdb->get_var(
			$wpdb->prepare( 'SELECT status FROM %i WHERE occurrence_id = %d AND user_id = %d', $this->rsvps(), $occurrence_id, $user_id )
		);
		$this->fail_on_error();

		return null === $status ? null : (string) $status;
	}

	/**
	 * Add one to rsvp_count only if a seat is free.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 */
	public function take_seat( int $occurrence_id ): bool {
		$wpdb = $this->wpdb;

		// The capacity check and the increment happen in one statement, so they can't be split by another request.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET rsvp_count = rsvp_count + 1 WHERE id = %d AND ( capacity IS NULL OR rsvp_count < capacity )',
				$this->occurrences(),
				$occurrence_id
			)
		);
		$this->fail_on_error();

		return 1 === $updated;
	}

	/**
	 * Subtract one from rsvp_count, never going below zero.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 */
	public function release_seat( int $occurrence_id ): void {
		$wpdb = $this->wpdb;

		$wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET rsvp_count = rsvp_count - 1 WHERE id = %d AND rsvp_count > 0', $this->occurrences(), $occurrence_id )
		);
		$this->fail_on_error();
	}

	/**
	 * Create or reactivate the user's RSVP as "going".
	 *
	 * @param int    $occurrence_id Occurrence ID.
	 * @param int    $user_id       User ID.
	 * @param string $now           UTC 'Y-m-d H:i:s'.
	 */
	public function mark_going( int $occurrence_id, int $user_id, string $now ): void {
		$wpdb = $this->wpdb;

		// The unique (occurrence_id, user_id) key turns a second RSVP into an update instead of a duplicate row.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (occurrence_id, user_id, status, created_at, updated_at) VALUES (%d, %d, 'going', %s, %s)
				ON DUPLICATE KEY UPDATE status = 'going', updated_at = VALUES(updated_at)",
				$this->rsvps(),
				$occurrence_id,
				$user_id,
				$now,
				$now
			)
		);
		$this->fail_on_error();
	}

	/**
	 * Mark the user's RSVP as "cancelled".
	 *
	 * @param int    $occurrence_id Occurrence ID.
	 * @param int    $user_id       User ID.
	 * @param string $now           UTC 'Y-m-d H:i:s'.
	 */
	public function mark_cancelled( int $occurrence_id, int $user_id, string $now ): void {
		$this->wpdb->update(
			$this->rsvps(),
			array(
				'status'     => 'cancelled',
				'updated_at' => $now,
			),
			array(
				'occurrence_id' => $occurrence_id,
				'user_id'       => $user_id,
			),
			array( '%s', '%s' ),
			array( '%d', '%d' )
		);
		$this->fail_on_error();
	}

	/**
	 * Run a statement with no parameters and stop on failure.
	 *
	 * @param string $sql Fixed SQL such as 'COMMIT'.
	 */
	private function run( string $sql ): void {
		$this->wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed statements only, no input.
		$this->fail_on_error();
	}

	/**
	 * $wpdb reports errors by returning false instead of throwing, so check after every write or lock.
	 *
	 * Without this, a lock-wait timeout would look like "occurrence not found".
	 *
	 * @throws RuntimeException When the last query failed.
	 */
	private function fail_on_error(): void {
		if ( '' !== $this->wpdb->last_error ) {
			throw new RuntimeException( 'Database error: ' . esc_html( $this->wpdb->last_error ) );
		}
	}

	/**
	 * Occurrences table name.
	 */
	private function occurrences(): string {
		return $this->wpdb->prefix . 'campushub_occurrences';
	}

	/**
	 * RSVPs table name.
	 */
	private function rsvps(): string {
		return $this->wpdb->prefix . 'campushub_rsvps';
	}
}
