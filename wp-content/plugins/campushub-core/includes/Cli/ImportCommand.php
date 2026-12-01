<?php
/**
 * WP-CLI: wp campushub import
 *
 * @package CampusHub
 */

namespace CampusHub\Cli;

use CampusHub\Import\ImportReport;
use CampusHub\Import\ImportRunner;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Imports events from the configured feeds.
 */
final class ImportCommand {

	/**
	 * Constructor.
	 *
	 * @param ImportRunner $runner Imports every configured feed.
	 */
	public function __construct( private ImportRunner $runner ) {}

	/**
	 * Import events from the configured feeds.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<id>]
	 * : Only import this feed source.
	 *
	 * [--dry-run]
	 * : Show what would change without writing anything.
	 *
	 * [--force]
	 * : Skip the safety brake that refuses large numbers of cancellations.
	 *
	 * ## EXAMPLES
	 *
	 *     wp campushub import --dry-run
	 *     wp campushub import --source=main-calendar
	 *
	 * @param string[]             $args       Positional arguments (none).
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$reports = $this->runner->run_all(
			(bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ),
			(bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false ),
			isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : null
		);

		if ( array() === $reports ) {
			WP_CLI::warning( 'No feed sources configured. Add one with: wp campushub sources add <id> <url> --format=ical' );
			return;
		}

		$rows = array();

		foreach ( $reports as $report ) {
			$rows[] = array(
				'source'    => $report->source_id,
				'status'    => $report->status . ( $report->dry_run ? ' (dry run)' : '' ),
				'created'   => $report->created,
				'updated'   => $report->updated,
				'unchanged' => $report->unchanged,
				'cancelled' => $report->cancelled,
				'kept_past' => $report->kept_past,
				'skipped'   => $report->skipped,
			);

			foreach ( $report->messages as $message ) {
				WP_CLI::warning( $report->source_id . ': ' . Output::clean( $message ) );
			}
		}

		WP_CLI\Utils\format_items( 'table', $rows, array_keys( $rows[0] ) );

		// A non-zero exit code lets cron jobs and monitoring notice problems.
		$problems = array_filter( $reports, static fn( ImportReport $r ) => in_array( $r->status, array( ImportReport::FAILED, ImportReport::ABORTED, ImportReport::LOCKED ), true ) );

		if ( array() !== $problems ) {
			WP_CLI::error( sprintf( '%d of %d sources did not import.', count( $problems ), count( $reports ) ) );
		}

		WP_CLI::success( 'Import finished.' );
	}
}
