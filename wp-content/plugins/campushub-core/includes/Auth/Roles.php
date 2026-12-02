<?php
/**
 * CampusHub roles and capabilities.
 *
 * @package CampusHub
 */

namespace CampusHub\Auth;

use CampusHub\Contracts\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Least-privilege roles: each manager can edit their own content type and nothing else.
 */
final class Roles implements Hookable {

	/**
	 * Bump this whenever the roles or their capabilities change.
	 */
	public const VERSION = '1';

	public const VERSION_OPTION = 'campushub_roles_version';

	public const EVENT_MANAGER     = 'campushub_event_manager';
	public const DIRECTORY_MANAGER = 'campushub_directory_manager';

	/**
	 * Built-in roles that manage all CampusHub content.
	 */
	private const CONTENT_ROLES = array( 'administrator', 'editor' );

	/**
	 * Attach hooks.
	 */
	public function register(): void {
		add_action( 'plugins_loaded', array( $this, 'maybe_install' ) );
	}

	/**
	 * Install roles when the stored version is behind the code (fresh install or upgrade).
	 */
	public function maybe_install(): void {
		if ( get_option( self::VERSION_OPTION ) !== self::VERSION ) {
			$this->install();
		}
	}

	/**
	 * Create or refresh the roles and grant CampusHub capabilities to content roles.
	 *
	 * Roles live in the database, so they're recreated to apply capability changes from new versions.
	 * Removing a role doesn't unassign users: they get the new definition back as soon as it's re-added.
	 */
	public function install(): void {
		$event_caps     = self::capabilities( 'campushub_events' );
		$directory_caps = array_merge(
			self::capabilities( 'campushub_departments' ),
			self::capabilities( 'campushub_staff_members' )
		);

		remove_role( self::EVENT_MANAGER );
		add_role( self::EVENT_MANAGER, __( 'Event Manager', 'campushub' ), self::grant( array_merge( array( 'read', 'upload_files' ), $event_caps ) ) );

		remove_role( self::DIRECTORY_MANAGER );
		add_role( self::DIRECTORY_MANAGER, __( 'Directory Manager', 'campushub' ), self::grant( array_merge( array( 'read', 'upload_files' ), $directory_caps ) ) );

		foreach ( self::CONTENT_ROLES as $role_name ) {
			$role = get_role( $role_name );

			if ( null === $role ) {
				continue;
			}

			foreach ( array_merge( $event_caps, $directory_caps ) as $capability ) {
				$role->add_cap( $capability );
			}
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * The primitive capabilities WordPress checks for a custom capability_type with map_meta_cap.
	 *
	 * Meta capabilities like edit_campushub_event (one specific post) are mapped onto these by WordPress.
	 *
	 * @param string $plural Plural capability type, e.g. campushub_events.
	 * @return string[]
	 */
	public static function capabilities( string $plural ): array {
		return array(
			"edit_{$plural}",
			"edit_others_{$plural}",
			"edit_published_{$plural}",
			"edit_private_{$plural}",
			"publish_{$plural}",
			"read_private_{$plural}",
			"delete_{$plural}",
			"delete_others_{$plural}",
			"delete_published_{$plural}",
			"delete_private_{$plural}",
		);
	}

	/**
	 * Turn a list of capabilities into the array add_role() expects.
	 *
	 * @param string[] $capabilities Capability names.
	 * @return array<string, bool>
	 */
	private static function grant( array $capabilities ): array {
		return array_fill_keys( $capabilities, true );
	}
}
