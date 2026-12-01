<?php
/**
 * What we know about an event imported earlier from a feed.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot of a previously imported event, used to decide what to do with it now.
 */
final readonly class ImportedItem {

	/**
	 * Constructor.
	 *
	 * @param int               $event_id     Local event post ID.
	 * @param string            $content_hash Hash it was last imported with.
	 * @param DateTimeImmutable $starts_at    When it starts (UTC).
	 * @param bool              $cancelled    Whether an earlier import already cancelled it.
	 */
	public function __construct(
		public int $event_id,
		public string $content_hash,
		public DateTimeImmutable $starts_at,
		public bool $cancelled = false
	) {}
}
