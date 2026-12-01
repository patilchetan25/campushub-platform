<?php
/**
 * Contract for remembering which feed item became which event.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Maps (feed source, external UID) to a local event and the content hash it was last imported with.
 */
interface FeedItemStore {

	/**
	 * Everything previously imported from a source.
	 *
	 * @param string $source_id Feed source ID.
	 * @return array<string, array{event_id: int, content_hash: string}> Keyed by external UID.
	 */
	public function all_for_source( string $source_id ): array;

	/**
	 * Remember (or update) the event and hash for one feed item.
	 *
	 * @param string $source_id    Feed source ID.
	 * @param string $external_uid UID from the feed.
	 * @param int    $event_id     Local event post ID.
	 * @param string $content_hash EventData::hash() at import time.
	 * @param string $now          UTC 'Y-m-d H:i:s'.
	 */
	public function save( string $source_id, string $external_uid, int $event_id, string $content_hash, string $now ): void;

	/**
	 * Forget feed items whose local event was permanently deleted.
	 *
	 * @param int $event_id Local event post ID.
	 */
	public function delete_for_event( int $event_id ): void;
}
