<?php
/**
 * Tests for the EventsController class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Api;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Api\EventsController;
use CampusHub\Contracts\OccurrenceReader;
use DateTimeZone;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class EventsControllerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Fake reader that returns whatever each test needs.
	 *
	 * @var OccurrenceReader&Mockery\MockInterface
	 */
	private $reader;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->reader = Mockery::mock( OccurrenceReader::class );
		$this->given_site_timezone( 'UTC' );
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @dataProvider date_values
	 */
	public function test_validate_date( mixed $value, bool $expected ): void {
		$this->assertSame( $expected, $this->controller()->validate_date( $value ) );
	}

	public static function date_values(): array {
		return array(
			'real date'       => array( '2026-12-01', true ),
			'leap day'        => array( '2028-02-29', true ),
			'impossible date' => array( '2026-02-30', false ),
			'US format'       => array( '12/01/2026', false ),
			'date with time'  => array( '2026-12-01 10:00', false ),
			'not a string'    => array( 20261201, false ),
		);
	}

	public function test_to_before_from_is_rejected(): void {
		$response = $this->controller()->get_items( $this->request( '2026-12-31', '2026-12-01' ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_data()['status'] );
	}

	public function test_range_over_366_days_is_rejected(): void {
		$response = $this->controller()->get_items( $this->request( '2026-01-01', '2027-06-01' ) );

		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 400, $response->get_error_data()['status'] );
	}

	public function test_whole_days_become_a_utc_range_and_page_becomes_an_offset(): void {
		$this->reader->shouldReceive( 'count_between' )->once()
			->with( '2026-12-01 00:00:00', '2027-01-01 00:00:00' )
			->andReturn( 25 );
		$this->reader->shouldReceive( 'find_between' )->once()
			->with( '2026-12-01 00:00:00', '2027-01-01 00:00:00', 10, 10 )
			->andReturn( array() );

		$this->controller()->get_items( $this->request( '2026-12-01', '2026-12-31', 2, 10 ) );
	}

	public function test_site_timezone_is_converted_to_utc(): void {
		$this->given_site_timezone( 'America/New_York' );

		// Midnight in New York (UTC-5 in December) is 05:00 UTC.
		$this->reader->shouldReceive( 'count_between' )->once()
			->with( '2026-12-01 05:00:00', '2027-01-01 05:00:00' )
			->andReturn( 0 );
		$this->reader->shouldReceive( 'find_between' )->andReturn( array() );

		$this->controller()->get_items( $this->request( '2026-12-01', '2026-12-31' ) );
	}

	public function test_pagination_headers(): void {
		$this->reader->shouldReceive( 'count_between' )->andReturn( 25 );
		$this->reader->shouldReceive( 'find_between' )->andReturn( array() );

		$response = $this->controller()->get_items( $this->request( '2026-12-01', '2026-12-31', 1, 10 ) );

		$this->assertSame( '25', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '3', $response->get_headers()['X-WP-TotalPages'] );
	}

	public function test_empty_result_still_reports_one_page(): void {
		$this->reader->shouldReceive( 'count_between' )->andReturn( 0 );
		$this->reader->shouldReceive( 'find_between' )->andReturn( array() );

		$response = $this->controller()->get_items( $this->request( '2026-12-01', '2026-12-31' ) );

		$this->assertSame( array(), $response->get_data() );
		$this->assertSame( '1', $response->get_headers()['X-WP-TotalPages'] );
	}

	public function test_prepare_item_shapes_a_row(): void {
		$item = $this->controller()->prepare_item( $this->row( '300', '120' ) );

		$this->assertSame( 1, $item['occurrence_id'] );
		$this->assertSame( 33, $item['event_id'] );
		$this->assertSame( '2026-12-03T10:00:00+00:00', $item['starts_at'] );
		$this->assertFalse( $item['all_day'] );
		$this->assertSame( 300, $item['capacity'] );
		$this->assertSame( 180, $item['spots_left'] );
	}

	public function test_unlimited_capacity_has_no_spots_left_number(): void {
		$item = $this->controller()->prepare_item( $this->row( null, '0' ) );

		$this->assertNull( $item['capacity'] );
		$this->assertNull( $item['spots_left'] );
	}

	public function test_spots_left_never_goes_negative(): void {
		$item = $this->controller()->prepare_item( $this->row( '10', '12' ) );

		$this->assertSame( 0, $item['spots_left'] );
	}

	private function controller(): EventsController {
		return new EventsController( $this->reader );
	}

	private function given_site_timezone( string $name ): void {
		Functions\when( 'wp_timezone' )->justReturn( new DateTimeZone( $name ) );
	}

	private function request( string $from, string $to, int $page = 1, int $per_page = 20 ): \WP_REST_Request {
		$request = new \WP_REST_Request();
		$request->set_param( 'from', $from );
		$request->set_param( 'to', $to );
		$request->set_param( 'page', $page );
		$request->set_param( 'per_page', $per_page );

		return $request;
	}

	private function row( ?string $capacity, string $rsvp_count ): array {
		return array(
			'id'         => '1',
			'event_id'   => '33',
			'title'      => 'Winter Career Fair',
			'starts_at'  => '2026-12-03 10:00:00',
			'ends_at'    => '2026-12-03 12:00:00',
			'all_day'    => '0',
			'status'     => 'scheduled',
			'capacity'   => $capacity,
			'rsvp_count' => $rsvp_count,
		);
	}
}
