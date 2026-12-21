<?php
/**
 * Alley\WP_Bulk_Task Tests: SpyProgress class
 *
 * @package alleyinteractive/wp-bulk-task
 */

declare(strict_types=1);

namespace Alley\WP_Bulk_Task\Tests;

use Alley\WP_Bulk_Task\Progress\Progress;

/**
 * A progress object that records how it was driven, so tests can assert that
 * the bulk task lifecycle (including `after_run()`) ran.
 *
 * @package alleyinteractive/wp-bulk-task
 */
class SpyProgress implements Progress {
	/**
	 * The last value passed to `set_current()`.
	 *
	 * @var int|null
	 */
	public ?int $current = null;

	/**
	 * The number of times `set_finished()` was called.
	 *
	 * @var int
	 */
	public int $finished = 0;

	/**
	 * Record the current position.
	 *
	 * @param int $current Current position.
	 */
	public function set_current( int $current ): void {
		$this->current = $current;
	}

	/**
	 * Record that the task finished.
	 */
	public function set_finished(): void {
		++$this->finished;
	}

	/**
	 * Ignore the total.
	 *
	 * @param int $total Total.
	 */
	public function set_total( int $total ): void {}
}
