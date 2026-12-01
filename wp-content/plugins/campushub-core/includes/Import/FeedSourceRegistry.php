<?php
/**
 * The list of feeds to import, stored in an option.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and changes the configured feed sources.
 */
final class FeedSourceRegistry {

	public const OPTION = 'campushub_feed_sources';

	/**
	 * Every valid configured source. Broken entries are skipped instead of breaking every import.
	 *
	 * @return FeedSource[]
	 */
	public function all(): array {
		$sources = array();

		foreach ( $this->raw() as $entry ) {
			try {
				$sources[] = new FeedSource( (string) ( $entry['id'] ?? '' ), (string) ( $entry['url'] ?? '' ), (string) ( $entry['format'] ?? '' ) );
			} catch ( InvalidArgumentException $error ) {
				continue;
			}
		}

		return $sources;
	}

	/**
	 * Add a source, or replace the one with the same ID.
	 *
	 * @param FeedSource $source Source to save.
	 */
	public function save( FeedSource $source ): void {
		$entries                = $this->raw();
		$entries[ $source->id ] = array(
			'id'     => $source->id,
			'url'    => $source->url,
			'format' => $source->format,
		);

		update_option( self::OPTION, $entries, false );
	}

	/**
	 * Remove a source. Events already imported from it are kept.
	 *
	 * @param string $id Source ID.
	 * @return bool False if there was no such source.
	 */
	public function remove( string $id ): bool {
		$entries = $this->raw();

		if ( ! isset( $entries[ $id ] ) ) {
			return false;
		}

		unset( $entries[ $id ] );
		update_option( self::OPTION, $entries, false );

		return true;
	}

	/**
	 * Stored entries keyed by ID.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function raw(): array {
		$entries = get_option( self::OPTION, array() );

		return is_array( $entries ) ? array_filter( $entries, 'is_array' ) : array();
	}
}
