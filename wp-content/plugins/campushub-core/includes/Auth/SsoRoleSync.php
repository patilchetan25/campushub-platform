<?php
/**
 * Applies group-based roles every time someone logs in with SSO.
 *
 * @package CampusHub
 */

namespace CampusHub\Auth;

use CampusHub\Contracts\Hookable;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps WordPress roles in step with identity-provider groups.
 */
final class SsoRoleSync implements Hookable {

	/**
	 * Default mapping. Change it with the campushub_sso_group_roles filter.
	 */
	public const DEFAULT_GROUP_ROLES = array(
		'/campushub/event-managers'     => Roles::EVENT_MANAGER,
		'/campushub/directory-managers' => Roles::DIRECTORY_MANAGER,
	);

	/**
	 * Constructor.
	 *
	 * @param RoleMapper $mapper Group to role rules.
	 */
	public function __construct( private RoleMapper $mapper ) {}

	/**
	 * Attach to the OIDC plugin: first login (user created) and every later login.
	 */
	public function register(): void {
		add_action( 'openid-connect-generic-user-create', array( $this, 'sync' ), 10, 2 );
		add_action( 'openid-connect-generic-update-user-using-current-claim', array( $this, 'sync' ), 10, 2 );
	}

	/**
	 * Set the user's managed roles from their current groups.
	 *
	 * @param mixed $user       User that just logged in.
	 * @param mixed $user_claim Claims from the identity provider.
	 */
	public function sync( $user, $user_claim ): void {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		// Break-glass: local administrators are never changed by SSO, so a misconfigured
		// identity provider can't lock the site owners out.
		if ( in_array( 'administrator', (array) $user->roles, true ) ) {
			return;
		}

		// A missing or malformed groups claim means "no groups": fail closed.
		$groups  = is_array( $user_claim ) ? ( $user_claim['groups'] ?? array() ) : array();
		$desired = $this->mapper->roles_for( $groups );
		$current = (array) $user->roles;

		// Only touch roles the mapper owns; roles given by hand for other reasons are kept.
		foreach ( array_intersect( $current, $this->mapper->managed_roles() ) as $role ) {
			if ( ! in_array( $role, $desired, true ) ) {
				$user->remove_role( $role );
			}
		}

		foreach ( $desired as $role ) {
			if ( ! in_array( $role, $current, true ) ) {
				$user->add_role( $role );
			}
		}
	}
}
