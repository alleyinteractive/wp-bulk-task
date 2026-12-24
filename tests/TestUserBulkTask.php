<?php
/**
 * Alley\WP_Bulk_Task Tests: Test_User_Bulk_Task class
 *
 * @package alleyinteractive/wp-bulk-task
 */

declare(strict_types=1);

namespace Alley\WP_Bulk_Task\Tests;

use Alley\WP_Bulk_Task\Bulk_Task;
use Alley\WP_Bulk_Task\Gracefully_Halt_Bulk_Task_Exception;
use Mantle\Testing\Concerns\Refresh_Database;
use Mantle\Testkit\Test_Case;
use WP_User;

/**
 * Tests for the Test_User_Bulk_Task class.
 *
 * @package alleyinteractive/wp-bulk-task
 */
class TestUserBulkTask extends Test_Case {

	/**
	 * Stores an array of created user IDs used in tests.
	 *
	 * @var int[]
	 */
	private array $user_ids;

	/**
	 * Actions to be taken before each function in this class is run.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->user_ids = [
			self::factory()->user->create(
				[
					'user_login' => 'john',
					'role'       => 'contributor',
				]
			),
			self::factory()->user->create(
				[
					'user_login' => 'mattrew',
					'role'       => 'contributor',
				]
			),
		];
	}

	/**
	 * Tests the run function on a filtered set of users.
	 */
	public function test_filtered_run(): void {
		( new Bulk_Task( 'test_filtered_user_run' ) )->run(
			[
				'role' => 'contributor',
			],
			function ( $user ): void {
				$user->set_role( 'editor' );
			},
			'wp_user'
		);

		$this->assertEquals( [ 'editor' ], get_user_by( 'ID', $this->user_ids[0] )->roles );
		$this->assertEquals( [ 'editor' ], get_user_by( 'ID', $this->user_ids[1] )->roles );
	}

	/**
	 * Tests the run function on a full set of users.
	 */
	public function test_full_run(): void {
		( new Bulk_Task( 'test_user_run' ) )->run(
			[],
			function ( WP_User $user ): void {
				$user->set_role( 'editor' );
			},
			'wp_user'
		);

		$this->assertEquals( [ 'editor' ], get_user_by( 'ID', $this->user_ids[0] )->roles );
		$this->assertEquals( [ 'editor' ], get_user_by( 'ID', $this->user_ids[1] )->roles );
	}

	/**
	 * Tests the resume function based on the cursor position in the database.
	 */
	public function test_resumed_run(): void {
		$bulk_task = new Bulk_Task( 'test_resumed_run' );
		$bulk_task->cursor->set( $this->user_ids[0] );
		$bulk_task->run(
			[],
			function ( WP_User $user ): void {
				$user->set_role( 'editor' );
			},
			'wp_user'
		);

		$this->assertEquals( [ 'contributor' ], get_user_by( 'ID', $this->user_ids[0] )->roles );
		$this->assertEquals( [ 'editor' ], get_user_by( 'ID', $this->user_ids[1] )->roles );
	}

	/**
	 * Tests getting the current query object.
	 */
	public function test_get_query(): void {
		$query = null;

		( new Bulk_Task( 'test_query_run' ) )->run(
			[],
			function ( $_, $__, $user_query ) use ( &$query ): void {
				$query = $user_query;
			},
			'wp_user'
		);

		$this->assertInstanceOf( 'WP_User_Query', $query );
	}

	/**
	 * Test custom after batch callback.
	 *
	 * @throws \Exception Thrown when invalid callback is used.
	 */
	public function test_custom_after_batch_callback(): void {
		( new Bulk_Task( 'test_custom_after_batch_callback' ) )->run(
			[],
			function ( WP_User $user ): void {
				$user->set_role( 'editor' );
			},
			'wp_user',
			function (): void {
				// Revert the first user's role back to contributor.
				( new WP_User( $this->user_ids[0] ) )->set_role( 'contributor' );
			}
		);

		$this->assertEquals( [ 'contributor' ], get_user_by( 'ID', $this->user_ids[0] )->roles );
		$this->assertEquals( [ 'editor' ], get_user_by( 'ID', $this->user_ids[1] )->roles );
	}

	/**
	 * Tests that throwing the halt exception stops the run, persists the cursor
	 * at the last processed user, tears the task down, and can be resumed.
	 */
	public function test_halt_persists_cursor_and_resumes(): void {
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_halt_user_run', $progress );
		$processed = [];

		$bulk_task->run(
			[],
			function ( WP_User $user ) use ( &$processed ): void {
				$processed[] = $user->ID;

				// The user that throws counts as processed.
				if ( $this->user_ids[0] === $user->ID ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			},
			'wp_user'
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertSame( $this->user_ids[0], end( $processed ) );
		$this->assertNotContains( $this->user_ids[1], $processed );
		$this->assertSame( $this->user_ids[0], $bulk_task->cursor->get() );

		// `after_run()` fired, and the query action was removed.
		$this->assertSame( 1, $progress->finished );
		$this->assertFalse( has_action( 'pre_user_query', [ $bulk_task, 'filter__users_where' ] ) );

		// A later run resumes right after the last processed user.
		$resumed    = new Bulk_Task( 'test_halt_user_run' );
		$processed2 = [];

		$resumed->run(
			[],
			function ( WP_User $user ) use ( &$processed2 ): void {
				$processed2[] = $user->ID;
			},
			'wp_user'
		);

		$this->assertFalse( $resumed->was_halted() );
		$this->assertSame( [ $this->user_ids[1] ], $processed2 );
	}

	/**
	 * Tests that returning false from the callable does not halt the run.
	 */
	public function test_returning_false_does_not_halt(): void {
		$progress  = new SpyProgress();
		$bulk_task = new Bulk_Task( 'test_user_return_false', $progress );
		$processed = [];

		$bulk_task->run(
			[],
			function ( WP_User $user ) use ( &$processed ): bool {
				$processed[] = $user->ID;

				return false;
			},
			'wp_user'
		);

		$this->assertFalse( $bulk_task->was_halted() );
		$this->assertContains( $this->user_ids[0], $processed );
		$this->assertContains( $this->user_ids[1], $processed );
		$this->assertSame( $this->user_ids[1], $bulk_task->cursor->get() );
		$this->assertSame( 1, $progress->finished );
	}

	/**
	 * Tests halting in a later batch, not only within the first one.
	 */
	public function test_halt_in_a_later_batch(): void {
		$bulk_task = new Bulk_Task( 'test_halt_user_batches' );
		$processed = [];

		$bulk_task->run(
			[ 'number' => 1 ],
			function ( WP_User $user ) use ( &$processed ): void {
				$processed[] = $user->ID;

				if ( $this->user_ids[0] === $user->ID ) {
					throw new Gracefully_Halt_Bulk_Task_Exception();
				}
			},
			'wp_user'
		);

		$this->assertTrue( $bulk_task->was_halted() );
		$this->assertSame( $this->user_ids[0], end( $processed ) );
		$this->assertSame( $this->user_ids[0], $bulk_task->cursor->get() );

		$resumed   = new Bulk_Task( 'test_halt_user_batches' );
		$remaining = [];

		$resumed->run(
			[ 'number' => 1 ],
			function ( WP_User $user ) use ( &$remaining ): void {
				$remaining[] = $user->ID;
			},
			'wp_user'
		);

		$this->assertSame( [ $this->user_ids[1] ], $remaining );
	}
}
