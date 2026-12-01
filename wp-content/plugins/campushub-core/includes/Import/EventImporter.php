<?php
/**
 * Runs a feed import: fetch → parse → plan → write.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use CampusHub\Contracts\EventStore;
use CampusHub\Contracts\FeedItemStore;
use CampusHub\Contracts\FeedParser;
use CampusHub\Contracts\Importer;
use CampusHub\Import\Parser\IcalParser;
use CampusHub\Import\Parser\JsonParser;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates one import. Every step that can fail leaves existing events untouched.
 */
final class EventImporter implements Importer {

	/**
	 * Option holding ETag / Last-Modified per source, for conditional requests.
	 */
	public const STATE_OPTION = 'campushub_feed_state';

	/**
	 * Returns the current time. Injectable so tests can control the clock.
	 *
	 * @var Closure(): DateTimeImmutable
	 */
	private Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param FeedFetcher   $fetcher       Downloads feeds.
	 * @param FeedItemStore $items         Remembers which feed item became which event.
	 * @param EventStore    $events        Writes event posts.
	 * @param ImportPlanner $planner       Decides what to change.
	 * @param DateTimeZone  $site_timezone For iCal "floating" times.
	 * @param Closure|null  $clock         Returns the current time; defaults to now (UTC).
	 */
	public function __construct(
		private FeedFetcher $fetcher,
		private FeedItemStore $items,
		private EventStore $events,
		private ImportPlanner $planner,
		private DateTimeZone $site_timezone,
		?Closure $clock = null
	) {
		$this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Download and import a feed.
	 *
	 * @param FeedSource $source  Feed to import.
	 * @param bool       $dry_run Report what would change without writing anything.
	 * @param bool       $force   Skip the mass-cancel safety brake.
	 */
	public function run( FeedSource $source, bool $dry_run = false, bool $force = false ): ImportReport {
		$all_state = get_option( self::STATE_OPTION, array() );
		$state     = is_array( $all_state ) && isset( $all_state[ $source->id ] ) ? $all_state[ $source->id ] : array();

		try {
			$fetched = $this->fetcher->fetch( $source->url, $state['etag'] ?? null, $state['last_modified'] ?? null );
		} catch ( FeedFetchException $error ) {
			return new ImportReport( $source->id, ImportReport::FAILED, $dry_run, messages: array( $error->getMessage() ) );
		}

		if ( $fetched->not_modified ) {
			return new ImportReport( $source->id, ImportReport::NOT_MODIFIED, $dry_run );
		}

		$report = $this->import_body( $source, $fetched->body, $dry_run, $force );

		// Only remember the ETag after a real, successful import. If a dry run or a refused run stored it,
		// the next run would get "304 Not Modified" and never apply those changes.
		if ( ! $dry_run && ImportReport::IMPORTED === $report->status ) {
			$all_state                = is_array( $all_state ) ? $all_state : array();
			$all_state[ $source->id ] = array(
				'etag'          => $fetched->etag,
				'last_modified' => $fetched->last_modified,
			);
			update_option( self::STATE_OPTION, $all_state, false );
		}

		return $report;
	}

	/**
	 * Import an already-downloaded feed body.
	 *
	 * @param FeedSource $source  Feed it came from.
	 * @param string     $body    Raw feed contents.
	 * @param bool       $dry_run Report what would change without writing anything.
	 * @param bool       $force   Skip the mass-cancel safety brake.
	 */
	public function import_body( FeedSource $source, string $body, bool $dry_run = false, bool $force = false ): ImportReport {
		try {
			$parsed = $this->parser_for( $source )->parse( $body );
		} catch ( InvalidArgumentException $error ) {
			return new ImportReport( $source->id, ImportReport::FAILED, $dry_run, messages: array( $error->getMessage() ) );
		}

		$messages = $parsed->errors;
		$now      = ( $this->clock )();

		[ $existing, $stale, $trashed ] = $this->existing_items( $source->id );

		// An editor trashed these on purpose: don't update, recreate or cancel them.
		$events = array_values( array_filter( $parsed->events, static fn( $event ) => ! isset( $trashed[ $event->uid ] ) ) );

		$plan = $this->planner->plan( $events, $existing, $now, $force );

		if ( $plan->is_aborted() ) {
			return new ImportReport( $source->id, ImportReport::ABORTED, $dry_run, messages: array_merge( $messages, array( (string) $plan->aborted ) ) );
		}

		$counts = array(
			'created'   => count( $plan->create ),
			'updated'   => count( $plan->update ),
			'cancelled' => count( $plan->cancel ),
		);

		if ( ! $dry_run ) {
			$counts = $this->apply( $source->id, $plan, $stale, $now, $messages );
		}

		return new ImportReport(
			$source->id,
			ImportReport::IMPORTED,
			$dry_run,
			created: $counts['created'],
			updated: $counts['updated'],
			unchanged: count( $plan->unchanged ),
			cancelled: $counts['cancelled'],
			kept_past: count( $plan->kept_past ),
			skipped: count( $trashed ),
			messages: $messages
		);
	}

	/**
	 * Write the plan. One failing event is reported and skipped; the rest still import.
	 *
	 * @param string            $source_id Feed source.
	 * @param ImportPlan        $plan      Plan to apply.
	 * @param array<string,int> $stale     UID => event ID of feed items whose post was deleted.
	 * @param DateTimeImmutable $now       Current time.
	 * @param string[]          $messages  Collected messages (appended to).
	 * @return array{created: int, updated: int, cancelled: int} What actually succeeded.
	 */
	private function apply( string $source_id, ImportPlan $plan, array $stale, DateTimeImmutable $now, array &$messages ): array {
		$done      = array(
			'created'   => 0,
			'updated'   => 0,
			'cancelled' => 0,
		);
		$timestamp = $now->format( 'Y-m-d H:i:s' );

		foreach ( $plan->create as $event ) {
			try {
				if ( isset( $stale[ $event->uid ] ) ) {
					$this->items->delete_for_event( $stale[ $event->uid ] );
				}

				$event_id = $this->events->create( $event, $source_id );

				// Remember the mapping only after the post exists, so a failed create is simply retried next run.
				$this->items->save( $source_id, $event->uid, $event_id, $event->hash(), $timestamp );
				++$done['created'];
			} catch ( RuntimeException $error ) {
				$messages[] = sprintf( 'Could not create "%s": %s', $event->uid, $error->getMessage() );
			}
		}

		foreach ( $plan->update as $change ) {
			try {
				$this->events->update( $change['event_id'], $change['event'] );
				$this->items->save( $source_id, $change['event']->uid, $change['event_id'], $change['event']->hash(), $timestamp );
				++$done['updated'];
			} catch ( RuntimeException $error ) {
				$messages[] = sprintf( 'Could not update "%s": %s', $change['event']->uid, $error->getMessage() );
			}
		}

		foreach ( $plan->cancel as $event_id ) {
			try {
				$this->events->cancel( $event_id );
				++$done['cancelled'];
			} catch ( RuntimeException $error ) {
				$messages[] = sprintf( 'Could not cancel event %d: %s', $event_id, $error->getMessage() );
			}
		}

		return $done;
	}

	/**
	 * Earlier imports from this source, split by what happened to their posts since.
	 *
	 * @param string $source_id Feed source.
	 * @return array{0: array<string, ImportedItem>, 1: array<string, int>, 2: array<string, true>}
	 *         [ still existing (keyed by UID), deleted posts (UID => old event ID), trashed posts (UID => true) ].
	 */
	private function existing_items( string $source_id ): array {
		$items  = $this->items->all_for_source( $source_id );
		$states = $this->events->states( array_column( $items, 'event_id' ) );

		$existing = array();
		$stale    = array();
		$trashed  = array();

		foreach ( $items as $uid => $item ) {
			$state = $states[ $item['event_id'] ] ?? null;

			if ( null === $state ) {
				// The post was permanently deleted: treat the feed item as new so it's recreated.
				$stale[ $uid ] = $item['event_id'];
				continue;
			}

			if ( 'trash' === $state['status'] ) {
				$trashed[ $uid ] = true;
				continue;
			}

			$existing[ $uid ] = new ImportedItem(
				$item['event_id'],
				$item['content_hash'],
				// No start date stored: treat as past, so the importer never cancels something it can't place in time.
				$state['starts_at'] ?? new DateTimeImmutable( '@0' ),
				$state['cancelled']
			);
		}//end foreach

		return array( $existing, $stale, $trashed );
	}

	/**
	 * Parser for the source's format (strategy pattern).
	 *
	 * @param FeedSource $source Feed source.
	 */
	private function parser_for( FeedSource $source ): FeedParser {
		return 'ical' === $source->format ? new IcalParser( $this->site_timezone ) : new JsonParser();
	}
}
