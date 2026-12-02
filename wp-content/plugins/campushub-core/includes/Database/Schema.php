<?php
/**
 * Custom table definitions.
 *
 * @package CampusHub
 */

namespace CampusHub\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades CampusHub's custom tables with dbDelta().
 */
final class Schema {

	/**
	 * Bump this whenever a table definition changes.
	 */
	public const DB_VERSION = '4';

	/**
	 * Option that stores the schema version installed in this database.
	 */
	public const VERSION_OPTION = 'campushub_db_version';

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( private \wpdb $wpdb ) {}

	/**
	 * Create or update all tables, then record the version.
	 */
	public function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( $this->sql() );

		update_option( self::VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * CREATE TABLE statements, written in the format dbDelta() expects.
	 *
	 * @return string[]
	 */
	public function sql(): array {
		$table   = $this->wpdb->prefix . 'campushub_occurrences';
		$rsvps   = $this->wpdb->prefix . 'campushub_rsvps';
		$items   = $this->wpdb->prefix . 'campushub_feed_items';
		$authlog = $this->wpdb->prefix . 'campushub_auth_log';
		$collate = $this->wpdb->get_charset_collate();

		return array(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id bigint(20) unsigned NOT NULL,
  department_id bigint(20) unsigned DEFAULT NULL,
  title varchar(255) NOT NULL,
  starts_at datetime NOT NULL,
  ends_at datetime NOT NULL,
  all_day tinyint(1) NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'scheduled',
  capacity int(10) unsigned DEFAULT NULL,
  rsvp_count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY status_starts (status,starts_at),
  KEY dept_starts (department_id,starts_at),
  KEY event_starts (event_id,starts_at)
) {$collate};",
			"CREATE TABLE {$rsvps} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  occurrence_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'going',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY occ_user (occurrence_id,user_id),
  KEY user_id (user_id)
) {$collate};",
			"CREATE TABLE {$items} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_id varchar(64) NOT NULL,
  external_uid varchar(255) NOT NULL,
  event_id bigint(20) unsigned NOT NULL,
  content_hash char(64) NOT NULL,
  last_seen_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY src_uid (source_id,external_uid),
  KEY event_id (event_id)
) {$collate};",
			"CREATE TABLE {$authlog} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event varchar(32) NOT NULL,
  username varchar(60) NOT NULL DEFAULT '',
  client varchar(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_created (client,created_at),
  KEY created_at (created_at)
) {$collate};",
		);
	}
}
