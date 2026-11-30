<?php
/**
 * PHPUnit bootstrap: loads the autoloader and minimal WordPress stand-ins.
 *
 * @package CampusHub
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// Our plugin files exit if ABSPATH is missing, so define it. It points at a fake WordPress folder.
define( 'ABSPATH', __DIR__ . '/fixtures/wordpress/' );

// Minimal stand-in for WordPress's $wpdb class, so tests run without WordPress.
if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public string $prefix = 'wp_';

		public function get_charset_collate(): string {
			return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
		}
	}
}
