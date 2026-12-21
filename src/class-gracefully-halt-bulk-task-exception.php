<?php
/**
 * Alley\WP_Bulk_Task: Gracefully_Halt_Bulk_Task_Exception class
 *
 * @package alleyinteractive/wp-bulk-task
 */

declare(strict_types=1);

namespace Alley\WP_Bulk_Task;

use Exception;

/**
 * Thrown by a bulk task callable to halt the run gracefully.
 *
 * The run loop stops, the cursor is persisted at the item the callable was
 * handling (which counts as processed), the bulk task is torn down as usual
 * (including `after_run()`), and a later run resumes right after that item.
 *
 * @see Bulk_Task::was_halted()
 *
 * @package alleyinteractive/wp-bulk-task
 */
class Gracefully_Halt_Bulk_Task_Exception extends Exception {}
