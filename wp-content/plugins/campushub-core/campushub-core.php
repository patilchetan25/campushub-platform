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
		( new CampusHub\Auth\Roles() )->install();

		// Register post types now so their URLs are included when rewrite rules are rebuilt.
		( new CampusHub\PostTypes\EventPostType() )->register_post_type();
		( new CampusHub\PostTypes\DepartmentPostType() )->register_post_type();
		( new CampusHub\PostTypes\StaffPostType() )->register_post_type();
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	CAMPUSHUB_FILE,
	static function () {
		flush_rewrite_rules();
		CampusHub\Import\ImportScheduler::unschedule();
		CampusHub\Auth\FailedLoginLogger::unschedule();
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

global $wpdb;

$campushub_occurrences = new CampusHub\Database\Repository\OccurrenceRepository( $wpdb );

// Comma-separated IPs of our reverse proxies (e.g. NGINX), set in wp-config.php. Empty = trust none.
$campushub_trusted_proxies = defined( 'CAMPUSHUB_TRUSTED_PROXIES' )
	? array_filter( array_map( 'trim', explode( ',', (string) CAMPUSHUB_TRUSTED_PROXIES ) ) )
	: array();

$campushub_sources       = new CampusHub\Import\FeedSourceRegistry();
$campushub_import_runner = new CampusHub\Import\ImportRunner(
	new CampusHub\Import\EventImporter(
		new CampusHub\Import\FeedFetcher(),
		new CampusHub\Database\Repository\FeedItemRepository( $wpdb ),
		new CampusHub\Import\WpEventStore(),
		new CampusHub\Import\ImportPlanner(),
		wp_timezone()
	),
	$campushub_sources,
	new CampusHub\Import\DatabaseLock( $wpdb, 'import' )
);

( new CampusHub\Plugin(
	new CampusHub\Auth\Roles(),
	new CampusHub\Auth\FailedLoginLogger(
		new CampusHub\Database\Repository\AuthLogRepository( $wpdb ),
		new CampusHub\Api\ClientIp( $campushub_trusted_proxies )
	),
	new CampusHub\Auth\SsoRoleSync(
		new CampusHub\Auth\RoleMapper( apply_filters( 'campushub_sso_group_roles', CampusHub\Auth\SsoRoleSync::DEFAULT_GROUP_ROLES ) )
	),
	new CampusHub\PostTypes\EventPostType(),
	new CampusHub\PostTypes\DepartmentPostType(),
	new CampusHub\PostTypes\StaffPostType(),
	new CampusHub\Admin\EventMetaBox(),
	new CampusHub\Database\Projection\EventProjector( $campushub_occurrences ),
	new CampusHub\Api\EventsController( $campushub_occurrences ),
	new CampusHub\Api\RsvpController(
		new CampusHub\Service\RsvpService( new CampusHub\Database\Repository\RsvpRepository( $wpdb ) )
	),
	new CampusHub\Api\RateLimiter(
		new CampusHub\Cache\ObjectCacheCounter(),
		new CampusHub\Api\ClientIp( $campushub_trusted_proxies )
	),
	new CampusHub\Import\ImportScheduler( $campushub_import_runner )
) )->boot();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'campushub import', new CampusHub\Cli\ImportCommand( $campushub_import_runner ) );
	WP_CLI::add_command( 'campushub sources', new CampusHub\Cli\SourcesCommand( $campushub_sources ) );
}
