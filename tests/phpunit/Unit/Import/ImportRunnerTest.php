<?php
/**
 * Tests for the ImportRunner and FeedSourceRegistry classes.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Contracts\Importer;
use CampusHub\Contracts\Lock;
use CampusHub\Import\FeedSource;
use CampusHub\Import\FeedSourceRegistry;
use CampusHub\Import\ImportReport;
use CampusHub\Import\ImportRunner;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ImportRunnerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Options stored during a test.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Fake importer.
	 *
	 * @var Importer&Mockery\MockInterface
	 */
	private $importer;

	/**
	 * Fake lock.
	 *
	 * @var Lock&Mockery\MockInterface
	 */
	private $lock;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->options = array();
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );

		$this->importer = Mockery::mock( Importer::class );
		$this->lock     = Mockery::mock( Lock::class );
		$this->lock->shouldReceive( 'acquire' )->andReturn( true )->byDefault();
		$this->lock->shouldReceive( 'release' )->byDefault();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_registry_saves_lists_and_removes_sources(): void {
		$registry = new FeedSourceRegistry();
		$registry->save( new FeedSource( 'main', 'https://a.edu/feed.ics', 'ical' ) );
		$registry->save( new FeedSource( 'sports', 'https://b.edu/feed.json', 'json' ) );
		$registry->save( new FeedSource( 'main', 'https://a.edu/new.ics', 'ical' ) );

		$this->assertSame( array( 'main', 'sports' ), array_map( static fn( $s ) => $s->id, $registry->all() ) );
		$this->assertSame( 'https://a.edu/new.ics', $registry->all()[0]->url, 'Same ID replaces the old entry.' );

		$this->assertTrue( $registry->remove( 'sports' ) );
		$this->assertFalse( $registry->remove( 'sports' ) );
		$this->assertCount( 1, $registry->all() );
	}

	public function test_registry_skips_broken_entries(): void {
		$this->options[ FeedSourceRegistry::OPTION ] = array(
			'good' => array(
				'id'     => 'good',
				'url'    => 'https://a.edu/feed.ics',
				'format' => 'ical',
			),
			'bad'  => array(
				'id'     => 'bad',
				'url'    => 'ftp://a.edu/feed.ics',
				'format' => 'ical',
			),
			'junk' => 'not an array',
		);

		$this->assertSame( array( 'good' ), array_map( static fn( $s ) => $s->id, ( new FeedSourceRegistry() )->all() ) );
	}

	public function test_imports_every_source_and_releases_the_lock(): void {
		$this->given_sources( 'main', 'sports' );
		$this->importer->shouldReceive( 'run' )->twice()->andReturnUsing( fn( FeedSource $s ) => $this->report( $s->id ) );
		$this->lock->shouldReceive( 'release' )->once();

		$reports = $this->runner()->run_all();

		$this->assertSame( array( 'main', 'sports' ), array_map( static fn( $r ) => $r->source_id, $reports ) );
	}

	public function test_second_run_is_refused_while_one_is_running(): void {
		$this->given_sources( 'main' );
		$this->lock->shouldReceive( 'acquire' )->andReturn( false );
		$this->lock->shouldNotReceive( 'release' );
		$this->importer->shouldNotReceive( 'run' );

		$reports = $this->runner()->run_all();

		$this->assertSame( ImportReport::LOCKED, $reports[0]->status );
	}

	public function test_one_broken_source_does_not_stop_the_others(): void {
		$this->given_sources( 'main', 'sports' );
		$this->importer->shouldReceive( 'run' )->andReturnUsing(
			function ( FeedSource $s ) {
				if ( 'main' === $s->id ) {
					throw new RuntimeException( 'Out of memory' );
				}
				return $this->report( $s->id );
			}
		);

		$reports = $this->runner()->run_all();

		$this->assertSame( ImportReport::FAILED, $reports[0]->status );
		$this->assertStringContainsString( 'Out of memory', $reports[0]->messages[0] );
		$this->assertSame( ImportReport::IMPORTED, $reports[1]->status );
	}

	public function test_lock_is_released_even_if_listing_sources_fails(): void {
		Functions\when( 'get_option' )->alias(
			static function () {
				throw new RuntimeException( 'Database gone' );
			}
		);
		$this->lock->shouldReceive( 'release' )->once();

		$this->expectException( RuntimeException::class );

		$this->runner()->run_all();
	}

	public function test_only_imports_the_requested_source(): void {
		$this->given_sources( 'main', 'sports' );
		$this->importer->shouldReceive( 'run' )->once()->with( Mockery::on( static fn( $s ) => 'sports' === $s->id ), true, false )->andReturn( $this->report( 'sports' ) );

		$reports = $this->runner()->run_all( true, false, 'sports' );

		$this->assertCount( 1, $reports );
	}

	public function test_unknown_source_is_reported(): void {
		$this->given_sources( 'main' );
		$this->importer->shouldNotReceive( 'run' );

		$reports = $this->runner()->run_all( false, false, 'nope' );

		$this->assertSame( ImportReport::FAILED, $reports[0]->status );
		$this->assertStringContainsString( 'No feed source', $reports[0]->messages[0] );
	}

	private function runner(): ImportRunner {
		return new ImportRunner( $this->importer, new FeedSourceRegistry(), $this->lock );
	}

	private function given_sources( string ...$ids ): void {
		foreach ( $ids as $id ) {
			( new FeedSourceRegistry() )->save( new FeedSource( $id, 'https://' . $id . '.edu/feed.ics', 'ical' ) );
		}
	}

	private function report( string $source_id ): ImportReport {
		return new ImportReport( $source_id, ImportReport::IMPORTED );
	}
}
