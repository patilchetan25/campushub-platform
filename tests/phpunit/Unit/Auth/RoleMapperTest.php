<?php
/**
 * Tests for the RoleMapper and SsoRoleSync classes.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Auth;

use CampusHub\Auth\RoleMapper;
use CampusHub\Auth\SsoRoleSync;
use PHPUnit\Framework\TestCase;

final class RoleMapperTest extends TestCase {

	private const MAP = array(
		'/campushub/event-managers'     => 'campushub_event_manager',
		'/campushub/directory-managers' => 'campushub_directory_manager',
	);

	/**
	 * @dataProvider group_cases
	 */
	public function test_roles_for( mixed $groups, array $expected ): void {
		$this->assertSame( $expected, ( new RoleMapper( self::MAP ) )->roles_for( $groups ) );
	}

	public static function group_cases(): array {
		return array(
			'event manager'                 => array( array( '/campushub/event-managers' ), array( 'campushub_event_manager' ) ),
			'two groups, two roles'         => array( array( '/campushub/event-managers', '/campushub/directory-managers' ), array( 'campushub_event_manager', 'campushub_directory_manager' ) ),
			'no groups: fail closed'        => array( array(), array( 'subscriber' ) ),
			'unknown group: fail closed'    => array( array( '/students' ), array( 'subscriber' ) ),
			'claim missing (null)'          => array( null, array( 'subscriber' ) ),
			'claim is a string, not a list' => array( '/campushub/event-managers', array( 'subscriber' ) ),
			'look-alike path'               => array( array( '/other/event-managers' ), array( 'subscriber' ) ),
			'different case'                => array( array( '/CampusHub/Event-Managers' ), array( 'subscriber' ) ),
			'non-string entries ignored'    => array( array( array( 'x' ), 42, '/campushub/event-managers' ), array( 'campushub_event_manager' ) ),
			'duplicates collapse'           => array( array( '/campushub/event-managers', '/campushub/event-managers' ), array( 'campushub_event_manager' ) ),
		);
	}

	public function test_administrator_can_never_be_mapped(): void {
		$mapper = new RoleMapper( array( '/campushub/it' => 'administrator' ) );

		$this->assertSame( array( 'subscriber' ), $mapper->roles_for( array( '/campushub/it' ) ) );
		$this->assertNotContains( 'administrator', $mapper->managed_roles() );
	}

	public function test_first_login_gets_the_mapped_role(): void {
		$user = $this->user( array( 'subscriber' ) );

		$this->sync()->sync( $user, array( 'groups' => array( '/campushub/event-managers' ) ) );

		$this->assertSame( array( 'campushub_event_manager' ), $user->roles );
	}

	public function test_removed_from_group_is_downgraded_at_next_login(): void {
		$user = $this->user( array( 'campushub_event_manager' ) );

		$this->sync()->sync( $user, array( 'groups' => array() ) );

		$this->assertSame( array( 'subscriber' ), $user->roles );
	}

	public function test_missing_groups_claim_fails_closed(): void {
		$user = $this->user( array( 'campushub_event_manager' ) );

		$this->sync()->sync( $user, array( 'email' => 'x@campushub.test' ) );

		$this->assertSame( array( 'subscriber' ), $user->roles );
	}

	public function test_administrators_are_never_changed(): void {
		$admin = $this->user( array( 'administrator' ) );

		$this->sync()->sync( $admin, array( 'groups' => array() ) );

		$this->assertSame( array( 'administrator' ), $admin->roles );
	}

	public function test_hand_assigned_unmanaged_roles_are_kept(): void {
		$user = $this->user( array( 'author', 'subscriber' ) );

		$this->sync()->sync( $user, array( 'groups' => array( '/campushub/directory-managers' ) ) );

		$this->assertEqualsCanonicalizing( array( 'author', 'campushub_directory_manager' ), $user->roles );
	}

	public function test_non_user_input_is_ignored(): void {
		$this->sync()->sync( null, array( 'groups' => array( '/campushub/event-managers' ) ) );

		$this->addToAssertionCount( 1 );
	}

	private function sync(): SsoRoleSync {
		return new SsoRoleSync( new RoleMapper( SsoRoleSync::DEFAULT_GROUP_ROLES ) );
	}

	private function user( array $roles ): \WP_User {
		$user        = new \WP_User();
		$user->ID    = 5;
		$user->roles = $roles;

		return $user;
	}
}
