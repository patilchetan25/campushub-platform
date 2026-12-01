<?php
/**
 * Keeps the occurrences table in sync with Event posts.
 *
 * @package CampusHub
 */

namespace CampusHub\Database\Projection;

use CampusHub\Admin\EventMetaBox;
use CampusHub\Contracts\Hookable;
use CampusHub\Contracts\OccurrenceStore;
use CampusHub\PostTypes\EventPostType;

defined( 'ABSPATH' ) || exit;

/**
 * Copies published events into the occurrences read model.
 */
final class EventProjector implements Hookable {

	/**
	 * Constructor.
	 *
	 * @param OccurrenceStore $occurrences Occurrences storage.
	 */
	public function __construct( private OccurrenceStore $occurrences ) {}

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		// Priority 20: run after EventMetaBox has saved the meta (priority 10).
		add_action( 'save_post_' . EventPostType::SLUG, array( $this, 'sync' ), 20, 2 );
		add_action( 'before_delete_post', array( $this, 'remove' ) );
	}

	/**
	 * Write the event's row, or remove it if the event shouldn't be listed.
	 *
	 * @param int      $post_id Event ID.
	 * @param \WP_Post $post    Event post.
	 */
	public function sync( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$starts = (string) get_post_meta( $post_id, EventMetaBox::META_STARTS_AT, true );
		$ends   = (string) get_post_meta( $post_id, EventMetaBox::META_ENDS_AT, true );

		// Only published events with dates belong in the public list. Hide (don't delete) the rest,
		// so re-publishing brings back the same row with its RSVPs and seat count.
		if ( 'publish' !== $post->post_status || '' === $starts || '' === $ends ) {
			$this->occurrences->hide_for_event( $post_id );
			return;
		}

		$capacity  = absint( get_post_meta( $post_id, EventMetaBox::META_CAPACITY, true ) );
		$cancelled = '1' === (string) get_post_meta( $post_id, EventPostType::META_CANCELLED, true );

		// Cancelled events keep their row and RSVPs but leave the public list and take no new RSVPs.
		$this->occurrences->save_for_event(
			$post_id,
			array(
				'title'     => $post->post_title,
				'starts_at' => $starts,
				'ends_at'   => $ends,
				'all_day'   => '1' === (string) get_post_meta( $post_id, EventPostType::META_ALL_DAY, true ) ? 1 : 0,
				'capacity'  => $capacity > 0 ? $capacity : null,
				'status'    => $cancelled ? 'cancelled' : 'scheduled',
			)
		);
	}

	/**
	 * Remove an event's rows and RSVPs when the post is permanently deleted (not just trashed).
	 *
	 * @param int $post_id Post ID (any post type).
	 */
	public function remove( int $post_id ): void {
		if ( EventPostType::SLUG === get_post_type( $post_id ) ) {
			$this->occurrences->delete_for_event( $post_id );
		}
	}
}
