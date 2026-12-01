<?php
/**
 * One event read from an external feed, validated and normalized.
 *
 * @package CampusHub
 */

namespace CampusHub\Domain;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable, always-valid event data. If an instance exists, its fields can be trusted.
 */
final readonly class EventData {

	public const MAX_TITLE_LENGTH = 255;

	/**
	 * Start time in UTC.
	 *
	 * @var DateTimeImmutable
	 */
	public DateTimeImmutable $starts_at;

	/**
	 * End time in UTC.
	 *
	 * @var DateTimeImmutable
	 */
	public DateTimeImmutable $ends_at;

	/**
	 * Constructor. Throws instead of creating an invalid event.
	 *
	 * @param string            $uid         Stable ID from the feed; used to recognize the event next time.
	 * @param string            $title       Event title.
	 * @param string            $description Description (may contain HTML; sanitized on import).
	 * @param DateTimeImmutable $starts_at   Start, any timezone.
	 * @param DateTimeImmutable $ends_at     End, any timezone.
	 * @param int|null          $capacity    Seats, or null for unlimited.
	 * @param string|null       $url         Link to more information (http or https only).
	 * @param bool              $all_day     True for date-only events (no time of day).
	 * @throws InvalidArgumentException When a field is invalid.
	 */
	public function __construct(
		public string $uid,
		public string $title,
		public string $description,
		DateTimeImmutable $starts_at,
		DateTimeImmutable $ends_at,
		public ?int $capacity = null,
		public ?string $url = null,
		public bool $all_day = false
	) {
		if ( '' === trim( $uid ) ) {
			throw new InvalidArgumentException( 'Missing id.' );
		}

		if ( '' === trim( $title ) ) {
			throw new InvalidArgumentException( 'Missing title.' );
		}

		if ( mb_strlen( $title ) > self::MAX_TITLE_LENGTH ) {
			throw new InvalidArgumentException( 'Title is longer than 255 characters.' );
		}

		if ( $ends_at < $starts_at ) {
			throw new InvalidArgumentException( 'End is before start.' );
		}

		if ( null !== $capacity && $capacity < 1 ) {
			throw new InvalidArgumentException( 'Capacity must be at least 1.' );
		}

		if ( null !== $url && ! self::is_web_url( $url ) ) {
			throw new InvalidArgumentException( 'URL must start with http:// or https://.' );
		}

		$utc             = new DateTimeZone( 'UTC' );
		$this->starts_at = $starts_at->setTimezone( $utc );
		$this->ends_at   = $ends_at->setTimezone( $utc );
	}

	/**
	 * Fingerprint of the content. If it hasn't changed since last import, the event can be skipped.
	 */
	public function hash(): string {
		return hash(
			'sha256',
			(string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP class, no WordPress dependency.
				array(
					$this->title,
					$this->description,
					$this->starts_at->format( 'c' ),
					$this->ends_at->format( 'c' ),
					$this->capacity,
					$this->url,
					$this->all_day,
				)
			)
		);
	}

	/**
	 * Only http(s) links: blocks javascript:, data:, file: and similar.
	 *
	 * @param string $url Candidate URL.
	 */
	private static function is_web_url( string $url ): bool {
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure PHP class, no WordPress dependency.

		return false !== filter_var( $url, FILTER_VALIDATE_URL ) && in_array( $scheme, array( 'http', 'https' ), true );
	}
}
