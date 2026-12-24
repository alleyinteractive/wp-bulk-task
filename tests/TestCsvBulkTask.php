<?php
/**
 * Alley\WP_Bulk_Task Tests: Test_CSV_Bulk_Task class
 *
 * @package alleyinteractive/wp-bulk-task
 */

declare(strict_types=1);

namespace Alley\WP_Bulk_Task\Tests;

use Alley\WP_Bulk_Task\Bulk_Task;
use Alley\WP_Bulk_Task\Gracefully_Halt_Bulk_Task_Exception;
use Mantle\Testing\Concerns\Refresh_Database;
use Mantle\Testkit\Test_Case;

/**
 * Tests for the Test_CSV_Bulk_Task class.
 *
 * @package alleyinteractive/wp-bulk-task
 */
class TestCsvBulkTask extends Test_Case {

	/**
	 * The CSV file path.
	 *
	 * @var string
	 */
	private string $csv;

	/**
	 * Actions to be taken before each function in this class is run.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->csv = __DIR__ . '/csv-test.csv';
	}

	/**
	 * Test the run function on a invalid CSV file.
	 */
	public function test_invalid_csv(): void {
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'The CSV file does not exist or is not readable.' );

		( new Bulk_Task( 'test_invalid_csv' ) )->run(
			[ 'csv' => 'invalid.csv' ],
			function (): void {},
			'csv'
		);
	}

	/**
	 * Tests the run function on a valid CSV file.
	 */
	public function test_full_run(): void {
		( new Bulk_Task( 'test_run' ) )->run(
			[ 'csv' => $this->csv ],
			function ( $row ): void {
				self::factory()->post->create( [ 'post_title' => $row[1] ] );
			},
			'csv'
		);

		$posts = get_posts(); // @phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts
		$this->assertCount( 5, $posts );
		$this->assertEquals( 'Hello', $posts[0]->post_title );
		$this->assertEquals( 'Hiii', $posts[1]->post_title );
		$this->assertEquals( 'Hi', $posts[2]->post_title );
	}

	/**
	 * Tests the resume function based on the cursor position on the CSV file.
	 */
	public function test_resumed_run(): void {
		$rows = [];

		$bulk_task = new Bulk_Task( 'test_resumed_run' );
		$bulk_task->cursor->set( 4 );
		$bulk_task->run(
			[ 'csv' => $this->csv ],
			function ( $row ) use ( &$rows ): void {
				$rows[] = $row;
				self::factory()->post->create( [ 'post_title' => $row[1] ] );
			},
			'csv'
		);

		$this->assertCount( 1, $rows );
		$this->assertEquals( 05, $rows[0][0] );
		$this->assertEquals( 'Hello', $rows[0][1] );

		$posts = get_posts(); // @phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts
		$this->assertCount( 1, $posts );
		$this->assertEquals( 'Hello', $posts[0]->post_title );
	}

	/**
	 * Test custom after batch callback.
	 *
	 * @throws \Exception Thrown when invalid callback is used.
	 */
	public function test_custom_after_batch_callback(): void {
		( new Bulk_Task( 'test_run' ) )->run(
			[ 'csv' => $this->csv ],
			function ( $row ): void {
				self::factory()->post->create( [ 'post_title' => $row[1] ] );
			},
			'csv',
			function (): void {
				self::factory()->post->create( [ 'post_title' => 'after-callback-post' ] );
			}
		);

		$posts = get_posts(); // @phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts
		$this->assertCount( 5, $posts );
		$this->assertEquals( 'after-callback-post', $posts[0]->post_title );
		$this->assertEquals( 'Hello', $posts[1]->post_title );
	}

	/**
	 * Tests that throwing the halt exception stops the run, persists the cursor
	 * after the last processed row, tears the task down, and can be resumed.
	 */
	public function test_halt_persists_cursor_and_resumes(): void {
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_halt_csv_run', $progress );
		$lines     = [];

		$bulk_task->run(
			[ 'csv' => $this->csv ],
			function ( $row, $line ) use ( &$lines ): void {
				$lines[] = $line;

				// The row that throws counts as processed.
				if ( 1 === $line ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			},
			'csv'
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertSame( [ 0, 1 ], $lines );

		// For CSV files the cursor is the next line to process.
		$this->assertSame( 2, $bulk_task->cursor->get() );

		// `after_run()` fired.
		$this->assertSame( 1, $progress->finished );

		// A later run resumes right after the last processed row.
		$resumed = new Bulk_Task( 'test_halt_csv_run' );
		$lines2  = [];

		$resumed->run(
			[ 'csv' => $this->csv ],
			function ( $row, $line ) use ( &$lines2 ): void {
				$lines2[] = $line;
			},
			'csv'
		);

		$this->assertFalse( $resumed->was_halted() );
		$this->assertSame( [ 2, 3, 4 ], $lines2 );
	}

	/**
	 * Tests that returning false from the callable does not halt the run.
	 */
	public function test_returning_false_does_not_halt(): void {
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_csv_return_false', $progress );
		$lines     = [];

		$bulk_task->run(
			[ 'csv' => $this->csv ],
			function ( $row, $line ) use ( &$lines ): bool {
				$lines[] = $line;

				return false;
			},
			'csv'
		);

		$this->assertFalse( $bulk_task->was_halted() );
		$this->assertSame( [ 0, 1, 2, 3, 4 ], $lines );
		$this->assertSame( 1, $progress->finished );
	}
}
