<?php
/**
 * Decides WordPress roles from identity-provider groups.
 *
 * @package CampusHub
 */

namespace CampusHub\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Pure mapping logic: fail closed, and never hand out administrator.
 */
final class RoleMapper {

	/**
	 * Role for users whose groups map to nothing.
	 */
	public const FALLBACK_ROLE = 'subscriber';

	/**
	 * Roles that must never come from a login, even if someone misconfigures the map.
	 */
	private const FORBIDDEN_ROLES = array( 'administrator' );

	/**
	 * Constructor.
	 *
	 * @param array<string, string> $group_roles Full group path => WordPress role, e.g. '/campushub/event-managers' => 'campushub_event_manager'.
	 */
	public function __construct( private array $group_roles ) {
		$this->group_roles = array_diff( $group_roles, self::FORBIDDEN_ROLES );
	}

	/**
	 * Roles a user should have, given their groups.
	 *
	 * @param mixed $groups The "groups" claim (expected: list of full group paths).
	 * @return string[] One or more roles; FALLBACK_ROLE when nothing matches.
	 */
	public function roles_for( mixed $groups ): array {
		$roles = array();

		foreach ( is_array( $groups ) ? $groups : array() as $group ) {
			// Exact, case-sensitive full paths only: "/other/event-managers" must not count.
			if ( is_string( $group ) && isset( $this->group_roles[ $group ] ) ) {
				$roles[] = $this->group_roles[ $group ];
			}
		}

		return array() === $roles ? array( self::FALLBACK_ROLE ) : array_values( array_unique( $roles ) );
	}

	/**
	 * Every role this mapper can assign. Only these are ever added or removed on login.
	 *
	 * @return string[]
	 */
	public function managed_roles(): array {
		return array_values( array_unique( array_merge( array_values( $this->group_roles ), array( self::FALLBACK_ROLE ) ) ) );
	}
}
