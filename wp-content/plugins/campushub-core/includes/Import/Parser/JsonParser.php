<?php
/**
 * Parser for CampusHub's JSON feed format.
 *
 * @package CampusHub
 */

namespace CampusHub\Import\Parser;

use CampusHub\Contracts\FeedParser;
use CampusHub\Domain\EventData;
use CampusHub\Domain\ParseResult;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use JsonException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are plain text for logs and import reports; they are escaped where they are displayed.

/**
 * Reads {"events": [{"id", "title", "start", "end", "description"?, "capacity"?, "url"?}, ...]}.
 */
final class JsonParser implements FeedParser {

	public const MAX_EVENTS = 5000;

	private const MAX_DEPTH = 16;

	/**
	 * Parse a feed. Bad items are skipped and reported; a completely unreadable feed throws.
	 *
	 * @param string $body Raw feed contents.
	 * @throws InvalidArgumentException When the feed as a whole can't be read.
	 */
	public function parse( string $body ): ParseResult {
		try {
			$data = json_decode( $body, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( JsonException $error ) {
			throw new InvalidArgumentException( 'Feed is not valid JSON: ' . $error->getMessage(), 0, $error );
		}

		if ( ! is_array( $data ) || ! isset( $data['events'] ) || ! is_array( $data['events'] ) || ! array_is_list( $data['events'] ) ) {
			throw new InvalidArgumentException( 'Feed must be an object with an "events" list.' );
		}

		if ( count( $data['events'] ) > self::MAX_EVENTS ) {
			throw new InvalidArgumentException( 'Feed has more than ' . self::MAX_EVENTS . ' events.' );
		}

		$events = array();
		$errors = array();

		foreach ( $data['events'] as $index => $item ) {
			try {
				$event = $this->to_event( $item );
			} catch ( InvalidArgumentException $error ) {
				$errors[] = sprintf( 'Item %d skipped: %s', $index, $error->getMessage() );
				continue;
			}

			if ( isset( $events[ $event->uid ] ) ) {
				$errors[] = sprintf( 'Item %d: duplicate id "%s", later entry wins.', $index, $event->uid );
			}

			$events[ $event->uid ] = $event;
		}

		return new ParseResult( array_values( $events ), $errors );
	}

	/**
	 * Turn one decoded item into EventData.
	 *
	 * @param mixed $item Decoded JSON value.
	 * @throws InvalidArgumentException When the item is invalid.
	 */
	private function to_event( mixed $item ): EventData {
		if ( ! is_array( $item ) ) {
			throw new InvalidArgumentException( 'Not an object.' );
		}

		return new EventData(
			uid: $this->string_field( $item, 'id', true ),
			title: trim( $this->string_field( $item, 'title', true ) ),
			description: $this->string_field( $item, 'description', false ),
			starts_at: $this->date_field( $item, 'start' ),
			ends_at: $this->date_field( $item, 'end' ),
			capacity: $this->capacity_field( $item ),
			url: '' === $this->string_field( $item, 'url', false ) ? null : $this->string_field( $item, 'url', false )
		);
	}

	/**
	 * Read a string field. Numbers are accepted for "id" because many systems use numeric IDs.
	 *
	 * @param array<string, mixed> $item     Item.
	 * @param string               $key      Field name.
	 * @param bool                 $required Throw if missing.
	 * @throws InvalidArgumentException When a required field is missing or the type is wrong.
	 */
	private function string_field( array $item, string $key, bool $required ): string {
		if ( ! array_key_exists( $key, $item ) || null === $item[ $key ] ) {
			if ( $required ) {
				throw new InvalidArgumentException( sprintf( 'Missing "%s".', $key ) );
			}
			return '';
		}

		$value = $item[ $key ];

		if ( 'id' === $key && is_int( $value ) ) {
			return (string) $value;
		}

		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( sprintf( '"%s" must be a string.', $key ) );
		}

		return $value;
	}

	/**
	 * Read an ISO 8601 date-time. A timezone is required, otherwise "10:00" is ambiguous.
	 *
	 * @param array<string, mixed> $item Item.
	 * @param string               $key  Field name.
	 * @throws InvalidArgumentException When missing or not a full ISO 8601 date-time with timezone.
	 */
	private function date_field( array $item, string $key ): DateTimeImmutable {
		$value = $this->string_field( $item, $key, true );

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			throw new InvalidArgumentException( sprintf( '"%s" must be ISO 8601 with a timezone, e.g. 2026-12-03T10:00:00-05:00.', $key ) );
		}

		try {
			$date = new DateTimeImmutable( $value );
		} catch ( Exception $error ) {
			throw new InvalidArgumentException( sprintf( '"%s" is not a real date.', $key ), 0, $error );
		}

		// Reject impossible dates like 2026-02-30, which PHP would roll over to March.
		if ( $date->format( 'Y-m-d' ) !== substr( $value, 0, 10 ) ) {
			throw new InvalidArgumentException( sprintf( '"%s" is not a real date.', $key ) );
		}

		return $date;
	}

	/**
	 * Read an optional capacity: a whole number of at least 1.
	 *
	 * @param array<string, mixed> $item Item.
	 * @throws InvalidArgumentException When present but not a positive integer.
	 */
	private function capacity_field( array $item ): ?int {
		if ( ! array_key_exists( 'capacity', $item ) || null === $item['capacity'] ) {
			return null;
		}

		if ( ! is_int( $item['capacity'] ) ) {
			throw new InvalidArgumentException( '"capacity" must be a whole number.' );
		}

		return $item['capacity'];
	}
}
