<?php
/**
 * Contract for turning a feed body into events.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

use CampusHub\Domain\ParseResult;

defined( 'ABSPATH' ) || exit;

/**
 * Parses one feed format (JSON, iCal, ...).
 */
interface FeedParser {

	/**
	 * Parse a feed. Bad items are skipped and reported; a completely unreadable feed throws.
	 *
	 * @param string $body Raw feed contents.
	 * @throws \InvalidArgumentException When the feed as a whole can't be read.
	 */
	public function parse( string $body ): ParseResult;
}
