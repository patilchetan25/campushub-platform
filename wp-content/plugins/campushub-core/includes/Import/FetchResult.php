<?php
/**
 * Result of downloading a feed.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Either a fresh body, or "not modified since last time".
 */
final readonly class FetchResult {

	/**
	 * Constructor.
	 *
	 * @param bool        $not_modified  True when the server answered 304 Not Modified.
	 * @param string      $body          Feed contents ('' when not modified).
	 * @param string|null $etag          ETag to send next time.
	 * @param string|null $last_modified Last-Modified to send next time.
	 */
	public function __construct(
		public bool $not_modified,
		public string $body = '',
		public ?string $etag = null,
		public ?string $last_modified = null
	) {}
}
