<?php
/**
 * Tests for the Schema class.
 *
 * @package CampusHub
 */

namespace CampusHub\Tests\Unit\Database;

use Brain\Monkey;
use Brain\Monkey\Functions;
use CampusHub\Database\Schema;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_sql_uses_table_prefix(): void {
		$sql = ( new Schema( new \wpdb() ) )->sql()[0];

		$this->assertStringContainsString( 'CREATE TABLE wp_campushub_occurrences', $sql );
	}

	public function test_sql_follows_dbdelta_format(): void {
		$sql = ( new Schema( new \wpdb() ) )->sql()[0];

		$this->assertStringContainsString( 'PRIMARY KEY  (id)', $sql, 'dbDelta needs two spaces after PRIMARY KEY' );
		$this->assertStringNotContainsString( 'INDEX', $sql, 'dbDelta needs KEY, not INDEX' );
	}

	public function test_sql_has_index_for_date_range_queries(): void {
		$sql = ( new Schema( new \wpdb() ) )->sql()[0];

		$this->assertStringContainsString( 'KEY status_starts (status,starts_at)', $sql );
	}

	public function test_rsvps_table_prevents_duplicate_rsvps(): void {
		$sql = ( new Schema( new \wpdb() ) )->sql()[1];

		$this->assertStringContainsString( 'CREATE TABLE wp_campushub_rsvps', $sql );
		$this->assertStringContainsString( 'UNIQUE KEY occ_user (occurrence_id,user_id)', $sql );
	}

	public function test_feed_items_table_maps_each_feed_uid_to_one_event(): void {
		$sql = ( new Schema( new \wpdb() ) )->sql()[2];

		$this->assertStringContainsString( 'CREATE TABLE wp_campushub_feed_items', $sql );
		$this->assertStringContainsString( 'UNIQUE KEY src_uid (source_id,external_uid)', $sql );
		$this->assertStringContainsString( 'content_hash char(64)', $sql );
	}

	public function test_auth_log_table_is_indexed_for_per_client_lookups(): void {
		$sql = ( new Schema( new \wpdb() ) )->sql()[3];

		$this->assertStringContainsString( 'CREATE TABLE wp_campushub_auth_log', $sql );
		$this->assertStringContainsString( 'KEY client_created (client,created_at)', $sql );
	}

	public function test_install_runs_dbdelta_and_saves_version(): void {
		Functions\expect( 'dbDelta' )->once();
		Functions\expect( 'update_option' )
			->once()
			->with( 'campushub_db_version', Schema::DB_VERSION, false );

		( new Schema( new \wpdb() ) )->install();
	}
}
