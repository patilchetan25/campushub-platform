<?php
/**
 * Contract for writing imported events.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

use CampusHub\Domain\EventData;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, updates and cancels local events from feed data.
 */
interface EventStore {

	/**
	 * Create a published event.
	 *
	 * @param EventData $event     Event from the feed.
	 * @param string    $source_id Feed source it came from.
	 * @return int New event ID.
	 * @throws \RuntimeException When WordPress refuses the post.
	 */
	public function create( EventData $event, string $source_id ): int;

	/**
	 * Overwrite an event with fresh feed data, and un-cancel it.
	 *
	 * @param int       $event_id Event ID.
	 * @param EventData $event    Event from the feed.
	 * @throws \RuntimeException When WordPress refuses the update.
	 */
	public function update( int $event_id, EventData $event ): void;

	/**
	 * Mark an event as cancelled (its RSVPs are kept).
	 *
	 * @param int $event_id Event ID.
	 * @throws \RuntimeException When WordPress refuses the update.
	 */
	public function cancel( int $event_id ): void;

	/**
	 * Current state of events, in one query. IDs whose post no longer exists are left out.
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array<int, array{status: string, starts_at: \DateTimeImmutable|null, cancelled: bool}>
	 */
	public function states( array $event_ids ): array;
}
