<?php
/**
 * Tests for the RsvpService class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Service;

use CampusHub\Contracts\RsvpStore;
use CampusHub\Service\RsvpOutcome;
use CampusHub\Service\RsvpService;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RsvpServiceTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const NOW    = '2026-12-01 12:00:00';
	private const FUTURE = '2026-12-03 10:00:00';
	private const PAST   = '2026-11-30 10:00:00';

	/**
	 * Fake storage.
	 *
	 * @var RsvpStore&Mockery\MockInterface
	 */
	private $store;

	protected function setUp(): void {
		parent::setUp();
		$this->store = Mockery::mock( RsvpStore::class );
		$this->store->shouldReceive( 'begin' )->once()->byDefault();
	}

	public function test_reserves_a_free_seat_and_commits(): void {
		$this->given_occurrence( 'scheduled', self::FUTURE );
		$this->store->shouldReceive( 'rsvp_status' )->with( 1, 42 )->andReturn( null );
		$this->store->shouldReceive( 'take_seat' )->once()->with( 1 )->andReturn( true );
		$this->store->shouldReceive( 'mark_going' )->once()->with( 1, 42, self::NOW );
		$this->store->shouldReceive( 'commit' )->once();
		$this->store->shouldNotReceive( 'rollback' );

		$this->assertSame( RsvpOutcome::Reserved, $this->service()->reserve( 1, 42 ) );
	}

	public function test_re_rsvp_after_cancelling_is_allowed(): void {
		$this->given_occurrence( 'scheduled', self::FUTURE );
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( 'cancelled' );
		$this->store->shouldReceive( 'take_seat' )->once()->andReturn( true );
		$this->store->shouldReceive( 'mark_going' )->once();
		$this->store->shouldReceive( 'commit' )->once();

		$this->assertSame( RsvpOutcome::Reserved, $this->service()->reserve( 1, 42 ) );
	}

	public function test_double_click_does_not_take_a_second_seat(): void {
		$this->given_occurrence( 'scheduled', self::FUTURE );
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( 'going' );
		$this->store->shouldNotReceive( 'take_seat' );
		$this->store->shouldReceive( 'rollback' )->once();

		$this->assertSame( RsvpOutcome::AlreadyGoing, $this->service()->reserve( 1, 42 ) );
	}

	public function test_full_event_rolls_back(): void {
		$this->given_occurrence( 'scheduled', self::FUTURE );
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( null );
		$this->store->shouldReceive( 'take_seat' )->andReturn( false );
		$this->store->shouldNotReceive( 'mark_going' );
		$this->store->shouldReceive( 'rollback' )->once();
		$this->store->shouldNotReceive( 'commit' );

		$this->assertSame( RsvpOutcome::Full, $this->service()->reserve( 1, 42 ) );
	}

	public function test_past_event_is_closed(): void {
		$this->given_occurrence( 'scheduled', self::PAST );
		$this->store->shouldNotReceive( 'take_seat' );
		$this->store->shouldReceive( 'rollback' )->once();

		$this->assertSame( RsvpOutcome::Closed, $this->service()->reserve( 1, 42 ) );
	}

	public function test_event_starting_right_now_is_closed(): void {
		$this->given_occurrence( 'scheduled', self::NOW );
		$this->store->shouldReceive( 'rollback' )->once();

		$this->assertSame( RsvpOutcome::Closed, $this->service()->reserve( 1, 42 ) );
	}

	public function test_cancelled_event_is_closed(): void {
		$this->given_occurrence( 'cancelled', self::FUTURE );
		$this->store->shouldNotReceive( 'take_seat' );
		$this->store->shouldReceive( 'rollback' )->once();

		$this->assertSame( RsvpOutcome::Closed, $this->service()->reserve( 1, 42 ) );
	}

	public function test_unknown_occurrence_is_not_found(): void {
		$this->store->shouldReceive( 'lock_occurrence' )->with( 999 )->andReturn( null );
		$this->store->shouldReceive( 'rollback' )->once();

		$this->assertSame( RsvpOutcome::NotFound, $this->service()->reserve( 999, 42 ) );
	}

	public function test_storage_error_rolls_back_and_rethrows(): void {
		$this->given_occurrence( 'scheduled', self::FUTURE );
		$this->store->shouldReceive( 'rsvp_status' )->andThrow( new RuntimeException( 'Lock wait timeout' ) );
		$this->store->shouldReceive( 'rollback' )->once();
		$this->store->shouldNotReceive( 'commit' );

		$this->expectException( RuntimeException::class );

		$this->service()->reserve( 1, 42 );
	}

	public function test_cancel_frees_the_seat_and_commits(): void {
		$this->given_occurrence( 'scheduled', self::FUTURE );
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( 'going' );
		$this->store->shouldReceive( 'mark_cancelled' )->once()->with( 1, 42, self::NOW );
		$this->store->shouldReceive( 'release_seat' )->once()->with( 1 );
		$this->store->shouldReceive( 'commit' )->once();

		$this->assertSame( RsvpOutcome::Cancelled, $this->service()->cancel( 1, 42 ) );
	}

	public function test_cancelling_twice_does_not_free_a_second_seat(): void {
		$this->given_occurrence( 'scheduled', self::FUTURE );
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( 'cancelled' );
		$this->store->shouldNotReceive( 'release_seat' );
		$this->store->shouldReceive( 'rollback' )->once();

		$this->assertSame( RsvpOutcome::NotGoing, $this->service()->cancel( 1, 42 ) );
	}

	public function test_cancel_unknown_occurrence_is_not_found(): void {
		$this->store->shouldReceive( 'lock_occurrence' )->andReturn( null );
		$this->store->shouldReceive( 'rollback' )->once();

		$this->assertSame( RsvpOutcome::NotFound, $this->service()->cancel( 999, 42 ) );
	}

	private function service(): RsvpService {
		return new RsvpService( $this->store, static fn(): string => self::NOW );
	}

	private function given_occurrence( string $status, string $starts_at ): void {
		$this->store->shouldReceive( 'lock_occurrence' )->with( 1 )->andReturn(
			array(
				'status'    => $status,
				'starts_at' => $starts_at,
			)
		);
	}
}
