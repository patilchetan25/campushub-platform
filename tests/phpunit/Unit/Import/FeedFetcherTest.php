<?php
/**
 * Tests for the FeedFetcher class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Import\FeedFetcher;
use CampusHub\Import\FeedFetchException;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class FeedFetcherTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const URL = 'https://calendar.example.edu/events.ics';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['response']['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn( $r, $name ) => $r['headers'][ $name ] ?? '' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_uses_the_ssrf_safe_client_with_limits(): void {
		Functions\expect( 'wp_safe_remote_get' )->once()->with(
			self::URL,
			\Mockery::on(
				static fn( array $args ) => FeedFetcher::TIMEOUT_SECONDS === $args['timeout']
					&& FeedFetcher::MAX_REDIRECTS === $args['redirection']
					&& FeedFetcher::MAX_BYTES + 1 === $args['limit_response_size']
			)
		)->andReturn( $this->response( 200, 'BEGIN:VCALENDAR' ) );
		Functions\expect( 'wp_remote_get' )->never();

		( new FeedFetcher() )->fetch( self::URL );
	}

	public function test_returns_body_and_caching_headers(): void {
		Functions\when( 'wp_safe_remote_get' )->justReturn(
			$this->response(
				200,
				'BEGIN:VCALENDAR',
				array(
					'etag'          => '"abc123"',
					'last-modified' => 'Tue, 01 Dec 2026 10:00:00 GMT',
				)
			)
		);

		$result = ( new FeedFetcher() )->fetch( self::URL );

		$this->assertFalse( $result->not_modified );
		$this->assertSame( 'BEGIN:VCALENDAR', $result->body );
		$this->assertSame( '"abc123"', $result->etag );
		$this->assertSame( 'Tue, 01 Dec 2026 10:00:00 GMT', $result->last_modified );
	}

	public function test_sends_conditional_headers_from_the_previous_fetch(): void {
		Functions\expect( 'wp_safe_remote_get' )->once()->with(
			self::URL,
			\Mockery::on(
				static fn( array $args ) => '"abc123"' === $args['headers']['If-None-Match']
					&& 'Tue, 01 Dec 2026 10:00:00 GMT' === $args['headers']['If-Modified-Since']
			)
		)->andReturn( $this->response( 304, '' ) );

		( new FeedFetcher() )->fetch( self::URL, '"abc123"', 'Tue, 01 Dec 2026 10:00:00 GMT' );
	}

	public function test_first_fetch_sends_no_conditional_headers(): void {
		Functions\expect( 'wp_safe_remote_get' )->once()->with(
			self::URL,
			\Mockery::on( static fn( array $args ) => ! isset( $args['headers']['If-None-Match'] ) && ! isset( $args['headers']['If-Modified-Since'] ) )
		)->andReturn( $this->response( 200, 'x' ) );

		( new FeedFetcher() )->fetch( self::URL );
	}

	public function test_304_means_not_modified_and_keeps_the_old_validators(): void {
		Functions\when( 'wp_safe_remote_get' )->justReturn( $this->response( 304, '' ) );

		$result = ( new FeedFetcher() )->fetch( self::URL, '"abc123"', null );

		$this->assertTrue( $result->not_modified );
		$this->assertSame( '"abc123"', $result->etag );
	}

	/**
	 * @dataProvider failures
	 */
	public function test_unusable_responses_throw( $response, string $expected_message ): void {
		Functions\when( 'wp_safe_remote_get' )->justReturn( $response );

		$this->expectException( FeedFetchException::class );
		$this->expectExceptionMessage( $expected_message );

		( new FeedFetcher() )->fetch( self::URL );
	}

	public function failures(): array {
		return array(
			'blocked or timed out'  => array( new \WP_Error( 'http_request_failed', 'A valid URL was not provided.' ), 'Could not download feed' ),
			'not found'             => array( $this->response( 404, 'Not Found' ), 'HTTP 404' ),
			'server error'          => array( $this->response( 500, 'Oops' ), 'HTTP 500' ),
			'redirect not followed' => array( $this->response( 301, '' ), 'HTTP 301' ),
			'too large'             => array( $this->response( 200, str_repeat( 'a', FeedFetcher::MAX_BYTES + 1 ) ), 'larger than 5 MB' ),
			'empty body'            => array( $this->response( 200, "  \n" ), 'empty' ),
		);
	}

	public function test_body_exactly_at_the_limit_is_accepted(): void {
		Functions\when( 'wp_safe_remote_get' )->justReturn( $this->response( 200, str_repeat( 'a', FeedFetcher::MAX_BYTES ) ) );

		$this->assertSame( FeedFetcher::MAX_BYTES, strlen( ( new FeedFetcher() )->fetch( self::URL )->body ) );
	}

	private function response( int $code, string $body, array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => $body,
			'headers'  => $headers,
		);
	}
}
