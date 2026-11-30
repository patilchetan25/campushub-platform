<?php
/**
 * Minimal stand-in for WordPress's WP_Post class, so unit tests run without WordPress.
 *
 * @package CampusHub
 */

class WP_Post {
	public int $ID             = 0;
	public string $post_title  = '';
	public string $post_status = 'publish';
}
