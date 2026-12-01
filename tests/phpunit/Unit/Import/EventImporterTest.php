<?php
/**
 * Tests for the EventImporter class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Contracts\EventStore;
use CampusHub\Contracts\FeedItemStore;
use CampusHub\Domain\EventData;
use CampusHub\Import\EventImporter;
use CampusHub\Import\FeedFetcher;
use CampusHub\Import\FeedSource;
use CampusHub\Import\ImportPlanner;
use CampusHub\Import\ImportReport;
use DateTimeImmutable;
use DateTimeZone;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EventImporterTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Fake feed item storage.
	 *
	 * @var FeedItemStore&Mockery\MockInterface
	 */
	private $items;

	/**
	 * Fake event storage.
	 *
	 * @var EventStore&Mockery\MockInterface
	 */
	private $events;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );

		$this->items  = Mockery::mock( FeedItemStore::class );
		$this->events = Mockery::mock( EventStore::class );

		$this->items->shouldReceive( 'all_for_source' )->andReturn( array() )->byDefault();
		$this->events->shouldReceive( 'states' )->andReturn( array() )->byDefault();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_first_import_creates_events_and_remembers_them(): void {
		$this->events->shouldReceive( 'create' )->twice()->andReturn( 101, 102 );
		$this->items->shouldReceive( 'save' )->once()->with( 'main', 'a', 101, Mockery::type( 'string' ), '2026-12-01 12:00:00' );
		$this->items->shouldReceive( 'save' )->once()->with( 'main', 'b', 102, Mockery::type( 'string' ), '2026-12-01 12:00:00' );

		$report = $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ), $this->item( 'b' ) ) );

		$this->assertSame( ImportReport::IMPORTED, $report->status );
		$this->assertSame( 2, $report->created );
	}

	public function test_same_feed_again_writes_nothing(): void {
		$this->given_imported( array( 'a' => $this->snapshot( 101, $this->hash_of( 'a' ) ) ) );
		$this->events->shouldNotReceive( 'create', 'update', 'cancel' );
		$this->items->shouldNotReceive( 'save' );

		$report = $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ) ) );

		$this->assertSame( 1, $report->unchanged );
		$this->assertSame( 0, $report->created + $report->updated + $report->cancelled );
	}

	public function test_changed_event_is_updated(): void {
		$this->given_imported( array( 'a' => $this->snapshot( 101, 'old-hash' ) ) );
		$this->events->shouldReceive( 'update' )->once()->with( 101, Mockery::type( EventData::class ) );
		$this->items->shouldReceive( 'save' )->once();

		$this->assertSame( 1, $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ) ) )->updated );
	}

	public function test_upcoming_event_gone_from_feed_is_cancelled(): void {
		$this->given_imported(
			array(
				'a'    => $this->snapshot( 101, $this->hash_of( 'a' ) ),
				'gone' => $this->snapshot( 102, 'h' ),
			)
		);
		$this->events->shouldReceive( 'cancel' )->once()->with( 102 );

		$this->assertSame( 1, $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ) ) )->cancelled );
	}

	public function test_dry_run_reports_but_writes_nothing(): void {
		$this->given_imported( array( 'gone' => $this->snapshot( 102, 'h' ) ) );
		$this->events->shouldNotReceive( 'create', 'update', 'cancel' );
		$this->items->shouldNotReceive( 'save', 'delete_for_event' );

		$report = $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ) ), dry_run: true );

		$this->assertTrue( $report->dry_run );
		$this->assertSame( 1, $report->created );
		$this->assertSame( 1, $report->cancelled );
	}

	public function test_safety_brake_aborts_without_writing(): void {
		$this->given_imported( array( 'a' => $this->snapshot( 101, 'h' ) ) );
		$this->events->shouldNotReceive( 'cancel' );

		$report = $this->importer()->import_body( $this->source(), '{"events": []}' );

		$this->assertSame( ImportReport::ABORTED, $report->status );
		$this->assertStringContainsString( 'Feed has no events', $report->messages[ array_key_last( $report->messages ) ] );
	}

	public function test_unreadable_feed_fails_without_writing(): void {
		$this->events->shouldNotReceive( 'create', 'update', 'cancel' );

		$report = $this->importer()->import_body( $this->source(), '<html>502 Bad Gateway</html>' );

		$this->assertSame( ImportReport::FAILED, $report->status );
		$this->assertStringContainsString( 'not valid JSON', $report->messages[0] );
	}

	public function test_bad_items_are_reported_and_good_ones_imported(): void {
		$this->events->shouldReceive( 'create' )->once()->andReturn( 101 );
		$this->items->shouldReceive( 'save' )->once();

		$report = $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ), array( 'id' => 'broken' ) ) );

		$this->assertSame( 1, $report->created );
		$this->assertStringContainsString( 'Item 1 skipped', $report->messages[0] );
	}

	public function test_one_failing_write_does_not_stop_the_others(): void {
		$this->events->shouldReceive( 'create' )->andReturnUsing(
			static function ( EventData $event ) {
				if ( 'a' === $event->uid ) {
					throw new RuntimeException( 'Database is read-only' );
				}
				return 102;
			}
		);
		$this->items->shouldReceive( 'save' )->once()->with( 'main', 'b', 102, Mockery::any(), Mockery::any() );

		$report = $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ), $this->item( 'b' ) ) );

		$this->assertSame( 1, $report->created, 'Only the successful create counts.' );
		$this->assertStringContainsString( 'Could not create "a"', $report->messages[ array_key_last( $report->messages ) ] );
	}

	public function test_permanently_deleted_event_is_recreated(): void {
		$this->items->shouldReceive( 'all_for_source' )->andReturn(
			array(
				'a' => array(
					'event_id'     => 101,
					'content_hash' => $this->hash_of( 'a' ),
				),
			)
		);
		$this->events->shouldReceive( 'states' )->andReturn( array() ); // Post 101 no longer exists.
		$this->items->shouldReceive( 'delete_for_event' )->once()->with( 101 );
		$this->events->shouldReceive( 'create' )->once()->andReturn( 201 );
		$this->items->shouldReceive( 'save' )->once()->with( 'main', 'a', 201, Mockery::any(), Mockery::any() );

		$this->assertSame( 1, $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ) ) )->created );
	}

	public function test_trashed_event_is_left_alone(): void {
		$this->items->shouldReceive( 'all_for_source' )->andReturn(
			array(
				'a' => array(
					'event_id'     => 101,
					'content_hash' => 'old-hash',
				),
			)
		);
		$this->events->shouldReceive( 'states' )->andReturn(
			array(
				101 => array(
					'status'    => 'trash',
					'starts_at' => new DateTimeImmutable( '2026-12-10 15:00:00 UTC' ),
					'cancelled' => false,
				),
			)
		);
		$this->events->shouldNotReceive( 'create', 'update', 'cancel' );

		$report = $this->importer()->import_body( $this->source(), $this->feed( $this->item( 'a' ) ) );

		$this->assertSame( 1, $report->skipped );
	}

	public function test_invalid_source_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );

		new FeedSource( 'Main Calendar!', 'https://example.edu/feed.ics', 'ical' );
	}

	private function importer(): EventImporter {
		return new EventImporter(
			new FeedFetcher(),
			$this->items,
			$this->events,
			new ImportPlanner(),
			new DateTimeZone( 'UTC' ),
			static fn(): DateTimeImmutable => new DateTimeImmutable( '2026-12-01 12:00:00 UTC' )
		);
	}

	private function source(): FeedSource {
		return new FeedSource( 'main', 'https://calendar.example.edu/events.json', 'json' );
	}

	/**
	 * Feed items exist for these UIDs and their posts are published.
	 *
	 * @param array<string, array{event_id: int, content_hash: string, starts_at: DateTimeImmutable}> $snapshots By UID.
	 */
	private function given_imported( array $snapshots ): void {
		$items  = array();
		$states = array();

		foreach ( $snapshots as $uid => $snapshot ) {
			$items[ $uid ]                   = array(
				'event_id'     => $snapshot['event_id'],
				'content_hash' => $snapshot['content_hash'],
			);
			$states[ $snapshot['event_id'] ] = array(
				'status'    => 'publish',
				'starts_at' => $snapshot['starts_at'],
				'cancelled' => false,
			);
		}

		$this->items->shouldReceive( 'all_for_source' )->andReturn( $items );
		$this->events->shouldReceive( 'states' )->andReturn( $states );
	}

	private function snapshot( int $event_id, string $hash ): array {
		return array(
			'event_id'     => $event_id,
			'content_hash' => $hash,
			'starts_at'    => new DateTimeImmutable( '2026-12-10 15:00:00 UTC' ),
		);
	}

	private function item( string $uid ): array {
		return array(
			'id'    => $uid,
			'title' => 'Event ' . $uid,
			'start' => '2026-12-10T15:00:00Z',
			'end'   => '2026-12-10T16:00:00Z',
		);
	}

	private function hash_of( string $uid ): string {
		return ( new \CampusHub\Import\Parser\JsonParser() )->parse( $this->feed( $this->item( $uid ) ) )->events[0]->hash();
	}

	private function feed( array ...$items ): string {
		return (string) json_encode( array( 'events' => $items ) );
	}
}
