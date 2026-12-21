<?php
/**
 * Alley\WP_Bulk_Task Tests: Test_Term_Bulk_Task class
 *
 * @package alleyinteractive/wp-bulk-task
 */

namespace Alley\WP_Bulk_Task\Tests;

use Alley\WP_Bulk_Task\Bulk_Task;
use Alley\WP_Bulk_Task\Gracefully_Halt_Bulk_Task_Exception;
use Mantle\Testing\Concerns\Refresh_Database;
use Mantle\Testkit\Test_Case;
use WP_Term;

/**
 * Tests for the Test_Term_Bulk_Task class.
 *
 * @package alleyinteractive/wp-bulk-task
 */
class TestTermBulkTask extends Test_Case {

	/**
	 * Stores an array of created term IDs used in tests.
	 *
	 * @var int[]
	 */
	private array $term_ids;

	/**
	 * Actions to be taken before each function in this class is run.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->term_ids = [
			self::factory()->category->create(
				[
					'name' => 'apple',
				]
			),
			self::factory()->tag->create(
				[
					'name' => 'apple',
				]
			),
		];
	}

	/**
	 * Tests the run function on a filtered set of terms.
	 */
	public function test_filtered_run(): void {
		( new Bulk_Task( 'test_filtered_term_run' ) )->run(
			[
				'taxonomy'   => 'category',
				'hide_empty' => false,
			],
			function ( WP_Term $term ): void {
				wp_update_term( $term->term_id, $term->taxonomy, [ 'name' => 'banana' ] );
			},
			'wp_term'
		);

		$this->assertEquals( 'banana', get_term( $this->term_ids[0] )->name );
	}

	/**
	 * Tests the run function on a full set of terms.
	 */
	public function test_full_run(): void {
		( new Bulk_Task( 'test_term_run' ) )->run(
			[
				'taxonomy'   => [ 'category', 'post_tag' ],
				'hide_empty' => false,
			],
			function ( WP_Term $term ): void {
				wp_update_term( $term->term_id, $term->taxonomy, [ 'name' => 'banana' ] );
			},
			'wp_term'
		);

		$this->assertEquals( 'banana', get_term( $this->term_ids[0] )->name );
		$this->assertEquals( 'banana', get_term( $this->term_ids[1] )->name );
	}

	/**
	 * Tests the resume function based on the cursor position in the database.
	 */
	public function test_resumed_run(): void {
		$bulk_task = new Bulk_Task( 'test_resumed_run' );
		$bulk_task->cursor->set( $this->term_ids[0] );
		$bulk_task->run(
			[
				'taxonomy'   => [ 'category', 'post_tag' ],
				'hide_empty' => false,
			],
			function ( WP_Term $term ): void {
				wp_update_term( $term->term_id, $term->taxonomy, [ 'name' => 'banana' ] );
			},
			'wp_term'
		);

		$this->assertEquals( 'apple', get_term( $this->term_ids[0] )->name );
		$this->assertEquals( 'banana', get_term( $this->term_ids[1] )->name );
	}

	/**
	 * Tests getting the current query object.
	 */
	public function test_get_query(): void {
		$query = null;

		( new Bulk_Task( 'test_query_run' ) )->run(
			[
				'taxonomy'   => [ 'category', 'post_tag' ],
				'hide_empty' => false,
			],
			function ( $_, $__, $term_query ) use ( &$query ): void {
				$query = $term_query;
			},
			'wp_term'
		);

		$this->assertInstanceOf( 'WP_Term_Query', $query );
	}

	/**
	 * Test custom after batch callback.
	 *
	 * @throws \Exception Thrown when invalid callback is used.
	 */
	public function test_custom_after_batch_callback(): void {
		$term_ids = [];

		( new Bulk_Task( 'test_custom_after_batch_callback' ) )->run(
			[
				'taxonomy'   => [ 'category', 'post_tag' ],
				'hide_empty' => false,
			],
			function ( WP_Term $term ) use ( &$term_ids ): void {
				wp_update_term( $term->term_id, $term->taxonomy, [ 'name' => 'banana' ] );
				$term_ids[] = $term->term_id;
			},
			'wp_term',
			function () use ( &$term_ids ): void {
				$term_ids   = [];
				$term_ids[] = array_pop( $term_ids );
			}
		);

		$this->assertEquals( 'banana', get_term( $this->term_ids[0] )->name );
		$this->assertEquals( 'banana', get_term( $this->term_ids[1] )->name );
		$this->assertCount( 1, $term_ids );
	}

	/**
	 * Tests that throwing the halt exception stops the run, persists the cursor
	 * at the last processed term, tears the task down, and can be resumed.
	 */
	public function test_halt_persists_cursor_and_resumes(): void {
		$args      = [
			'taxonomy'   => [ 'category', 'post_tag' ],
			'hide_empty' => false,
		];
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_halt_term_run', $progress );
		$processed = [];

		$bulk_task->run(
			$args,
			function ( WP_Term $term ) use ( &$processed ): void {
				$processed[] = $term->term_id;

				// The term that throws counts as processed.
				if ( $this->term_ids[0] === $term->term_id ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			},
			'wp_term'
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertSame( $this->term_ids[0], end( $processed ) );
		$this->assertNotContains( $this->term_ids[1], $processed );
		$this->assertSame( (int) get_term( $this->term_ids[0] )->term_taxonomy_id, $bulk_task->cursor->get() );

		// `after_run()` fired, and the query filter was removed.
		$this->assertSame( 1, $progress->finished );
		$this->assertFalse( has_filter( 'terms_clauses', [ $bulk_task, 'filter__terms_where' ] ) );

		// A later run resumes right after the last processed term.
		$resumed    = new Bulk_Task( 'test_halt_term_run' );
		$processed2 = [];

		$resumed->run(
			$args,
			function ( WP_Term $term ) use ( &$processed2 ): void {
				$processed2[] = $term->term_id;
			},
			'wp_term'
		);

		$this->assertFalse( $resumed->was_halted() );
		$this->assertSame( [ $this->term_ids[1] ], $processed2 );
	}

	/**
	 * Tests that returning false from the callable does not halt the run.
	 */
	public function test_returning_false_does_not_halt(): void {
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_term_return_false', $progress );
		$processed = [];

		$bulk_task->run(
			[
				'taxonomy'   => [ 'category', 'post_tag' ],
				'hide_empty' => false,
			],
			function ( WP_Term $term ) use ( &$processed ): bool {
				$processed[] = $term->term_id;

				return false;
			},
			'wp_term'
		);

		$this->assertFalse( $bulk_task->was_halted() );
		$this->assertContains( $this->term_ids[0], $processed );
		$this->assertContains( $this->term_ids[1], $processed );
		$this->assertSame( (int) get_term( $this->term_ids[1] )->term_taxonomy_id, $bulk_task->cursor->get() );
		$this->assertSame( 1, $progress->finished );
	}

	/**
	 * Tests that halting and resuming is exact when the order of term IDs and
	 * term taxonomy IDs differ: every term is processed exactly once.
	 */
	public function test_halt_and_resume_visit_every_term_once_when_id_orders_differ(): void {
		global $wpdb;

		// Make the term_taxonomy_id order the reverse of the term_id order.
		$wpdb->update( $wpdb->term_taxonomy, [ 'term_taxonomy_id' => 9001 ], [ 'term_id' => $this->term_ids[0] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->term_taxonomy, [ 'term_taxonomy_id' => 9000 ], [ 'term_id' => $this->term_ids[1] ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Drop cached term objects that still carry the old term_taxonomy_id.
		wp_cache_flush();

		$args = [
			'taxonomy'   => [ 'category', 'post_tag' ],
			'hide_empty' => false,
		];

		// The terms a full run visits.
		$expected = [];

		( new Bulk_Task( 'test_term_orders_full' ) )->run(
			$args,
			function ( WP_Term $term ) use ( &$expected ): void {
				$expected[] = $term->term_id;
			},
			'wp_term'
		);

		// Halt in the middle of the batch, then resume.
		$visited   = [];
		$bulk_task = new Bulk_Task( 'test_term_orders_halt' );

		$bulk_task->run(
			$args,
			function ( WP_Term $term ) use ( &$visited ): void {
				$visited[] = $term->term_id;

				if ( 2 === count( $visited ) ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			},
			'wp_term'
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertCount( 2, $visited );

		( new Bulk_Task( 'test_term_orders_halt' ) )->run(
			$args,
			function ( WP_Term $term ) use ( &$visited ): void {
				$visited[] = $term->term_id;
			},
			'wp_term'
		);

		$this->assertCount( count( $expected ), $visited );
		$this->assertEqualsCanonicalizing( $expected, $visited );
		$this->assertContains( $this->term_ids[0], $visited );
		$this->assertContains( $this->term_ids[1], $visited );
	}
}
