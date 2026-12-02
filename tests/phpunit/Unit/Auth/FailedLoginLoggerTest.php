<?php
/**
 * Tests for the FailedLoginLogger class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Auth;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Api\ClientIp;
use CampusHub\Auth\FailedLoginLogger;
use CampusHub\Contracts\AuthLogStore;
use DateTimeImmutable;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class FailedLoginLoggerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const NOW = '2026-12-02 10:00:00';

	/**
	 * Fake log storage.
	 *
	 * @var AuthLogStore&Mockery\MockInterface
	 */
	private $log;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->log = Mockery::mock( AuthLogStore::class );

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'is_email' )->alias( static fn( $s ) => false !== strpos( $s, '@' ) );
		Functions\when( 'get_user_by' )->alias(
			static function ( $field, $value ) {
				$known = array(
					'login' => array( 'alice' => 'alice' ),
					'email' => array( 'alice@campushub.test' => 'alice' ),
				);
				if ( ! isset( $known[ $field ][ $value ] ) ) {
					return false;
				}
				$user             = new \WP_User();
				$user->user_login = $known[ $field ][ $value ];
				return $user;
			}
		);

		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_failed_login_for_a_real_account_is_recorded_with_its_name(): void {
		$this->log->shouldReceive( 'record' )->once()->with( 'login_failed', 'alice', '203.0.113.5', self::NOW );

		$this->logger()->login_failed( 'alice' );
	}

	public function test_email_is_resolved_to_the_account_name(): void {
		$this->log->shouldReceive( 'record' )->once()->with( 'login_failed', 'alice', '203.0.113.5', self::NOW );

		$this->logger()->login_failed( 'alice@campushub.test' );
	}

	public function test_unknown_name_is_not_stored_because_it_might_be_a_password(): void {
		$this->log->shouldReceive( 'record' )->once()->with( 'login_failed', '', '203.0.113.5', self::NOW );

		$this->logger()->login_failed( 'Hunter2!MyRealPassword' );
	}

	public function test_non_string_username_is_handled(): void {
		$this->log->shouldReceive( 'record' )->once()->with( 'login_failed', '', '203.0.113.5', self::NOW );

		$this->logger()->login_failed( null );
	}

	public function test_client_comes_from_the_trusted_proxy_rules(): void {
		$_SERVER['REMOTE_ADDR']          = '10.0.0.2';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, 198.51.100.7';

		$this->log->shouldReceive( 'record' )->once()->with( 'login_failed', 'alice', '198.51.100.7', self::NOW );

		$this->logger( array( '10.0.0.2' ) )->login_failed( 'alice' );
	}

	public function test_spoofed_forwarded_header_is_ignored_without_a_trusted_proxy(): void {
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';

		$this->log->shouldReceive( 'record' )->once()->with( 'login_failed', 'alice', '203.0.113.5', self::NOW );

		$this->logger()->login_failed( 'alice' );
	}

	public function test_rejected_sso_callback_is_recorded(): void {
		$this->log->shouldReceive( 'record' )->once()->with( 'sso_state_rejected', '', '203.0.113.5', self::NOW );

		$this->logger()->sso_state_rejected();
	}

	public function test_prune_deletes_entries_older_than_90_days(): void {
		$this->log->shouldReceive( 'prune' )->once()->with( '2026-09-03 10:00:00' )->andReturn( 4 );

		$this->logger()->prune();
	}

	public function test_daily_prune_is_scheduled_once(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->once()->with( Mockery::type( 'int' ), 'daily', 'campushub_prune_auth_log' );

		$this->logger()->ensure_scheduled();
	}

	private function logger( array $trusted_proxies = array() ): FailedLoginLogger {
		return new FailedLoginLogger( $this->log, new ClientIp( $trusted_proxies ), static fn(): DateTimeImmutable => new DateTimeImmutable( self::NOW . ' UTC' ) );
	}
}
