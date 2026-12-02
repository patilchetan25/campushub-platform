<?php
/**
 * Tests for the RateLimiter class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Api;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Api\ClientIp;
use CampusHub\Api\RateLimiter;
use CampusHub\Contracts\CounterStore;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase {

	use MockeryPHPUnitIntegration;

	// 1_800_000_015 is 15 seconds into a minute, so the window resets in 45 seconds.
	private const NOW    = 1800000015;
	private const WINDOW = 30000000;

	/**
	 * Fake counter store.
	 *
	 * @var CounterStore&Mockery\MockInterface
	 */
	private $counters;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->counters = Mockery::mock( CounterStore::class );

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();

		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_anonymous_visitor_is_counted_by_ip_per_minute(): void {
		$this->counters->shouldReceive( 'increment' )->once()
			->with( 'ip:203.0.113.5:' . self::WINDOW, 60 )
			->andReturn( 1 );

		$this->assertNull( $this->limiter()->check( null, null, $this->request() ) );
	}

	public function test_logged_in_user_is_counted_by_account(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 42 );

		$this->counters->shouldReceive( 'increment' )->once()
			->with( 'user:42:' . self::WINDOW, 60 )
			->andReturn( 1 );

		$this->limiter()->check( null, null, $this->request() );
	}

	public function test_request_at_the_limit_is_allowed(): void {
		$this->counters->shouldReceive( 'increment' )->andReturn( RateLimiter::LIMIT_ANONYMOUS );

		$this->assertNull( $this->limiter()->check( null, null, $this->request() ) );
	}

	public function test_request_over_the_limit_gets_429(): void {
		$this->counters->shouldReceive( 'increment' )->andReturn( RateLimiter::LIMIT_ANONYMOUS + 1 );

		$result = $this->limiter()->check( null, null, $this->request() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'campushub_rate_limited', $result->get_error_code() );
		$this->assertSame( 429, $result->get_error_data()['status'] );
	}

	public function test_logged_in_users_get_a_higher_limit(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 42 );
		$this->counters->shouldReceive( 'increment' )->andReturn( RateLimiter::LIMIT_ANONYMOUS + 1 );

		$this->assertNull( $this->limiter()->check( null, null, $this->request() ) );
	}

	public function test_fails_open_when_the_store_is_unavailable(): void {
		$this->counters->shouldReceive( 'increment' )->andReturn( null );

		$limiter = $this->limiter();

		$this->assertNull( $limiter->check( null, null, $this->request() ) );

		$response = new \WP_REST_Response( array() );
		$limiter->add_headers( $response, null, $this->request() );
		$this->assertArrayNotHasKey( 'X-RateLimit-Limit', $response->get_headers() );
	}

	public function test_other_namespaces_are_not_limited(): void {
		$this->counters->shouldNotReceive( 'increment' );

		$this->assertNull( $this->limiter()->check( null, null, $this->request( '/wp/v2/posts' ) ) );
	}

	public function test_already_handled_requests_are_left_alone(): void {
		$this->counters->shouldNotReceive( 'increment' );
		$earlier = new \WP_Error( 'rest_forbidden' );

		$this->assertSame( $earlier, $this->limiter()->check( $earlier, null, $this->request() ) );
	}

	public function test_headers_report_limit_and_remaining(): void {
		$this->counters->shouldReceive( 'increment' )->andReturn( 15 );
		$limiter = $this->limiter();
		$limiter->check( null, null, $this->request() );

		$response = $limiter->add_headers( new \WP_REST_Response( array() ), null, $this->request() );

		$this->assertSame( '60', $response->get_headers()['X-RateLimit-Limit'] );
		$this->assertSame( '45', $response->get_headers()['X-RateLimit-Remaining'] );
		$this->assertArrayNotHasKey( 'Retry-After', $response->get_headers() );
	}

	public function test_blocked_response_says_when_to_retry(): void {
		$this->counters->shouldReceive( 'increment' )->andReturn( RateLimiter::LIMIT_ANONYMOUS + 5 );
		$limiter = $this->limiter();
		$limiter->check( null, null, $this->request() );

		$response = $limiter->add_headers( new \WP_REST_Response( array(), 429 ), null, $this->request() );

		$this->assertSame( '0', $response->get_headers()['X-RateLimit-Remaining'] );
		$this->assertSame( '45', $response->get_headers()['Retry-After'] );
	}

	/**
	 * Constants can't be undefined, so each of these tests runs in its own PHP process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_configured_anonymous_limit_is_used(): void {
		define( 'CAMPUSHUB_RATE_LIMIT_ANONYMOUS', 5000 );
		$this->counters->shouldReceive( 'increment' )->andReturn( RateLimiter::LIMIT_ANONYMOUS + 1 );

		$this->assertNull( $this->limiter()->check( null, null, $this->request() ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_invalid_configured_limit_falls_back_to_the_default(): void {
		define( 'CAMPUSHUB_RATE_LIMIT_ANONYMOUS', 0 );
		$this->counters->shouldReceive( 'increment' )->andReturn( RateLimiter::LIMIT_ANONYMOUS + 1 );

		$this->assertInstanceOf( \WP_Error::class, $this->limiter()->check( null, null, $this->request() ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_logged_in_limit_is_configurable_separately(): void {
		define( 'CAMPUSHUB_RATE_LIMIT_USER', 10 );
		Functions\when( 'get_current_user_id' )->justReturn( 42 );
		$this->counters->shouldReceive( 'increment' )->andReturn( 11 );

		$this->assertInstanceOf( \WP_Error::class, $this->limiter()->check( null, null, $this->request() ) );
	}

	private function limiter(): RateLimiter {
		return new RateLimiter( $this->counters, new ClientIp(), static fn(): int => self::NOW );
	}

	private function request( string $route = '/campushub/v1/events' ): \WP_REST_Request {
		return new \WP_REST_Request( 'GET', $route );
	}
}
