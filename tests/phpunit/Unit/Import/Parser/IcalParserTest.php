<?php
/**
 * Tests for the IcalParser class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import\Parser;

use CampusHub\Import\Parser\IcalParser;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class IcalParserTest extends TestCase {

	public function test_timezone_event_is_converted_to_utc(): void {
		$event = $this->only_event(
			"UID:fair@college.edu\r\nSUMMARY:Winter Career Fair\r\nDTSTART;TZID=America/New_York:20261203T100000\r\nDTEND;TZID=America/New_York:20261203T140000"
		);

		$this->assertSame( 'fair@college.edu', $event->uid );
		$this->assertSame( 'Winter Career Fair', $event->title );
		$this->assertSame( '2026-12-03 15:00:00', $event->starts_at->format( 'Y-m-d H:i:s' ), '10:00 New York = 15:00 UTC' );
		$this->assertSame( '2026-12-03 19:00:00', $event->ends_at->format( 'Y-m-d H:i:s' ) );
		$this->assertFalse( $event->all_day );
	}

	public function test_utc_times_stay_utc(): void {
		$event = $this->only_event( "UID:a\r\nSUMMARY:Talk\r\nDTSTART:20261203T150000Z\r\nDTEND:20261203T160000Z" );

		$this->assertSame( '2026-12-03 15:00:00', $event->starts_at->format( 'Y-m-d H:i:s' ) );
	}

	public function test_floating_time_uses_the_site_timezone(): void {
		// No TZID and no Z: "10:00 wherever you are". We read it in the site's timezone (New York here).
		$event = $this->only_event( "UID:a\r\nSUMMARY:Talk\r\nDTSTART:20261203T100000\r\nDTEND:20261203T110000" );

		$this->assertSame( '2026-12-03 15:00:00', $event->starts_at->format( 'Y-m-d H:i:s' ) );
	}

	public function test_all_day_event_without_end_lasts_one_day(): void {
		$event = $this->only_event( "UID:a\r\nSUMMARY:Reading Day\r\nDTSTART;VALUE=DATE:20261210" );

		$this->assertTrue( $event->all_day );
		$this->assertSame( '2026-12-10 05:00:00', $event->starts_at->format( 'Y-m-d H:i:s' ), 'Midnight New York' );
		$this->assertSame( '2026-12-11 05:00:00', $event->ends_at->format( 'Y-m-d H:i:s' ) );
	}

	public function test_duration_instead_of_end(): void {
		$event = $this->only_event( "UID:a\r\nSUMMARY:Talk\r\nDTSTART:20261203T150000Z\r\nDURATION:PT90M" );

		$this->assertSame( '2026-12-03 16:30:00', $event->ends_at->format( 'Y-m-d H:i:s' ) );
	}

	public function test_timed_event_without_end_ends_when_it_starts(): void {
		$event = $this->only_event( "UID:a\r\nSUMMARY:Deadline\r\nDTSTART:20261203T150000Z" );

		$this->assertEquals( $event->starts_at, $event->ends_at );
	}

	public function test_folded_lines_and_escaped_characters_are_decoded(): void {
		$event = $this->only_event(
			"UID:a\r\nSUMMARY:Biology\\, Chemistry \; Physics\r\nDESCRIPTION:Line one\\nLine two that is long enough to be\r\n  folded onto the next line\r\nDTSTART:20261203T150000Z"
		);

		$this->assertSame( 'Biology, Chemistry ; Physics', $event->title );
		$this->assertSame( "Line one\nLine two that is long enough to be folded onto the next line", $event->description );
	}

	public function test_url_is_kept(): void {
		$event = $this->only_event( "UID:a\r\nSUMMARY:Talk\r\nDTSTART:20261203T150000Z\r\nURL:https://college.edu/talk" );

		$this->assertSame( 'https://college.edu/talk', $event->url );
	}

	/**
	 * @dataProvider skipped_events
	 */
	public function test_bad_or_unsupported_events_are_skipped_and_reported( string $lines, string $expected_error ): void {
		$result = $this->parser()->parse(
			$this->calendar( $lines, "UID:good\r\nSUMMARY:Good\r\nDTSTART:20261203T150000Z" )
		);

		$this->assertCount( 1, $result->events, 'The valid event is still imported.' );
		$this->assertSame( 'good', $result->events[0]->uid );
		$this->assertStringContainsString( $expected_error, $result->errors[0] );
	}

	public static function skipped_events(): array {
		return array(
			'missing UID'         => array( "SUMMARY:No id\r\nDTSTART:20261203T150000Z", 'Missing id' ),
			'missing SUMMARY'     => array( "UID:x\r\nDTSTART:20261203T150000Z", 'Missing title' ),
			'missing DTSTART'     => array( "UID:x\r\nSUMMARY:No start", 'Missing DTSTART' ),
			'end before start'    => array( "UID:x\r\nSUMMARY:Backwards\r\nDTSTART:20261203T150000Z\r\nDTEND:20261203T140000Z", 'End is before start' ),
			'javascript url'      => array( "UID:x\r\nSUMMARY:Bad link\r\nDTSTART:20261203T150000Z\r\nURL:javascript:alert(1)", 'http:// or https://' ),
			'cancelled'           => array( "UID:x\r\nSUMMARY:Off\r\nSTATUS:CANCELLED\r\nDTSTART:20261203T150000Z", 'cancelled in the feed' ),
			'recurrence override' => array( "UID:x\r\nSUMMARY:Moved\r\nRECURRENCE-ID:20261210T150000Z\r\nDTSTART:20261211T150000Z", 'recurring series' ),
		);
	}

	public function test_recurring_event_imports_first_date_with_a_warning(): void {
		$result = $this->parser()->parse(
			$this->calendar( "UID:weekly\r\nSUMMARY:Office Hours\r\nDTSTART:20261203T150000Z\r\nDTEND:20261203T160000Z\r\nRRULE:FREQ=WEEKLY;COUNT=10" )
		);

		$this->assertCount( 1, $result->events );
		$this->assertSame( '2026-12-03 15:00:00', $result->events[0]->starts_at->format( 'Y-m-d H:i:s' ) );
		$this->assertStringContainsString( 'only its first date', $result->errors[0] );
	}

	public function test_duplicate_uids_keep_the_later_entry(): void {
		$result = $this->parser()->parse(
			$this->calendar( "UID:x\r\nSUMMARY:Old\r\nDTSTART:20261203T150000Z", "UID:x\r\nSUMMARY:New\r\nDTSTART:20261203T150000Z" )
		);

		$this->assertCount( 1, $result->events );
		$this->assertSame( 'New', $result->events[0]->title );
		$this->assertStringContainsString( 'duplicate UID', $result->errors[0] );
	}

	/**
	 * @dataProvider unreadable_feeds
	 */
	public function test_unreadable_feed_throws( string $body ): void {
		$this->expectException( InvalidArgumentException::class );

		$this->parser()->parse( $body );
	}

	public static function unreadable_feeds(): array {
		return array(
			'html error page' => array( '<html><body>502 Bad Gateway</body></html>' ),
			'empty'           => array( '' ),
			'vcard not ical'  => array( "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Jane\r\nEND:VCARD\r\n" ),
		);
	}

	public function test_calendar_with_no_events_is_valid(): void {
		$result = $this->parser()->parse( $this->calendar() );

		$this->assertSame( array(), $result->events );
		$this->assertSame( array(), $result->errors );
	}

	private function parser(): IcalParser {
		return new IcalParser( new DateTimeZone( 'America/New_York' ) );
	}

	private function only_event( string $lines ): \CampusHub\Domain\EventData {
		$result = $this->parser()->parse( $this->calendar( $lines ) );

		$this->assertSame( array(), $result->errors );
		$this->assertCount( 1, $result->events );

		return $result->events[0];
	}

	private function calendar( string ...$events ): string {
		$body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//CampusHub//Test//EN\r\n";

		foreach ( $events as $lines ) {
			$body .= "BEGIN:VEVENT\r\n" . $lines . "\r\nEND:VEVENT\r\n";
		}

		return $body . "END:VCALENDAR\r\n";
	}
}
