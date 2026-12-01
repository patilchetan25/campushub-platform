<?php
/**
 * Tests for the RsvpController class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Api;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Api\RsvpController;
use CampusHub\Contracts\RsvpStore;
use CampusHub\Service\RsvpService;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RsvpControllerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Fake storage behind a real RsvpService, so these tests also cover the service wiring.
	 *
	 * @var RsvpStore&Mockery\MockInterface
	 */
	private $store;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 42 );

		$this->store = Mockery::mock( RsvpStore::class )->shouldIgnoreMissing();
		$this->store->shouldReceive( 'lock_occurrence' )->andReturn(
			array(
				'status'    => 'scheduled',
				'starts_at' => '2099-01-01 10:00:00',
			)
		)->byDefault();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_logged_out_visitor_gets_401(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$result = $this->controller()->can_rsvp();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	public function test_user_without_read_capability_gets_403(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->assertSame( 403, $this->controller()->can_rsvp()->get_error_data()['status'] );
	}

	public function test_logged_in_user_may_rsvp(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->assertTrue( $this->controller()->can_rsvp() );
	}

	public function test_new_reservation_returns_201(): void {
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( null );
		$this->store->shouldReceive( 'take_seat' )->andReturn( true );

		$response = $this->controller()->reserve( $this->request( 7 ) );

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'occurrence_id' => 7,
				'status'        => 'going',
			),
			$response->get_data()
		);
	}

	public function test_repeated_reservation_returns_200(): void {
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( 'going' );

		$this->assertSame( 200, $this->controller()->reserve( $this->request( 7 ) )->get_status() );
	}

	public function test_full_event_returns_409(): void {
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( null );
		$this->store->shouldReceive( 'take_seat' )->andReturn( false );

		$this->assertError( 'campushub_event_full', 409, $this->controller()->reserve( $this->request( 7 ) ) );
	}

	public function test_past_event_returns_422(): void {
		$this->store->shouldReceive( 'lock_occurrence' )->andReturn(
			array(
				'status'    => 'scheduled',
				'starts_at' => '2000-01-01 10:00:00',
			)
		);

		$this->assertError( 'campushub_rsvp_closed', 422, $this->controller()->reserve( $this->request( 7 ) ) );
	}

	public function test_unknown_occurrence_returns_404(): void {
		$this->store->shouldReceive( 'lock_occurrence' )->andReturn( null );

		$this->assertError( 'campushub_not_found', 404, $this->controller()->reserve( $this->request( 999 ) ) );
	}

	public function test_database_error_returns_503_without_details(): void {
		$this->store->shouldReceive( 'lock_occurrence' )->andThrow( new RuntimeException( 'Database error: Lock wait timeout exceeded' ) );

		$result = $this->controller()->reserve( $this->request( 7 ) );

		$this->assertError( 'campushub_unavailable', 503, $result );
	}

	public function test_cancel_returns_204(): void {
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( 'going' );

		$this->assertSame( 204, $this->controller()->cancel( $this->request( 7 ) )->get_status() );
	}

	public function test_cancel_without_rsvp_is_still_204(): void {
		$this->store->shouldReceive( 'rsvp_status' )->andReturn( null );

		$this->assertSame( 204, $this->controller()->cancel( $this->request( 7 ) )->get_status() );
	}

	private function controller(): RsvpController {
		return new RsvpController( new RsvpService( $this->store ) );
	}

	private function request( int $id ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'PUT', '/campushub/v1/occurrences/' . $id . '/rsvp' );
		$request->set_param( 'id', $id );

		return $request;
	}

	private function assertError( string $code, int $status, $result ): void {
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
	}
}
