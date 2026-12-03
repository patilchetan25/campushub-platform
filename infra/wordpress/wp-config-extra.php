define( 'WP_ENVIRONMENT_TYPE', 'production' );
define( 'WP_DEBUG', false );

// Code arrives only through deploys; nothing is edited or installed from the dashboard.
define( 'DISALLOW_FILE_EDIT', true );
define( 'DISALLOW_FILE_MODS', true );

// Scheduled tasks run from the campushub-cron systemd timer, not from page visits.
define( 'DISABLE_WP_CRON', true );

define( 'WP_REDIS_HOST', '127.0.0.1' );

// Only NGINX on this machine may tell CampusHub the real client IP via X-Forwarded-For.
define( 'CAMPUSHUB_TRUSTED_PROXIES', '127.0.0.1' );

// Behind NGINX: if it says the visitor used HTTPS, tell WordPress so (links, cookies, redirects).
// Safe because Apache listens on 127.0.0.1 only, and NGINX overwrites this header.
if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO'] ) {
	$_SERVER['HTTPS'] = 'on';
}
