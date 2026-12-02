<?php
/**
 * PHPUnit bootstrap: loads the autoloader and minimal WordPress stand-ins.
 *
 * @package CampusHub
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// Our plugin files exit if ABSPATH is missing, so define it. It points at a fake WordPress folder.
define( 'ABSPATH', __DIR__ . '/fixtures/wordpress/' );

// Stand-ins for WordPress classes, so tests run without WordPress.
require_once __DIR__ . '/stubs/wpdb.php';
require_once __DIR__ . '/stubs/WP_Post.php';
require_once __DIR__ . '/stubs/WP_User.php';
require_once __DIR__ . '/stubs/WP_Error.php';
require_once __DIR__ . '/stubs/WP_REST_Request.php';
require_once __DIR__ . '/stubs/WP_REST_Response.php';
require_once __DIR__ . '/stubs/WP_REST_Server.php';
