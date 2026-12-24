<?php
/**
 * Alley\WP_Bulk_Task Tests: Test_Post_Bulk_Task class
 *
 * @package alleyinteractive/wp-bulk-task
 */

namespace Alley\WP_Bulk_Task\Tests;

use Alley\WP_Bulk_Task\Bulk_Task;
use Alley\WP_Bulk_Task\Gracefully_Halt_Bulk_Task_Exception;
use Mantle\Testing\Concerns\Refresh_Database;
use Mantle\Testkit\Test_Case;

use WP_Post;

/**
 * Tests for the Test_Post_Bulk_Task class.
 *
 * @package alleyinteractive/wp-bulk-task
 */
class TestPostBulkTask extends Test_Case {

	/**
	 * Stores an array of created post IDs used in tests.
	 *
	 * @var int[]
	 */
	private array $post_ids;

	/**
	 * Actions to be taken before each function in this class is run.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->post_ids = [
			self::factory()->post->create(
				[
					'post_content' => 'apple',
					'post_type'    => 'post',
				]
			),
			self::factory()->post->create(
				[
					'post_content' => 'apple',
					'post_type'    => 'page',
				]
			),
		];
	}

	/**
	 * Tests the run function on a filtered set of posts.
	 */
	public function test_filtered_run(): void {
		( new Bulk_Task( 'test_filtered_run' ) )->run(
			[
				'post_type' => 'post',
			],
			function ( WP_Post $post ): void {
				$post->post_content = str_replace( 'apple', 'banana', $post->post_content );
				wp_update_post( $post );
			}
		);

		$this->assertEquals( 'banana', get_post( $this->post_ids[0] )->post_content );
		$this->assertEquals( 'apple', get_post( $this->post_ids[1] )->post_content );
	}

	/**
	 * Tests the run function on a full set of posts.
	 */
	public function test_full_run(): void {
		( new Bulk_Task( 'test_run' ) )->run(
			[],
			function ( WP_Post $post ): void {
				$post->post_content = str_replace( 'apple', 'banana', $post->post_content );
				wp_update_post( $post );
			}
		);

		$this->assertEquals( 'banana', get_post( $this->post_ids[0] )->post_content );
		$this->assertEquals( 'banana', get_post( $this->post_ids[1] )->post_content );
	}

	/**
	 * Tests the resume function based on the cursor position in the database.
	 */
	public function test_resumed_run(): void {
		$bulk_task = new Bulk_Task( 'test_resumed_run' );
		$bulk_task->cursor->set( $this->post_ids[0] );
		$bulk_task->run(
			[],
			function ( WP_Post $post ): void {
				$post->post_content = str_replace( 'apple', 'banana', $post->post_content );
				wp_update_post( $post );
			}
		);

		$this->assertEquals( 'apple', get_post( $this->post_ids[0] )->post_content );
		$this->assertEquals( 'banana', get_post( $this->post_ids[1] )->post_content );
	}

	/**
	 * Tests getting the current query object.
	 *
	 * @throws \Exception Thrown when invalid callback is used.
	 */
	public function test_get_query(): void {
		$query = null;

		( new Bulk_Task( 'test_query_run' ) )->run(
			[],
			function ( $_, $__, $post_query ) use ( &$query ): void {
				$query = $post_query;
			}
		);

		$this->assertInstanceOf( 'WP_Query', $query );
	}

	/**
	 * Test custom after batch callback.
	 *
	 * @throws \Exception Thrown when invalid callback is used.
	 */
	public function test_custom_after_batch_callback(): void {
		self::factory()->post->create_many(
			200,
			[ 'post_type' => 'post' ]
		);

		$post_ids = [];

		( new Bulk_Task( 'test_custom_after_batch_callback' ) )->run(
			[ 'post_type' => 'post' ],
			function ( WP_Post $post ) use ( &$post_ids ): void {
				$post_ids[] = $post->ID;
			},
			'wp_post',
			function ( array $context ) use ( &$post_ids ): void {
				// Reset the post IDs after the batch is processed.
				if ( 100 < $context['min_id'] ) {
					$post_ids = [];
				}
			},
		);

		$this->assertEmpty( $post_ids, 'Post IDs should be reset with the custom after batch callback.' );
	}

	/**
	 * Tests that throwing the halt exception stops the run, persists the cursor
	 * at the last processed post, tears the task down, and can be resumed.
	 */
	public function test_halt_persists_cursor_and_resumes(): void {
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_halt_run', $progress );
		$processed = [];

		$bulk_task->run(
			[],
			function ( WP_Post $post ) use ( &$processed ): void {
				$processed[] = $post->ID;

				// The post that throws counts as processed.
				if ( $this->post_ids[0] === $post->ID ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			}
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertSame( $this->post_ids[0], end( $processed ) );
		$this->assertNotContains( $this->post_ids[1], $processed );
		$this->assertSame( $this->post_ids[0], $bulk_task->cursor->get() );

		// `after_run()` fired, and the query filters were removed.
		$this->assertSame( 1, $progress->finished );
		$this->assertFalse( has_filter( 'posts_where', [ $bulk_task, 'filter__posts_where' ] ) );
		$this->assertFalse( has_filter( 'ep_skip_query_integration', '__return_true' ) );

		// A later run resumes right after the last processed post.
		$resumed    = new Bulk_Task( 'test_halt_run' );
		$processed2 = [];

		$resumed->run(
			[],
			function ( WP_Post $post ) use ( &$processed2 ): void {
				$processed2[] = $post->ID;
			}
		);

		$this->assertFalse( $resumed->was_halted() );
		$this->assertSame( [ $this->post_ids[1] ], $processed2 );
	}

	/**
	 * Tests halting in a later batch, not only within the first one.
	 */
	public function test_halt_in_a_later_batch(): void {
		$this->post_ids[] = self::factory()->post->create();

		$bulk_task = new Bulk_Task( 'test_halt_batches' );
		$processed = [];

		$bulk_task->run(
			[ 'posts_per_page' => 1 ],
			function ( WP_Post $post ) use ( &$processed ): void {
				$processed[] = $post->ID;

				if ( $this->post_ids[1] === $post->ID ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			}
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertSame( $this->post_ids[1], end( $processed ) );
		$this->assertSame( $this->post_ids[1], $bulk_task->cursor->get() );

		$resumed   = new Bulk_Task( 'test_halt_batches' );
		$remaining = [];

		$resumed->run(
			[ 'posts_per_page' => 1 ],
			function ( WP_Post $post ) use ( &$remaining ): void {
				$remaining[] = $post->ID;
			}
		);

		$this->assertSame( [ $this->post_ids[2] ], $remaining );
	}

	/**
	 * Tests that returning false from the callable does not halt the run.
	 */
	public function test_returning_false_does_not_halt(): void {
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_return_false', $progress );
		$processed = [];

		$bulk_task->run(
			[],
			function ( WP_Post $post ) use ( &$processed ): bool {
				$processed[] = $post->ID;

				return false;
			}
		);

		$this->assertFalse( $bulk_task->was_halted() );
		$this->assertContains( $this->post_ids[0], $processed );
		$this->assertContains( $this->post_ids[1], $processed );
		$this->assertSame( $this->post_ids[1], $bulk_task->cursor->get() );
		$this->assertSame( 1, $progress->finished );
	}

	/**
	 * Tests that other exceptions are not swallowed by the halt handling.
	 */
	public function test_other_exceptions_propagate(): void {
		$this->expectException( \RuntimeException::class );

		( new Bulk_Task( 'test_other_exception' ) )->run(
			[],
			function (): void {
				throw new \RuntimeException( 'Boom' );
			}
		);
	}

	/**
	 * Tests halting on the very last post: the run is reported as halted and a
	 * later run has nothing left to do.
	 */
	public function test_halt_on_the_last_item(): void {
		$bulk_task = new Bulk_Task( 'test_halt_last' );

		$bulk_task->run(
			[],
			function ( WP_Post $post ): void {
				if ( $this->post_ids[1] === $post->ID ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			}
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertSame( $this->post_ids[1], $bulk_task->cursor->get() );

		$resumed   = new Bulk_Task( 'test_halt_last' );
		$processed = [];

		$resumed->run(
			[],
			function ( WP_Post $post ) use ( &$processed ): void {
				$processed[] = $post->ID;
			}
		);

		$this->assertFalse( $resumed->was_halted() );
		$this->assertSame( [], $processed );
	}

	/**
	 * Tests that the callable still receives the item, its key, and the query,
	 * and that a callable may still declare the item by reference.
	 */
	public function test_callable_arguments_are_unchanged(): void {
		$keys    = [];
		$queries = [];

		( new Bulk_Task( 'test_callable_args' ) )->run(
			[],
			function ( &$post, $key, $query ) use ( &$keys, &$queries ): void {
				$keys[]    = $key;
				$queries[] = $query;
			}
		);

		$this->assertSame( range( 0, count( $keys ) - 1 ), $keys );
		$this->assertContainsOnlyInstancesOf( 'WP_Query', $queries );
	}

	/**
	 * Tests that a halt is not remembered by a run that does not start.
	 */
	public function test_halted_state_resets_for_unsupported_object_type(): void {
		$bulk_task = new Bulk_Task( 'test_halt_reset' );

		$bulk_task->run(
			[],
			function (): void {
				throw new Gracefully_Halt_Bulk_Task_Exception();
			}
		);

		$this->assertTrue( $bulk_task->was_halted() );

		// Unsupported object types throw on 2.x, but the halted state is already reset.
		try {
			$bulk_task->run( [], fn () => null, 'unsupported' );
		} catch ( \Exception $e ) {
			$this->assertSame( 'Invalid method callback.', $e->getMessage() );
		}

		$this->assertFalse( $bulk_task->was_halted() );
	}
}
