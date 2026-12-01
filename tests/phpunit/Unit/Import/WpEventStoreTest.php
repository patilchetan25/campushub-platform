<?php
/**
 * Tests for the WpEventStore class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Domain\EventData;
use CampusHub\Import\WpEventStore;
use DateTimeImmutable;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WpEventStoreTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'esc_url_raw' )->returnArg();
		// Simplified stand-ins that behave like the real functions for these inputs.
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( $s ) ) );
		Functions\when( 'wp_kses_post' )->alias( static fn( $s ) => preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $s ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_create_publishes_a_sanitized_event_with_utc_meta(): void {
		Functions\expect( 'wp_insert_post' )->once()->with(
			Mockery::on(
				static function ( array $args ): bool {
					return 'campushub_event' === $args['post_type']
						&& 'publish' === $args['post_status']
						&& 'Career Fair' === $args['post_title']
						&& '<p>Hi</p>' === $args['post_content']
						&& '2026-12-03 15:00:00' === $args['meta_input']['_campushub_starts_at']
						&& 300 === $args['meta_input']['_campushub_capacity']
						&& '0' === $args['meta_input']['_campushub_cancelled']
						&& 'main-calendar' === $args['meta_input']['_campushub_source'];
				}
			),
			true
		)->andReturn( 77 );

		$id = ( new WpEventStore() )->create(
			$this->event( '<b>Career Fair</b>', '<p>Hi</p><script>steal()</script>', 300 ),
			'main-calendar'
		);

		$this->assertSame( 77, $id );
	}

	public function test_unlimited_capacity_writes_no_capacity_meta(): void {
		Functions\expect( 'wp_insert_post' )->once()->with(
			Mockery::on( static fn( array $args ) => ! array_key_exists( '_campushub_capacity', $args['meta_input'] ) ),
			true
		)->andReturn( 77 );

		( new WpEventStore() )->create( $this->event(), 'main-calendar' );
	}

	public function test_create_failure_throws(): void {
		Functions\when( 'wp_insert_post' )->justReturn( new \WP_Error( 'db_insert_error', 'Could not insert post into the database.' ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Could not create event' );

		( new WpEventStore() )->create( $this->event(), 'main-calendar' );
	}

	public function test_update_keeps_the_post_status_and_uncancels(): void {
		Functions\expect( 'delete_post_meta' )->once()->with( 77, '_campushub_capacity' );
		Functions\expect( 'wp_update_post' )->once()->with(
			Mockery::on(
				static fn( array $args ) => 77 === $args['ID']
					&& ! array_key_exists( 'post_status', $args )
					&& '0' === $args['meta_input']['_campushub_cancelled']
			),
			true
		)->andReturn( 77 );

		( new WpEventStore() )->update( 77, $this->event() );
	}

	public function test_update_with_capacity_does_not_delete_it(): void {
		Functions\expect( 'delete_post_meta' )->never();
		Functions\when( 'wp_update_post' )->justReturn( 77 );

		( new WpEventStore() )->update( 77, $this->event( capacity: 50 ) );
	}

	public function test_cancel_goes_through_wp_update_post_so_the_projector_runs(): void {
		Functions\expect( 'wp_update_post' )->once()->with(
			array(
				'ID'         => 77,
				'meta_input' => array( '_campushub_cancelled' => '1' ),
			),
			true
		)->andReturn( 77 );

		( new WpEventStore() )->cancel( 77 );
	}

	public function test_states_reports_existing_posts_only(): void {
		$published              = new \WP_Post();
		$published->ID          = 77;
		$published->post_status = 'publish';
		$trashed                = new \WP_Post();
		$trashed->ID            = 78;
		$trashed->post_status   = 'trash';

		Functions\expect( 'get_posts' )->once()->andReturn( array( $published, $trashed ) );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => array(
				'77:_campushub_starts_at' => '2026-12-03 15:00:00',
				'78:_campushub_starts_at' => '2026-12-04 15:00:00',
				'78:_campushub_cancelled' => '1',
			)[ $id . ':' . $key ] ?? ''
		);

		$states = ( new WpEventStore() )->states( array( 77, 78, 79 ) );

		$this->assertSame( array( 77, 78 ), array_keys( $states ), '79 was deleted, so it is left out.' );
		$this->assertSame( 'publish', $states[77]['status'] );
		$this->assertSame( '2026-12-03 15:00:00', $states[77]['starts_at']->format( 'Y-m-d H:i:s' ) );
		$this->assertFalse( $states[77]['cancelled'] );
		$this->assertSame( 'trash', $states[78]['status'] );
		$this->assertTrue( $states[78]['cancelled'] );
	}

	public function test_states_with_no_ids_makes_no_query(): void {
		Functions\expect( 'get_posts' )->never();

		$this->assertSame( array(), ( new WpEventStore() )->states( array() ) );
	}

	private function event( string $title = 'Career Fair', string $description = '', ?int $capacity = null ): EventData {
		return new EventData(
			'evt-1',
			$title,
			$description,
			new DateTimeImmutable( '2026-12-03T10:00:00-05:00' ),
			new DateTimeImmutable( '2026-12-03T14:00:00-05:00' ),
			$capacity
		);
	}
}
