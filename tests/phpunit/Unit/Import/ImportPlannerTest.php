<?php
/**
 * Tests for the ImportPlanner class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import;

use CampusHub\Domain\EventData;
use CampusHub\Import\ImportedItem;
use CampusHub\Import\ImportPlanner;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ImportPlannerTest extends TestCase {

	private DateTimeImmutable $now;

	protected function setUp(): void {
		parent::setUp();
		$this->now = new DateTimeImmutable( '2026-12-01 12:00:00 UTC' );
	}

	public function test_first_import_creates_everything(): void {
		$plan = $this->plan( array( $this->event( 'a' ), $this->event( 'b' ) ), array() );

		$this->assertCount( 2, $plan->create );
		$this->assertSame( array(), $plan->update );
		$this->assertSame( array(), $plan->cancel );
	}

	public function test_running_again_with_the_same_feed_changes_nothing(): void {
		$a = $this->event( 'a' );

		$plan = $this->plan( array( $a ), array( 'a' => $this->item( 10, $a->hash() ) ) );

		$this->assertSame( array(), $plan->create );
		$this->assertSame( array(), $plan->update );
		$this->assertSame( array( 10 ), $plan->unchanged );
	}

	public function test_changed_event_is_updated(): void {
		$old = $this->event( 'a', 'Old title' );
		$new = $this->event( 'a', 'New title' );

		$plan = $this->plan( array( $new ), array( 'a' => $this->item( 10, $old->hash() ) ) );

		$this->assertCount( 1, $plan->update );
		$this->assertSame( 10, $plan->update[0]['event_id'] );
		$this->assertSame( 'New title', $plan->update[0]['event']->title );
	}

	public function test_cancelled_event_that_reappears_is_restored(): void {
		$a = $this->event( 'a' );

		$plan = $this->plan( array( $a ), array( 'a' => $this->item( 10, $a->hash(), cancelled: true ) ) );

		$this->assertCount( 1, $plan->update, 'Same content, but it must be un-cancelled.' );
		$this->assertSame( array(), $plan->unchanged );
	}

	public function test_upcoming_event_missing_from_feed_is_cancelled(): void {
		$plan = $this->plan(
			array( $this->event( 'keep' ) ),
			array(
				'keep' => $this->item( 10, $this->event( 'keep' )->hash() ),
				'gone' => $this->item( 11, 'old-hash' ),
			)
		);

		$this->assertSame( array( 11 ), $plan->cancel );
	}

	public function test_past_event_missing_from_feed_is_left_alone(): void {
		$plan = $this->plan(
			array( $this->event( 'keep' ) ),
			array(
				'keep' => $this->item( 10, $this->event( 'keep' )->hash() ),
				'over' => $this->item( 11, 'old-hash', '2026-11-20 10:00:00' ),
			)
		);

		$this->assertSame( array(), $plan->cancel );
		$this->assertSame( array( 11 ), $plan->kept_past );
	}

	public function test_already_cancelled_event_is_not_cancelled_again(): void {
		$plan = $this->plan(
			array( $this->event( 'keep' ) ),
			array(
				'keep' => $this->item( 10, $this->event( 'keep' )->hash() ),
				'gone' => $this->item( 11, 'old-hash', cancelled: true ),
			)
		);

		$this->assertSame( array(), $plan->cancel );
	}

	public function test_brake_stops_an_empty_feed_from_cancelling_everything(): void {
		$plan = $this->plan( array(), array( 'a' => $this->item( 10, 'h' ) ) );

		$this->assertTrue( $plan->is_aborted() );
		$this->assertStringContainsString( 'Feed has no events', $plan->aborted );
		$this->assertSame( array(), $plan->cancel, 'An aborted plan changes nothing.' );
	}

	public function test_empty_feed_with_nothing_upcoming_is_fine(): void {
		$plan = $this->plan( array(), array( 'over' => $this->item( 10, 'h', '2026-11-20 10:00:00' ) ) );

		$this->assertFalse( $plan->is_aborted() );
		$this->assertSame( array( 10 ), $plan->kept_past );
	}

	public function test_brake_stops_cancelling_more_than_half_of_a_large_feed(): void {
		// 10 upcoming events, feed now only contains 4 → 6 cancels (60%).
		$plan = $this->plan( $this->events( 4 ), $this->items( 10 ) );

		$this->assertTrue( $plan->is_aborted() );
		$this->assertStringContainsString( '6 of 10', $plan->aborted );
	}

	public function test_exactly_half_is_still_allowed(): void {
		// 10 upcoming, 5 cancels = 50%: allowed (the rule is "more than half").
		$plan = $this->plan( $this->events( 5 ), $this->items( 10 ) );

		$this->assertFalse( $plan->is_aborted() );
		$this->assertCount( 5, $plan->cancel );
	}

	public function test_small_feeds_are_not_braked(): void {
		// 9 upcoming events (below the minimum), 8 cancelled: normal churn for a tiny feed.
		$plan = $this->plan( $this->events( 1 ), $this->items( 9 ) );

		$this->assertFalse( $plan->is_aborted() );
		$this->assertCount( 8, $plan->cancel );
	}

	public function test_past_events_do_not_count_towards_the_brake(): void {
		// 10 events imported, but 8 are over: only 2 upcoming, so the brake doesn't apply.
		$existing = $this->items( 10 );
		foreach ( array_slice( array_keys( $existing ), 0, 8 ) as $uid ) {
			$existing[ $uid ] = $this->item( $existing[ $uid ]->event_id, 'h', '2026-11-20 10:00:00' );
		}

		$plan = $this->plan( array(), $existing, force: false );

		$this->assertTrue( $plan->is_aborted(), 'Empty feed with 2 upcoming events still brakes.' );

		// Feed keeps e9 (upcoming): e0–e7 are past and left alone, e8 is the only cancellation.
		$plan = $this->plan( array( $this->event( 'e9' ) ), $existing );
		$this->assertFalse( $plan->is_aborted() );
		$this->assertCount( 8, $plan->kept_past );
		$this->assertSame( array( 108 ), $plan->cancel );
	}

	public function test_force_overrides_the_brake(): void {
		$plan = $this->plan( array(), $this->items( 10 ), force: true );

		$this->assertFalse( $plan->is_aborted() );
		$this->assertCount( 10, $plan->cancel );
	}

	private function plan( array $events, array $existing, bool $force = false ): \CampusHub\Import\ImportPlan {
		return ( new ImportPlanner() )->plan( $events, $existing, $this->now, $force );
	}

	private function event( string $uid, string $title = 'Event' ): EventData {
		return new EventData(
			$uid,
			$title,
			'',
			new DateTimeImmutable( '2026-12-10 15:00:00 UTC' ),
			new DateTimeImmutable( '2026-12-10 16:00:00 UTC' )
		);
	}

	private function item( int $event_id, string $hash, string $starts_at = '2026-12-10 15:00:00', bool $cancelled = false ): ImportedItem {
		return new ImportedItem( $event_id, $hash, new DateTimeImmutable( $starts_at . ' UTC' ), $cancelled );
	}

	/**
	 * Events e0 … e{n-1}.
	 *
	 * @return EventData[]
	 */
	private function events( int $count ): array {
		return array_map( fn( int $i ) => $this->event( 'e' . $i ), range( 0, $count - 1 ) );
	}

	/**
	 * Upcoming imported items e0 … e{n-1}, matching events() so kept ones count as unchanged.
	 *
	 * @return array<string, ImportedItem>
	 */
	private function items( int $count ): array {
		$items = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$items[ 'e' . $i ] = $this->item( 100 + $i, $this->event( 'e' . $i )->hash() );
		}
		return $items;
	}
}
