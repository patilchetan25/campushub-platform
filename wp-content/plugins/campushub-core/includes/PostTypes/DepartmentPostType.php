<?php
/**
 * Department custom post type.
 *
 * @package CampusHub
 */

namespace CampusHub\PostTypes;

use CampusHub\Contracts\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the campushub_department post type.
 */
final class DepartmentPostType implements Hookable {

	/**
	 * Post type key stored in wp_posts.post_type (max 20 characters).
	 */
	public const SLUG = 'campushub_department';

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
					'name'          => __( 'Departments', 'campushub' ),
					'singular_name' => __( 'Department', 'campushub' ),
					'add_new_item'  => __( 'Add New Department', 'campushub' ),
					'edit_item'     => __( 'Edit Department', 'campushub' ),
					'all_items'     => __( 'All Departments', 'campushub' ),
				),
				'public'          => true,
				'hierarchical'    => true,
				'has_archive'     => true,
				'rewrite'         => array( 'slug' => 'departments' ),
				'menu_icon'       => 'dashicons-building',
				'supports'        => array( 'title', 'editor', 'thumbnail', 'page-attributes', 'revisions' ),
				'show_in_rest'    => true,
				// Own capabilities (edit_campushub_departments, ...) instead of the blog's post permissions.
				'capability_type' => array( 'campushub_department', 'campushub_departments' ),
				'map_meta_cap'    => true,
			)
		);
	}
}
