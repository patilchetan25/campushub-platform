<?php
/**
 * Reads and writes the campushub_feed_items table.
 *
 * @package CampusHub
 */

namespace CampusHub\Database\Repository;

use CampusHub\Contracts\FeedItemStore;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table used only by the importer.

/**
 * All SQL for feed items lives here.
 */
final class FeedItemRepository implements FeedItemStore {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Everything previously imported from a source.
	 *
	 * @param string $source_id Feed source ID.
	 * @return array<string, array{event_id: int, content_hash: string}>
	 */
	public function all_for_source( string $source_id ): array {
		$wpdb = $this->wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT external_uid, event_id, content_hash FROM %i WHERE source_id = %s', $this->table(), $source_id ),
			ARRAY_A
		);

		$items = array();

		foreach ( (array) $rows as $row ) {
			$items[ (string) $row['external_uid'] ] = array(
				'event_id'     => (int) $row['event_id'],
				'content_hash' => (string) $row['content_hash'],
			);
		}

		return $items;
	}

	/**
	 * Remember (or update) the event and hash for one feed item.
	 *
	 * @param string $source_id    Feed source ID.
	 * @param string $external_uid UID from the feed.
	 * @param int    $event_id     Local event post ID.
	 * @param string $content_hash EventData::hash() at import time.
	 * @param string $now          UTC 'Y-m-d H:i:s'.
	 */
	public function save( string $source_id, string $external_uid, int $event_id, string $content_hash, string $now ): void {
		$wpdb = $this->wpdb;

		// The unique (source_id, external_uid) key turns a repeat import into an update, never a duplicate.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (source_id, external_uid, event_id, content_hash, last_seen_at) VALUES (%s, %s, %d, %s, %s)
				ON DUPLICATE KEY UPDATE event_id = VALUES(event_id), content_hash = VALUES(content_hash), last_seen_at = VALUES(last_seen_at)',
				$this->table(),
				$source_id,
				$external_uid,
				$event_id,
				$content_hash,
				$now
			)
		);
	}

	/**
	 * Forget feed items whose local event was permanently deleted.
	 *
	 * @param int $event_id Local event post ID.
	 */
	public function delete_for_event( int $event_id ): void {
		$this->wpdb->delete( $this->table(), array( 'event_id' => $event_id ), array( '%d' ) );
	}

	/**
	 * Full table name.
	 */
	private function table(): string {
		return $this->wpdb->prefix . 'campushub_feed_items';
	}
}
