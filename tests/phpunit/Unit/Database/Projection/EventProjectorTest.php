<?php
/**
 * Tests for the EventProjector class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Database\Projection;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Contracts\OccurrenceStore;
use CampusHub\Database\Projection\EventProjector;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class EventProjectorTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Fake storage that records what the projector asked it to do.
	 *
	 * @var OccurrenceStore&Mockery\MockInterface
	 */
	private $store;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->store = Mockery::mock( OccurrenceStore::class );

		Functions\when( 'wp_is_post_revision' )->justReturn( false );
		Functions\when( 'wp_is_post_autosave' )->justReturn( false );
		Functions\when( 'absint' )->alias( static fn( $value ) => abs( (int) $value ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_published_event_with_dates_is_saved(): void {
		$this->given_meta( '2026-12-03 10:00:00', '2026-12-03 12:00:00', '300' );

		$this->store->shouldReceive( 'save_for_event' )->once()->with(
			33,
			array(
				'title'     => 'Winter Career Fair',
				'starts_at' => '2026-12-03 10:00:00',
				'ends_at'   => '2026-12-03 12:00:00',
				'all_day'   => 0,
				'capacity'  => 300,
				'status'    => 'scheduled',
			)
		);

		$this->projector()->sync( 33, $this->post( 'publish' ) );
	}

	public function test_cancelled_event_is_kept_with_cancelled_status(): void {
		$this->given_meta( '2026-12-03 10:00:00', '2026-12-03 12:00:00', '300', array( '_campushub_cancelled' => '1' ) );

		$this->store->shouldReceive( 'save_for_event' )->once()->with(
			33,
			Mockery::on( static fn( array $row ) => 'cancelled' === $row['status'] )
		);

		$this->projector()->sync( 33, $this->post( 'publish' ) );
	}

	public function test_all_day_flag_is_copied(): void {
		$this->given_meta( '2026-12-10 05:00:00', '2026-12-11 05:00:00', '', array( '_campushub_all_day' => '1' ) );

		$this->store->shouldReceive( 'save_for_event' )->once()->with(
			33,
			Mockery::on( static fn( array $row ) => 1 === $row['all_day'] )
		);

		$this->projector()->sync( 33, $this->post( 'publish' ) );
	}

	public function test_empty_capacity_is_stored_as_null(): void {
		$this->given_meta( '2026-12-03 10:00:00', '2026-12-03 12:00:00', '' );

		$this->store->shouldReceive( 'save_for_event' )->once()->with(
			33,
			Mockery::on( static fn( array $row ) => null === $row['capacity'] )
		);

		$this->projector()->sync( 33, $this->post( 'publish' ) );
	}

	/**
	 * @dataProvider unpublished_statuses
	 */
	public function test_unpublished_event_is_hidden_not_deleted( string $status ): void {
		$this->given_meta( '2026-12-03 10:00:00', '2026-12-03 12:00:00', '300' );

		$this->store->shouldReceive( 'hide_for_event' )->once()->with( 33 );
		$this->store->shouldNotReceive( 'delete_for_event' );
		$this->store->shouldNotReceive( 'save_for_event' );

		$this->projector()->sync( 33, $this->post( $status ) );
	}

	public static function unpublished_statuses(): array {
		return array(
			'draft'   => array( 'draft' ),
			'private' => array( 'private' ),
			'pending' => array( 'pending' ),
			'trash'   => array( 'trash' ),
		);
	}

	public function test_event_without_dates_is_hidden(): void {
		$this->given_meta( '', '', '' );

		$this->store->shouldReceive( 'hide_for_event' )->once()->with( 33 );
		$this->store->shouldNotReceive( 'delete_for_event' );

		$this->projector()->sync( 33, $this->post( 'publish' ) );
	}

	public function test_revisions_are_ignored(): void {
		Functions\when( 'wp_is_post_revision' )->justReturn( 33 );

		$this->store->shouldNotReceive( 'save_for_event' );
		$this->store->shouldNotReceive( 'delete_for_event' );

		$this->projector()->sync( 34, $this->post( 'publish' ) );
	}

	public function test_deleting_an_event_removes_its_rows(): void {
		Functions\when( 'get_post_type' )->justReturn( 'campushub_event' );

		$this->store->shouldReceive( 'delete_for_event' )->once()->with( 33 );

		$this->projector()->remove( 33 );
	}

	public function test_deleting_another_post_type_leaves_rows_alone(): void {
		Functions\when( 'get_post_type' )->justReturn( 'page' );

		$this->store->shouldNotReceive( 'delete_for_event' );

		$this->projector()->remove( 5 );
	}

	private function projector(): EventProjector {
		return new EventProjector( $this->store );
	}

	private function post( string $status ): \WP_Post {
		$post              = new \WP_Post();
		$post->ID          = 33;
		$post->post_title  = 'Winter Career Fair';
		$post->post_status = $status;

		return $post;
	}

	private function given_meta( string $starts, string $ends, string $capacity, array $extra = array() ): void {
		$meta = array_merge(
			array(
				'_campushub_starts_at' => $starts,
				'_campushub_ends_at'   => $ends,
				'_campushub_capacity'  => $capacity,
			),
			$extra
		);

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => $meta[ $key ] ?? '' );
	}
}
