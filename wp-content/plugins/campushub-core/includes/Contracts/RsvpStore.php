<?php
/**
 * Contract for RSVP storage, including the transaction primitives RsvpService needs.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for RSVPs and occurrence seat counts.
 */
interface RsvpStore {

	/**
	 * Start a database transaction.
	 */
	public function begin(): void;

	/**
	 * Make all changes since begin() permanent.
	 */
	public function commit(): void;

	/**
	 * Undo all changes since begin().
	 */
	public function rollback(): void;

	/**
	 * Read an occurrence and lock its row until commit/rollback.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @return array{status: string, starts_at: string}|null Null if it doesn't exist.
	 */
	public function lock_occurrence( int $occurrence_id ): ?array;

	/**
	 * Current RSVP status for a user, or null if they never RSVPed.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @param int $user_id       User ID.
	 */
	public function rsvp_status( int $occurrence_id, int $user_id ): ?string;

	/**
	 * Add one to rsvp_count only if a seat is free.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @return bool False if the occurrence is full.
	 */
	public function take_seat( int $occurrence_id ): bool;

	/**
	 * Subtract one from rsvp_count, never going below zero.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 */
	public function release_seat( int $occurrence_id ): void;

	/**
	 * Create or reactivate the user's RSVP as "going".
	 *
	 * @param int    $occurrence_id Occurrence ID.
	 * @param int    $user_id       User ID.
	 * @param string $now           UTC 'Y-m-d H:i:s'.
	 */
	public function mark_going( int $occurrence_id, int $user_id, string $now ): void;

	/**
	 * Mark the user's RSVP as "cancelled".
	 *
	 * @param int    $occurrence_id Occurrence ID.
	 * @param int    $user_id       User ID.
	 * @param string $now           UTC 'Y-m-d H:i:s'.
	 */
	public function mark_cancelled( int $occurrence_id, int $user_id, string $now ): void;
}
