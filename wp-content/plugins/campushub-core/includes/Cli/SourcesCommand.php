<?php
/**
 * WP-CLI: wp campushub sources
 *
 * @package CampusHub
 */

namespace CampusHub\Cli;

use CampusHub\Import\FeedSource;
use CampusHub\Import\FeedSourceRegistry;
use InvalidArgumentException;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the feeds the importer reads.
 */
final class SourcesCommand {

	/**
	 * Constructor.
	 *
	 * @param FeedSourceRegistry $registry Configured sources.
	 */
	public function __construct( private FeedSourceRegistry $registry ) {}

	/**
	 * List configured feed sources.
	 *
	 * @subcommand list
	 */
	public function list_(): void {
		$rows = array_map(
			static fn( FeedSource $source ) => array(
				'id'     => $source->id,
				'format' => $source->format,
				'url'    => $source->url,
			),
			$this->registry->all()
		);

		if ( array() === $rows ) {
			WP_CLI::line( 'No feed sources configured.' );
			return;
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'format', 'url' ) );
	}

	/**
	 * Add a feed source, or replace one with the same ID.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Short ID, lowercase letters, digits and dashes (e.g. main-calendar).
	 *
	 * <url>
	 * : Feed URL (http or https).
	 *
	 * [--format=<format>]
	 * : Feed format.
	 * ---
	 * default: ical
	 * options:
	 *   - ical
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp campushub sources add main-calendar https://calendar.example.edu/events.ics
	 *
	 * @param string[]             $args       [ id, url ].
	 * @param array<string, mixed> $assoc_args Flags.
	 */
	public function add( array $args, array $assoc_args ): void {
		try {
			$source = new FeedSource( (string) $args[0], (string) $args[1], (string) ( $assoc_args['format'] ?? 'ical' ) );
		} catch ( InvalidArgumentException $error ) {
			WP_CLI::error( $error->getMessage() );
			return;
		}

		$this->registry->save( $source );
		WP_CLI::success( sprintf( 'Saved feed source "%s".', $source->id ) );
	}

	/**
	 * Remove a feed source. Events already imported from it are kept.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Source ID.
	 *
	 * @param string[] $args [ id ].
	 */
	public function remove( array $args ): void {
		if ( ! $this->registry->remove( (string) $args[0] ) ) {
			WP_CLI::error( sprintf( 'No feed source "%s".', Output::clean( (string) $args[0] ) ) );
			return;
		}

		WP_CLI::success( sprintf( 'Removed feed source "%s". Its events were kept.', $args[0] ) );
	}
}
