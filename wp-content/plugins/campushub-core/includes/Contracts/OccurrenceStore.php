<?php
/**
 * Contract for writing occurrence rows.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for the occurrences read model.
 */
interface OccurrenceStore {

	/**
	 * Insert or update the occurrence row for an event.
	 *
	 * @param int   $event_id Event post ID.
	 * @param array $row      Column => value.
	 */
	public function save_for_event( int $event_id, array $row ): void;

	/**
	 * Hide an event's occurrences from listings and new RSVPs, keeping the rows and their RSVPs.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function hide_for_event( int $event_id ): void;

	/**
	 * Permanently remove an event's occurrences and every RSVP that points at them.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function delete_for_event( int $event_id ): void;
}
