<?php
/**
 * Plugin Name:       CampusHub Core
 * Description:       Events, staff directory and REST API for CampusHub.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.3
 * Author:            CampusHub
 * License:           GPL-2.0-or-later
 * Text Domain:       campushub
 *
 * @package CampusHub
 */

defined( 'ABSPATH' ) || exit;

define( 'CAMPUSHUB_VERSION', '0.1.0' );
define( 'CAMPUSHUB_FILE', __FILE__ );

$campushub_autoload = __DIR__ . '/vendor/autoload.php';

if ( ! file_exists( $campushub_autoload ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'CampusHub Core: run "composer install" in the plugin folder.', 'campushub' );
			echo '</p></div>';
		}
	);
	return;
}

require_once $campushub_autoload;

register_activation_hook(
	CAMPUSHUB_FILE,
	static function () {
		global $wpdb;
		( new CampusHub\Database\Schema( $wpdb ) )->install();
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( get_option( CampusHub\Database\Schema::VERSION_OPTION ) !== CampusHub\Database\Schema::DB_VERSION ) {
			global $wpdb;
			( new CampusHub\Database\Schema( $wpdb ) )->install();
		}
	}
);
