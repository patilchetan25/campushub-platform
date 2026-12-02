<?php
/**
 * Tests for the Roles class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Auth;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Auth\Roles;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class RolesTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Roles passed to add_role(), by name.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private array $added = array();

	/**
	 * Capabilities added to built-in roles, by role name.
	 *
	 * @var array<string, string[]>
	 */
	private array $granted = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->added   = array();
		$this->granted = array();

		Functions\when( '__' )->returnArg();
		Functions\when( 'remove_role' )->justReturn( null );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'add_role' )->alias(
			function ( $name, $label, $caps ) {
				$this->added[ $name ] = $caps;
			}
		);
		Functions\when( 'get_role' )->alias(
			function ( $name ) {
				$role = Mockery::mock();
				$role->shouldReceive( 'add_cap' )->andReturnUsing(
					function ( $cap ) use ( $name ) {
						$this->granted[ $name ][] = $cap;
					}
				);
				return $role;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_event_manager_can_manage_events_only(): void {
		( new Roles() )->install();

		$caps = $this->added[ Roles::EVENT_MANAGER ];

		$this->assertTrue( $caps['edit_campushub_events'] );
		$this->assertTrue( $caps['publish_campushub_events'] );
		$this->assertTrue( $caps['delete_others_campushub_events'] );
		$this->assertTrue( $caps['read'] );

		foreach ( array( 'manage_options', 'edit_posts', 'edit_pages', 'list_users', 'activate_plugins', 'edit_campushub_departments', 'edit_campushub_staff_members' ) as $forbidden ) {
			$this->assertArrayNotHasKey( $forbidden, $caps, "Event managers must not get {$forbidden}." );
		}
	}

	public function test_directory_manager_can_manage_departments_and_staff_only(): void {
		( new Roles() )->install();

		$caps = $this->added[ Roles::DIRECTORY_MANAGER ];

		$this->assertTrue( $caps['edit_campushub_departments'] );
		$this->assertTrue( $caps['edit_campushub_staff_members'] );
		$this->assertArrayNotHasKey( 'edit_campushub_events', $caps );
		$this->assertArrayNotHasKey( 'manage_options', $caps );
	}

	public function test_administrators_and_editors_get_every_campushub_capability(): void {
		( new Roles() )->install();

		foreach ( array( 'administrator', 'editor' ) as $role ) {
			$this->assertContains( 'edit_campushub_events', $this->granted[ $role ] );
			$this->assertContains( 'edit_campushub_departments', $this->granted[ $role ] );
			$this->assertContains( 'delete_others_campushub_staff_members', $this->granted[ $role ] );
		}
	}

	public function test_missing_built_in_role_is_skipped(): void {
		Functions\when( 'get_role' )->justReturn( null );

		( new Roles() )->install();

		$this->assertArrayHasKey( Roles::EVENT_MANAGER, $this->added );
	}

	public function test_installs_only_when_the_version_changes(): void {
		Functions\when( 'get_option' )->justReturn( Roles::VERSION );
		Functions\expect( 'add_role' )->never();

		( new Roles() )->maybe_install();
	}

	public function test_installs_when_the_version_is_behind(): void {
		Functions\when( 'get_option' )->justReturn( false );

		( new Roles() )->maybe_install();

		$this->assertArrayHasKey( Roles::EVENT_MANAGER, $this->added );
	}

	public function test_capability_list_covers_every_primitive_for_a_capability_type(): void {
		$this->assertCount( 10, Roles::capabilities( 'campushub_events' ) );
		$this->assertContains( 'read_private_campushub_events', Roles::capabilities( 'campushub_events' ) );
	}
}
