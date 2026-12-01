<?php
/**
 * What an import run did (or, in a dry run, would do).
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Summary of one import run, for the CLI, logs and the admin screen.
 */
final readonly class ImportReport {

	public const IMPORTED     = 'imported';
	public const NOT_MODIFIED = 'not_modified';
	public const ABORTED      = 'aborted';
	public const FAILED       = 'failed';
	public const LOCKED       = 'locked';

	/**
	 * Constructor.
	 *
	 * @param string   $source_id Feed source.
	 * @param string   $status    One of the constants above.
	 * @param bool     $dry_run   True if nothing was written.
	 * @param int      $created   Events created.
	 * @param int      $updated   Events updated or restored.
	 * @param int      $unchanged Events skipped because nothing changed.
	 * @param int      $cancelled Upcoming events cancelled.
	 * @param int      $kept_past Past events no longer in the feed, left alone.
	 * @param int      $skipped   Events skipped on purpose (an editor trashed them).
	 * @param string[] $messages  Warnings and errors (plain text; escape when displaying).
	 */
	public function __construct(
		public string $source_id,
		public string $status,
		public bool $dry_run = false,
		public int $created = 0,
		public int $updated = 0,
		public int $unchanged = 0,
		public int $cancelled = 0,
		public int $kept_past = 0,
		public int $skipped = 0,
		public array $messages = array()
	) {}
}
