<?php
/**
 * RSVP business rules.
 *
 * @package CampusHub
 */

namespace CampusHub\Service;

use CampusHub\Contracts\RsvpStore;
use Closure;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Reserves and cancels seats without ever overbooking.
 */
final class RsvpService {

	/**
	 * Returns the current UTC time as 'Y-m-d H:i:s'. Injectable so tests can control the clock.
	 *
	 * @var Closure(): string
	 */
	private Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param RsvpStore    $store RSVP storage.
	 * @param Closure|null $clock Returns the current UTC time; defaults to gmdate().
	 */
	public function __construct( private RsvpStore $store, ?Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): string => gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Reserve a seat for a user.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @param int $user_id       User ID.
	 * @throws Throwable Re-thrown after rolling back if storage fails.
	 */
	public function reserve( int $occurrence_id, int $user_id ): RsvpOutcome {
		return $this->in_transaction(
			function () use ( $occurrence_id, $user_id ): RsvpOutcome {
				$now = ( $this->clock )();

				// Locks the row: a second request for the same event waits here until we finish.
				$occurrence = $this->store->lock_occurrence( $occurrence_id );

				if ( null === $occurrence ) {
					return RsvpOutcome::NotFound;
				}

				if ( 'scheduled' !== $occurrence['status'] || $occurrence['starts_at'] <= $now ) {
					return RsvpOutcome::Closed;
				}

				// Clicking twice must not take two seats.
				if ( 'going' === $this->store->rsvp_status( $occurrence_id, $user_id ) ) {
					return RsvpOutcome::AlreadyGoing;
				}

				if ( ! $this->store->take_seat( $occurrence_id ) ) {
					return RsvpOutcome::Full;
				}

				$this->store->mark_going( $occurrence_id, $user_id, $now );

				return RsvpOutcome::Reserved;
			}
		);
	}

	/**
	 * Cancel a user's RSVP and free their seat.
	 *
	 * @param int $occurrence_id Occurrence ID.
	 * @param int $user_id       User ID.
	 * @throws Throwable Re-thrown after rolling back if storage fails.
	 */
	public function cancel( int $occurrence_id, int $user_id ): RsvpOutcome {
		return $this->in_transaction(
			function () use ( $occurrence_id, $user_id ): RsvpOutcome {
				if ( null === $this->store->lock_occurrence( $occurrence_id ) ) {
					return RsvpOutcome::NotFound;
				}

				// Cancelling twice must not free two seats.
				if ( 'going' !== $this->store->rsvp_status( $occurrence_id, $user_id ) ) {
					return RsvpOutcome::NotGoing;
				}

				$this->store->mark_cancelled( $occurrence_id, $user_id, ( $this->clock )() );
				$this->store->release_seat( $occurrence_id );

				return RsvpOutcome::Cancelled;
			}
		);
	}

	/**
	 * Run $work in a transaction: commit only on success, roll back on any other outcome or error.
	 *
	 * @param Closure $work Steps to run while the transaction is open; returns an RsvpOutcome.
	 * @throws Throwable Re-thrown after rolling back.
	 */
	private function in_transaction( Closure $work ): RsvpOutcome {
		$this->store->begin();

		try {
			$outcome = $work();
		} catch ( Throwable $error ) {
			$this->store->rollback();
			throw $error;
		}

		if ( RsvpOutcome::Reserved === $outcome || RsvpOutcome::Cancelled === $outcome ) {
			$this->store->commit();
		} else {
			// Nothing changed, but rolling back releases the row lock straight away.
			$this->store->rollback();
		}

		return $outcome;
	}
}
