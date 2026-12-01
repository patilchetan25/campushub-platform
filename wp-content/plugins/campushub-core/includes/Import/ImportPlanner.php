<?php
/**
 * Decides what an import should change.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use CampusHub\Domain\EventData;
use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Compares a feed with what was imported before. Pure logic: no database, no WordPress.
 */
final class ImportPlanner {

	/**
	 * The brake only applies once a feed has at least this many upcoming events (small feeds change a lot).
	 */
	public const BRAKE_MIN_UPCOMING = 10;

	/**
	 * Refuse to cancel more than this share of a feed's upcoming events in one run.
	 */
	public const BRAKE_MAX_SHARE = 0.5;

	/**
	 * Build the plan.
	 *
	 * @param EventData[]                 $events   Events in the feed right now.
	 * @param array<string, ImportedItem> $existing Earlier imports from this source, keyed by external UID.
	 * @param DateTimeImmutable           $now      Current time.
	 * @param bool                        $force    Skip the safety brake (an admin confirmed the big change).
	 */
	public function plan( array $events, array $existing, DateTimeImmutable $now, bool $force = false ): ImportPlan {
		$create    = array();
		$update    = array();
		$unchanged = array();
		$seen      = array();

		foreach ( $events as $event ) {
			$seen[ $event->uid ] = true;
			$item                = $existing[ $event->uid ] ?? null;

			if ( null === $item ) {
				$create[] = $event;
			} elseif ( $item->content_hash !== $event->hash() || $item->cancelled ) {
				// Changed, or back in the feed after we cancelled it: write it (and un-cancel it).
				$update[] = array(
					'event_id' => $item->event_id,
					'event'    => $event,
				);
			} else {
				$unchanged[] = $item->event_id;
			}
		}

		$cancel    = array();
		$kept_past = array();
		$upcoming  = 0;

		foreach ( $existing as $uid => $item ) {
			$is_upcoming = $item->starts_at > $now;

			if ( $is_upcoming && ! $item->cancelled ) {
				++$upcoming;
			}

			if ( isset( $seen[ $uid ] ) || $item->cancelled ) {
				continue;
			}

			// Feeds usually drop events once they're over; that's not a cancellation.
			if ( $is_upcoming ) {
				$cancel[] = $item->event_id;
			} else {
				$kept_past[] = $item->event_id;
			}
		}

		$reason = $force ? null : $this->brake( count( $events ), count( $cancel ), $upcoming );

		if ( null !== $reason ) {
			return new ImportPlan( aborted: $reason );
		}

		return new ImportPlan( $create, $update, $unchanged, $cancel, $kept_past );
	}

	/**
	 * Safety brake: a feed that suddenly empties or shrinks is more likely broken than truly cancelled.
	 *
	 * @param int $in_feed  Events in the feed now.
	 * @param int $cancels  Upcoming events that would be cancelled.
	 * @param int $upcoming Upcoming, not-yet-cancelled events imported earlier.
	 * @return string|null Reason to refuse, or null to go ahead.
	 */
	private function brake( int $in_feed, int $cancels, int $upcoming ): ?string {
		if ( 0 === $in_feed && $cancels > 0 ) {
			return sprintf( 'Feed has no events; refusing to cancel %d upcoming events. Re-run with --force if this is intended.', $cancels );
		}

		if ( $upcoming >= self::BRAKE_MIN_UPCOMING && $cancels > $upcoming * self::BRAKE_MAX_SHARE ) {
			return sprintf( 'Feed would cancel %d of %d upcoming events (over 50%%); refusing. Re-run with --force if this is intended.', $cancels, $upcoming );
		}

		return null;
	}
}
