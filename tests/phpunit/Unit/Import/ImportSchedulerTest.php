<?php
/**
 * Tests for the ImportScheduler and Cli\Output classes.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Import;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Cli\Output;
use CampusHub\Contracts\Importer;
use CampusHub\Contracts\Lock;
use CampusHub\Import\FeedSource;
use CampusHub\Import\FeedSourceRegistry;
use CampusHub\Import\ImportReport;
use CampusHub\Import\ImportRunner;
use CampusHub\Import\ImportScheduler;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class ImportSchedulerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Fake importer.
	 *
	 * @var Importer&Mockery\MockInterface
	 */
	private $importer;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->importer = Mockery::mock( Importer::class );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'get_option' )->justReturn(
			array(
				'main' => array(
					'id'     => 'main',
					'url'    => 'https://a.edu/feed.ics',
					'format' => 'ical',
				),
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_schedules_hourly_when_not_scheduled(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->once()->with( Mockery::type( 'int' ), 'hourly', 'campushub_import_events' );

		$this->scheduler()->ensure_scheduled();
	}

	public function test_does_not_schedule_twice(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( 1800000000 );
		Functions\expect( 'wp_schedule_event' )->never();

		$this->scheduler()->ensure_scheduled();
	}

	public function test_unschedule_clears_the_hook(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( 'campushub_import_events' );

		ImportScheduler::unschedule();
	}

	public function test_failed_runs_are_logged_on_one_line(): void {
		$this->importer->shouldReceive( 'run' )->andReturn(
			new ImportReport( 'main', ImportReport::FAILED, messages: array( "Feed returned HTTP 500.\nFAKE: everything is fine" ) )
		);

		$log = $this->capture_error_log( fn() => $this->scheduler()->run() );

		$this->assertStringContainsString( 'CampusHub import "main" failed: Feed returned HTTP 500. FAKE: everything is fine', $log );
		$this->assertSame( 1, substr_count( trim( $log ), "\n" ) + 1, 'A newline in feed text must not start a new log line.' );
	}

	public function test_successful_runs_are_not_logged(): void {
		$this->importer->shouldReceive( 'run' )->andReturn( new ImportReport( 'main', ImportReport::IMPORTED, created: 3 ) );

		$this->assertSame( '', $this->capture_error_log( fn() => $this->scheduler()->run() ) );
	}

	public function test_output_clean_removes_terminal_escape_codes(): void {
		// ESC becomes a space, so "[31m" is left as harmless visible text; "\r\n" collapses to one space.
		$this->assertSame( 'Talk  [31mred Success: fake', Output::clean( "Talk \e[31mred\r\nSuccess: fake" ) );
	}

	private function scheduler(): ImportScheduler {
		$lock = Mockery::mock( Lock::class );
		$lock->shouldReceive( 'acquire' )->andReturn( true );
		$lock->shouldReceive( 'release' );

		return new ImportScheduler( new ImportRunner( $this->importer, new FeedSourceRegistry(), $lock ) );
	}

	private function capture_error_log( callable $callback ): string {
		$file     = tempnam( sys_get_temp_dir(), 'log' );
		$previous = ini_set( 'error_log', $file ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Test-only redirect of error_log().

		try {
			$callback();
		} finally {
			ini_set( 'error_log', (string) $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore test setting.
		}

		$contents = (string) file_get_contents( $file );
		unlink( $file );

		return preg_replace( '/^\[[^\]]+\] /m', '', $contents );
	}
}
