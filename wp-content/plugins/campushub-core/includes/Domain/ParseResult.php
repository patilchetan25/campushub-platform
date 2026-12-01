<?php
/**
 * What a parser found in a feed.
 *
 * @package CampusHub
 */

namespace CampusHub\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Valid events plus a description of every item that was skipped.
 */
final readonly class ParseResult {

	/**
	 * Constructor.
	 *
	 * @param EventData[] $events Valid events, one per uid.
	 * @param string[]    $errors Human-readable reasons items were skipped.
	 */
	public function __construct(
		public array $events,
		public array $errors = array()
	) {}
}
