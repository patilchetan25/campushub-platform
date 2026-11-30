<?php
/**
 * Minimal stand-in for WordPress's wpdb class, so unit tests run without WordPress.
 *
 * @package CampusHub
 */

class wpdb {
	public string $prefix = 'wp_';

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
	}
}
