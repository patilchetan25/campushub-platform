<?php
/**
 * The changes an import would make.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use CampusHub\Domain\EventData;

defined( 'ABSPATH' ) || exit;

/**
 * Decided before anything is written, so the same plan can be shown (dry run) or applied.
 */
final readonly class ImportPlan {

	/**
	 * Constructor.
	 *
	 * @param EventData[]                                        $create      New events.
	 * @param array<int, array{event_id: int, event: EventData}> $update   Changed (or reappearing) events.
	 * @param int[]                                              $unchanged   Event IDs that need no write.
	 * @param int[]                                              $cancel      Event IDs to cancel (future events gone from the feed).
	 * @param int[]                                              $kept_past   Event IDs gone from the feed but already in the past; left alone.
	 * @param string|null                                        $aborted     Why the plan was refused, or null.
	 */
	public function __construct(
		public array $create = array(),
		public array $update = array(),
		public array $unchanged = array(),
		public array $cancel = array(),
		public array $kept_past = array(),
		public ?string $aborted = null
	) {}

	/**
	 * Whether the safety brake refused this import.
	 */
	public function is_aborted(): bool {
		return null !== $this->aborted;
	}
}
