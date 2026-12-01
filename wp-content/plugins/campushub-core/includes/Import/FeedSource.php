<?php
/**
 * A configured feed to import from.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Always-valid feed configuration.
 */
final readonly class FeedSource {

	public const FORMATS = array( 'ical', 'json' );

	/**
	 * Constructor.
	 *
	 * @param string $id     Short stable key, e.g. "main-calendar". Stored with every imported item.
	 * @param string $url    Feed URL (http or https).
	 * @param string $format "ical" or "json".
	 * @throws InvalidArgumentException When a field is invalid.
	 */
	public function __construct(
		public string $id,
		public string $url,
		public string $format
	) {
		if ( 1 !== preg_match( '/^[a-z0-9-]{1,64}$/', $id ) ) {
			throw new InvalidArgumentException( 'Source id must be 1-64 lowercase letters, digits or dashes.' );
		}

		if ( ! in_array( $format, self::FORMATS, true ) ) {
			throw new InvalidArgumentException( 'Format must be "ical" or "json".' );
		}

		if ( ! in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			throw new InvalidArgumentException( 'Feed URL must start with http:// or https://.' );
		}
	}
}
