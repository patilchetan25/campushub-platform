<?php
/**
 * Staff custom post type.
 *
 * @package CampusHub
 */

namespace CampusHub\PostTypes;

use CampusHub\Contracts\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the campushub_staff post type.
 */
final class StaffPostType implements Hookable {

	/**
	 * Post type key stored in wp_posts.post_type (max 20 characters).
	 */
	public const SLUG = 'campushub_staff';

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
				'labels'       => array(
					'name'          => __( 'Staff', 'campushub' ),
					'singular_name' => __( 'Staff Member', 'campushub' ),
					'add_new_item'  => __( 'Add New Staff Member', 'campushub' ),
					'edit_item'     => __( 'Edit Staff Member', 'campushub' ),
					'all_items'     => __( 'All Staff', 'campushub' ),
				),
				'public'       => true,
				'has_archive'  => true,
				'rewrite'      => array( 'slug' => 'staff' ),
				'menu_icon'    => 'dashicons-groups',
				'supports'     => array( 'title', 'editor', 'thumbnail', 'revisions' ),
				'show_in_rest' => true,
			)
		);
	}
}
