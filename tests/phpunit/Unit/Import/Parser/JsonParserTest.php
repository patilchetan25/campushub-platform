<?php
/**
 * Tests for the JsonParser class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import\Parser;

use CampusHub\Import\Parser\JsonParser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class JsonParserTest extends TestCase {

	public function test_parses_a_valid_event_and_converts_times_to_utc(): void {
		$result = ( new JsonParser() )->parse(
			$this->feed(
				$this->item(
					array(
						'description' => '<p>Bring your resume.</p>',
						'capacity'    => 300,
						'url'         => 'https://example.edu/fair',
					)
				)
			)
		);

		$this->assertSame( array(), $result->errors );
		$this->assertCount( 1, $result->events );

		$event = $result->events[0];
		$this->assertSame( 'evt-1', $event->uid );
		$this->assertSame( 'Winter Career Fair', $event->title );
		$this->assertSame( '2026-12-03 15:00:00', $event->starts_at->format( 'Y-m-d H:i:s' ), '10:00 New York = 15:00 UTC' );
		$this->assertSame( 'UTC', $event->starts_at->getTimezone()->getName() );
		$this->assertSame( 300, $event->capacity );
		$this->assertSame( 'https://example.edu/fair', $event->url );
	}

	public function test_numeric_ids_are_accepted(): void {
		$result = ( new JsonParser() )->parse( $this->feed( $this->item( array( 'id' => 42 ) ) ) );

		$this->assertSame( '42', $result->events[0]->uid );
	}

	public function test_optional_fields_default_to_empty(): void {
		$event = ( new JsonParser() )->parse( $this->feed( $this->item() ) )->events[0];

		$this->assertSame( '', $event->description );
		$this->assertNull( $event->capacity );
		$this->assertNull( $event->url );
	}

	/**
	 * @dataProvider invalid_items
	 */
	public function test_invalid_items_are_skipped_and_reported( array $overrides, string $expected_error ): void {
		$result = ( new JsonParser() )->parse(
			$this->feed( $this->item( $overrides ), $this->item( array( 'id' => 'good' ) ) )
		);

		$this->assertCount( 1, $result->events, 'The valid item is still imported.' );
		$this->assertSame( 'good', $result->events[0]->uid );
		$this->assertCount( 1, $result->errors );
		$this->assertStringContainsString( $expected_error, $result->errors[0] );
	}

	public static function invalid_items(): array {
		return array(
			'missing id'            => array( array( 'id' => null ), 'Missing "id"' ),
			'blank title'           => array( array( 'title' => '   ' ), 'Missing title' ),
			'title too long'        => array( array( 'title' => str_repeat( 'a', 256 ) ), 'longer than 255' ),
			'no timezone'           => array( array( 'start' => '2026-12-03T10:00:00' ), 'with a timezone' ),
			'date only'             => array( array( 'start' => '2026-12-03' ), 'with a timezone' ),
			'impossible date'       => array( array( 'start' => '2026-02-30T10:00:00Z' ), 'not a real date' ),
			'end before start'      => array( array( 'end' => '2026-12-03T09:00:00-05:00' ), 'End is before start' ),
			'capacity zero'         => array( array( 'capacity' => 0 ), 'at least 1' ),
			'capacity as text'      => array( array( 'capacity' => '100' ), 'whole number' ),
			'javascript url'        => array( array( 'url' => 'javascript:alert(1)' ), 'http:// or https://' ),
			'title is not a string' => array( array( 'title' => array( 'x' ) ), 'must be a string' ),
		);
	}

	public function test_non_object_item_is_skipped(): void {
		$result = ( new JsonParser() )->parse( '{"events": ["oops", ' . json_encode( $this->item() ) . ']}' );

		$this->assertCount( 1, $result->events );
		$this->assertStringContainsString( 'Not an object', $result->errors[0] );
	}

	public function test_duplicate_ids_keep_the_later_entry(): void {
		$result = ( new JsonParser() )->parse(
			$this->feed( $this->item( array( 'title' => 'Old title' ) ), $this->item( array( 'title' => 'New title' ) ) )
		);

		$this->assertCount( 1, $result->events );
		$this->assertSame( 'New title', $result->events[0]->title );
		$this->assertStringContainsString( 'duplicate id', $result->errors[0] );
	}

	/**
	 * @dataProvider unreadable_feeds
	 */
	public function test_unreadable_feed_throws( string $body ): void {
		$this->expectException( InvalidArgumentException::class );

		( new JsonParser() )->parse( $body );
	}

	public static function unreadable_feeds(): array {
		return array(
			'not json'          => array( '<html>Server error</html>' ),
			'empty body'        => array( '' ),
			'no events key'     => array( '{"items": []}' ),
			'events not a list' => array( '{"events": {"a": 1}}' ),
			'too deeply nested' => array( '{"events": [' . str_repeat( '[', 20 ) . str_repeat( ']', 20 ) . ']}' ),
		);
	}

	public function test_feed_over_the_size_limit_throws(): void {
		$this->expectException( InvalidArgumentException::class );

		( new JsonParser() )->parse( json_encode( array( 'events' => array_fill( 0, JsonParser::MAX_EVENTS + 1, array() ) ) ) );
	}

	public function test_empty_events_list_is_valid(): void {
		$result = ( new JsonParser() )->parse( '{"events": []}' );

		$this->assertSame( array(), $result->events );
		$this->assertSame( array(), $result->errors );
	}

	public function test_hash_changes_only_when_content_changes(): void {
		$parser = new JsonParser();
		$a      = $parser->parse( $this->feed( $this->item() ) )->events[0];
		$same   = $parser->parse( $this->feed( $this->item() ) )->events[0];
		$moved  = $parser->parse( $this->feed( $this->item( array( 'start' => '2026-12-03T11:00:00-05:00' ) ) ) )->events[0];

		$this->assertSame( $a->hash(), $same->hash() );
		$this->assertNotSame( $a->hash(), $moved->hash() );
	}

	private function item( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'    => 'evt-1',
				'title' => 'Winter Career Fair',
				'start' => '2026-12-03T10:00:00-05:00',
				'end'   => '2026-12-03T14:00:00-05:00',
			),
			$overrides
		);
	}

	private function feed( array ...$items ): string {
		return (string) json_encode( array( 'events' => $items ) );
	}
}
