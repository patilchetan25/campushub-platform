<?php
/**
 * Minimal stand-in for WordPress's WP_User class, so unit tests run without WordPress.
 *
 * @package CampusHub
 */

class WP_User {
	public int $ID            = 0;
	public array $roles       = array();
	public string $user_login = '';

	public function add_role( string $role ): void {
		$this->roles = array_values( array_unique( array_merge( $this->roles, array( $role ) ) ) );
	}

	public function remove_role( string $role ): void {
		$this->roles = array_values( array_diff( $this->roles, array( $role ) ) );
	}
}
