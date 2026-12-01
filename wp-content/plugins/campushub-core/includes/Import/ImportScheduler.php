<?php
/**
 * Runs the importer every hour through WP-Cron.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use CampusHub\Contracts\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules the hourly import and logs runs that need attention.
 */
final class ImportScheduler implements Hookable {

	/**
	 * WP-Cron hook. Run it by hand with: wp cron event run campushub_import_events
	 */
	public const HOOK = 'campushub_import_events';

	/**
	 * Constructor.
	 *
	 * @param ImportRunner $runner Imports every configured feed.
	 */
	public function __construct( private ImportRunner $runner ) {}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Schedule the hourly run if it isn't scheduled yet.
	 *
	 * Checked on every load (cheap: the cron list is already in memory), so a deploy or a
	 * cleared cron table can't silently stop imports.
	 */
	public function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time(), 'hourly', self::HOOK );
		}
	}

	/**
	 * Remove the schedule (on plugin deactivation).
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Cron callback: import all feeds and log anything that needs attention.
	 */
	public function run(): void {
		foreach ( $this->runner->run_all() as $report ) {
			if ( in_array( $report->status, array( ImportReport::FAILED, ImportReport::ABORTED ), true ) ) {
				// Feed text can contain newlines; flatten it so one report can't forge extra log lines.
				$details = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', implode( ' | ', $report->messages ) );

				error_log( sprintf( 'CampusHub import "%s" %s: %s', $report->source_id, $report->status, $details ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Operational log for failed imports.
			}
		}
	}
}
