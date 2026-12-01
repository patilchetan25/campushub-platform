<?php
/**
 * Writes imported events as WordPress posts.
 *
 * @package CampusHub
 */

namespace CampusHub\Import;

use CampusHub\Admin\EventMetaBox;
use CampusHub\Contracts\EventStore;
use CampusHub\Domain\EventData;
use CampusHub\PostTypes\EventPostType;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages are plain text for logs and import reports; they are escaped where they are displayed.

/**
 * Feed data is untrusted: titles are sanitized, HTML is filtered and URLs are cleaned before saving.
 */
final class WpEventStore implements EventStore {

	/**
	 * Create a published event.
	 *
	 * @param EventData $event     Event from the feed.
	 * @param string    $source_id Feed source it came from.
	 * @throws RuntimeException When WordPress refuses the post.
	 */
	public function create( EventData $event, string $source_id ): int {
		// meta_input is saved before the save_post hooks run, so the projector sees the dates straight away.
		$id = wp_insert_post(
			array(
				'post_type'    => EventPostType::SLUG,
				'post_status'  => 'publish',
				'post_title'   => sanitize_text_field( $event->title ),
				'post_content' => wp_kses_post( $event->description ),
				'meta_input'   => $this->meta( $event ) + array( EventPostType::META_SOURCE => $source_id ),
			),
			true
		);

		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( 'Could not create event: ' . $id->get_error_message() );
		}

		return (int) $id;
	}

	/**
	 * Overwrite an event with fresh feed data, and un-cancel it.
	 *
	 * The post status is left as it is, so an event an editor unpublished stays unpublished.
	 *
	 * @param int       $event_id Event ID.
	 * @param EventData $event    Event from the feed.
	 * @throws RuntimeException When WordPress refuses the update.
	 */
	public function update( int $event_id, EventData $event ): void {
		// meta_input can't delete keys, so clear capacity first; otherwise the projector would see the old value.
		if ( null === $event->capacity ) {
			delete_post_meta( $event_id, EventMetaBox::META_CAPACITY );
		}

		$this->update_post(
			array(
				'ID'           => $event_id,
				'post_title'   => sanitize_text_field( $event->title ),
				'post_content' => wp_kses_post( $event->description ),
				'meta_input'   => $this->meta( $event ),
			)
		);
	}

	/**
	 * Mark an event as cancelled (its RSVPs are kept).
	 *
	 * @param int $event_id Event ID.
	 * @throws RuntimeException When WordPress refuses the update.
	 */
	public function cancel( int $event_id ): void {
		// Going through wp_update_post (not just update_post_meta) fires save_post, so the projector updates the status.
		$this->update_post(
			array(
				'ID'         => $event_id,
				'meta_input' => array( EventPostType::META_CANCELLED => '1' ),
			)
		);
	}

	/**
	 * Current state of events, in one query. IDs whose post no longer exists are left out.
	 *
	 * @param int[] $event_ids Event IDs.
	 * @return array<int, array{status: string, starts_at: DateTimeImmutable|null, cancelled: bool}>
	 */
	public function states( array $event_ids ): array {
		if ( array() === $event_ids ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'              => EventPostType::SLUG,
				'post__in'               => array_map( 'intval', $event_ids ),
				'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
				'numberposts'            => -1,
				'orderby'                => 'none',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);

		$states = array();

		foreach ( $posts as $post ) {
			$starts = (string) get_post_meta( $post->ID, EventMetaBox::META_STARTS_AT, true );

			$states[ $post->ID ] = array(
				'status'    => $post->post_status,
				'starts_at' => '' === $starts ? null : new DateTimeImmutable( $starts, new DateTimeZone( 'UTC' ) ),
				'cancelled' => '1' === (string) get_post_meta( $post->ID, EventPostType::META_CANCELLED, true ),
			);
		}

		return $states;
	}

	/**
	 * Meta values for an event. Times are stored as UTC strings, like the Event Details meta box.
	 *
	 * @param EventData $event Event.
	 * @return array<string, string|int>
	 */
	private function meta( EventData $event ): array {
		$meta = array(
			EventMetaBox::META_STARTS_AT  => $event->starts_at->format( 'Y-m-d H:i:s' ),
			EventMetaBox::META_ENDS_AT    => $event->ends_at->format( 'Y-m-d H:i:s' ),
			EventPostType::META_ALL_DAY   => $event->all_day ? '1' : '0',
			EventPostType::META_URL       => null === $event->url ? '' : esc_url_raw( $event->url ),
			EventPostType::META_CANCELLED => '0',
		);

		if ( null !== $event->capacity ) {
			$meta[ EventMetaBox::META_CAPACITY ] = $event->capacity;
		}

		return $meta;
	}

	/**
	 * Wrapper that turns a WP_Error into an exception.
	 *
	 * @param array $args wp_update_post() arguments.
	 * @throws RuntimeException When WordPress refuses the update.
	 */
	private function update_post( array $args ): void {
		$result = wp_update_post( $args, true );

		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( sprintf( 'Could not update event %d: %s', $args['ID'], $result->get_error_message() ) );
		}
	}
}
