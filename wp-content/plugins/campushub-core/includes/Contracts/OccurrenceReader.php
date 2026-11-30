<?php
/**
 * Contract for reading occurrence rows.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Read access to the occurrences read model.
 */
interface OccurrenceReader {

	/**
	 * Scheduled occurrences starting in [$from, $to), oldest first.
	 *
	 * @param string $from   UTC 'Y-m-d H:i:s', inclusive.
	 * @param string $to     UTC 'Y-m-d H:i:s', exclusive.
	 * @param int    $limit  Max rows.
	 * @param int    $offset Rows to skip.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_between( string $from, string $to, int $limit, int $offset ): array;

	/**
	 * Number of scheduled occurrences starting in [$from, $to).
	 *
	 * @param string $from UTC 'Y-m-d H:i:s', inclusive.
	 * @param string $to   UTC 'Y-m-d H:i:s', exclusive.
	 */
	public function count_between( string $from, string $to ): int;
}
