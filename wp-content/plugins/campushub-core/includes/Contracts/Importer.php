<?php
/**
 * Contract for importing one feed source.
 *
 * @package CampusHub
 */

namespace CampusHub\Contracts;

use CampusHub\Import\FeedSource;
use CampusHub\Import\ImportReport;

defined( 'ABSPATH' ) || exit;

/**
 * Imports a single feed.
 */
interface Importer {

	/**
	 * Download and import a feed.
	 *
	 * @param FeedSource $source  Feed to import.
	 * @param bool       $dry_run Report what would change without writing anything.
	 * @param bool       $force   Skip the mass-cancel safety brake.
	 */
	public function run( FeedSource $source, bool $dry_run = false, bool $force = false ): ImportReport;
}
