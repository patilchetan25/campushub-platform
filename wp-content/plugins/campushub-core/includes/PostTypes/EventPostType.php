<?php
/**
 * Event custom post type.
 *
 * @package CampusHub
 */

namespace CampusHub\PostTypes;

use CampusHub\Contracts\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the campushub_event post type.
 */
final class EventPostType implements Hookable {

	/**
	 * Post type key stored in wp_posts.post_type (max 20 characters).
	 */
	public const SLUG = 'campushub_event';

	/**
	 * Meta set by the feed importer. (Start, end and capacity live on EventMetaBox.)
	 */
	public const META_ALL_DAY   = '_campushub_all_day';
	public const META_CANCELLED = '_campushub_cancelled';
	public const META_URL       = '_campushub_url';
	public const META_SOURCE    = '_campushub_source';

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_post_type' ) );
	}

	/**
	 * Register the post type with WordPress.
	 */
	public function register_post_type(): void {
		register_post_type(
			self::SLUG,
			array(
				'labels'          => array(
					'name'          => __( 'Events', 'campushub' ),
					'singular_name' => __( 'Event', 'campushub' ),
					'add_new_item'  => __( 'Add New Event', 'campushub' ),
					'edit_item'     => __( 'Edit Event', 'campushub' ),
					'all_items'     => __( 'All Events', 'campushub' ),
				),
				'public'          => true,
				'has_archive'     => true,
				'rewrite'         => array( 'slug' => 'events' ),
				'menu_icon'       => 'dashicons-calendar-alt',
				'supports'        => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
				'show_in_rest'    => true,
				// Own capabilities (edit_campushub_events, ...) instead of the blog's post permissions.
				'capability_type' => array( 'campushub_event', 'campushub_events' ),
				'map_meta_cap'    => true,
			)
		);
	}
}
