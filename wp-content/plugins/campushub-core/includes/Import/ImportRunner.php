<?php
/**
 * Imports every configured feed, one run at a time.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use CampusHub\Contracts\Importer;
use CampusHub\Contracts\Lock;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Entry point for WP-Cron and WP-CLI.
 */
final class ImportRunner {

	/**
	 * Constructor.
	 *
	 * @param Importer           $importer Imports one source.
	 * @param FeedSourceRegistry $sources  Configured sources.
	 * @param Lock               $lock     Prevents overlapping runs.
	 */
	public function __construct(
		private Importer $importer,
		private FeedSourceRegistry $sources,
		private Lock $lock
	) {}

	/**
	 * Import all sources (or one).
	 *
	 * @param bool        $dry_run Report what would change without writing anything.
	 * @param bool        $force   Skip the mass-cancel safety brake.
	 * @param string|null $only    Import just this source ID.
	 * @return ImportReport[] One report per source.
	 */
	public function run_all( bool $dry_run = false, bool $force = false, ?string $only = null ): array {
		// Two overlapping imports could both create the same new event before either saves its feed item.
		if ( ! $this->lock->acquire() ) {
			return array( new ImportReport( $only ?? 'all', ImportReport::LOCKED, $dry_run, messages: array( 'Another import is already running; try again later.' ) ) );
		}

		try {
			$reports = array();

			foreach ( $this->sources->all() as $source ) {
				if ( null !== $only && $source->id !== $only ) {
					continue;
				}

				try {
					$reports[] = $this->importer->run( $source, $dry_run, $force );
				} catch ( Throwable $error ) {
					// One broken source must not stop the others.
					$reports[] = new ImportReport( $source->id, ImportReport::FAILED, $dry_run, messages: array( 'Unexpected error: ' . $error->getMessage() ) );
				}
			}

			if ( null !== $only && array() === $reports ) {
				$reports[] = new ImportReport( $only, ImportReport::FAILED, $dry_run, messages: array( 'No feed source with this ID.' ) );
			}

			return $reports;
		} finally {
			// Released even if something above throws.
			$this->lock->release();
		}//end try
	}
}
