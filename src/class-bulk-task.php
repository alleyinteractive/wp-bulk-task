<?php
/**
 * Alley\WP_Bulk_Task: Bulk_Task class
 *
 * phpcs:disable Generic.Commenting.DocComment.MissingShort,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPressVIPMinimum.Variables.RestrictedVariables.user_meta__wpdb__users
 *
 * @phpstan-var \wpdb $wpdb WordPress database abstraction object.
 *
 * @package alleyinteractive/wp-bulk-task
 */

declare(strict_types=1);

namespace Alley\WP_Bulk_Task;

use Alley\WP_Bulk_Task\Progress\Progress;
use WP_Term;
use WP_Term_Query;
use WP_Query;
use WP_User;
use WP_User_Query;
use WP_Post;
use SplFileObject;
use Exception;
use wpdb;

/**
 * A class that provides performant bulk task functionality.
 *
 * @package alleyinteractive/wp-bulk-task
 */
class Bulk_Task {
	/**
	 * The cursor associated with this bulk task.
	 *
	 * @var Cursor\Cursor
	 */
	public Cursor\Cursor $cursor;

	/**
	 * Store the max post ID from the posts table so we know when we are done.
	 *
	 * @var int
	 */
	protected int $max_id;

	/**
	 * Store the last processed post ID for bulk task pagination.
	 *
	 * @var int
	 */
	protected int $min_id;

	/**
	 * Store the current query object for bulk tasks. Used when filtering the
	 * WHERE clause and the query object is not provided in the filter.
	 *
	 * @var object|WP_Query|WP_Term_Query|WP_User_Query
	 */
	protected object $query;

	/**
	 * Store the current query object hash for bulk tasks.
	 *
	 * @var string
	 */
	protected string $object_hash;

	/**
	 * Callback to execute after each batch is processed.
	 *
	 * @var null|callable
	 */
	protected $after_batch_callback = null;

	/**
	 * Whether the most recent run was halted by the callable throwing a
	 * Gracefully_Halt_Bulk_Task_Exception.
	 *
	 * @var bool
	 */
	private bool $halted = false;

	/**
	 * Constructor. Accepts a unique key, which is used to keep track of the
	 * cursor within the database.
	 *
	 * @param string             $key      A unique key for this bulk task, used to manage the cursor.
	 * @param Progress|null      $progress An object to handle progress updates as the task runs.
	 * @param Cursor\Cursor|null $cursor An optional cursor object to use for this task.
	 */
	public function __construct(
		public string $key,
		private ?Progress $progress = null,
		?Cursor\Cursor $cursor = null,
	) {
		$this->cursor = $cursor ?? new Cursor\Option_Cursor( $key );
	}

	/**
	 * Actions to be taken after a batch is processed. Calls the WordPress VIP
	 * helper functions if they exist, or falls back to a manual implementation if
	 * not.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 * @global WP_Object_Cache|\RedisCachePro\ObjectCaches\ObjectCacheInterface $wp_object_cache Object cache global instance.
	 *
	 * @link https://github.com/Automattic/vip-go-mu-plugins/blob/develop/vip-helpers/vip-caching.php
	 * @link https://github.com/Automattic/vip-go-mu-plugins/blob/develop/vip-helpers/vip-wp-cli.php
	 */
	protected function after_batch(): void {
		global $wp_object_cache;

		// Update cursor with the new min ID.
		$this->cursor->set( $this->min_id );

		// Reset query cache.
		if ( function_exists( 'vip_reset_db_query_log' ) ) {
			vip_reset_db_query_log();
		} else {
			/** @var wpdb $wpdb */
			global $wpdb;

			$wpdb->queries = [];
		}

		// Reset object cache.
		if ( function_exists( 'vip_reset_local_object_cache' ) ) {
			vip_reset_local_object_cache();
		} elseif (
			class_exists( '\RedisCachePro\ObjectCaches\ObjectCacheInterface' )
			&& $wp_object_cache instanceof \RedisCachePro\ObjectCaches\ObjectCacheInterface
			&& method_exists( $wp_object_cache, 'flush_runtime' )
		) {
			$wp_object_cache->flush_runtime();
		} elseif ( is_object( $wp_object_cache ) ) {

			if ( isset( $wp_object_cache->group_ops ) ) {
				$wp_object_cache->group_ops = [];
			}

			if ( isset( $wp_object_cache->memcache_debug ) ) {
				$wp_object_cache->memcache_debug = [];
			}

			if ( isset( $wp_object_cache->cache ) ) {
				$wp_object_cache->cache = [];
			}

			if ( method_exists( $wp_object_cache, '__remoteset' ) ) {
				$wp_object_cache->__remoteset();
			}
		}

		// Update progress.
		$this->progress?->set_current( $this->min_id );

		// Execute the after batch callback if provided.
		if ( is_callable( $this->after_batch_callback ) ) {
			call_user_func(
				$this->after_batch_callback,
				[
					'cursor' => $this->cursor,
					'min_id' => $this->min_id,
					'max_id' => $this->max_id,
				]
			);
		}
	}

	/**
	 * Whether the most recent run was halted early because the callable threw a
	 * Gracefully_Halt_Bulk_Task_Exception. Reset at the start of every run.
	 *
	 * A halt on the very last item still reports true, since the run ended
	 * because of the exception rather than by exhausting the objects.
	 */
	public function was_halted(): bool {
		return $this->halted;
	}

	/**
	 * Invoke the callable over every item in a batch of results, as array_walk()
	 * always did, and stop early if the callable throws a
	 * Gracefully_Halt_Bulk_Task_Exception.
	 *
	 * When halted, the item the callable was handling counts as processed and is
	 * returned so the caller can persist the cursor there. Any other exception
	 * propagates untouched.
	 *
	 * @template TItem
	 *
	 * @param array<TItem> $items    The batch of results (passed by reference, like array_walk()).
	 * @param callable     $callable Callback function to invoke for each item.
	 * @return TItem|null The item being processed when halted, otherwise null.
	 */
	private function walk_batch( array &$items, callable $callable ): mixed {
		$current = null;

		try {
			array_walk(
				$items,
				// Same arguments as before: the item, its key, and the query.
				function ( mixed &$item, mixed $key, mixed $query ) use ( $callable, &$current ): void {
					$current = $item;

					// call_user_func_array() keeps the callable's loose argument typing.
					call_user_func_array( $callable, [ &$item, $key, $query ] );
				},
				$this->query
			);
		} catch ( Gracefully_Halt_Bulk_Task_Exception ) {
			$this->halted = true;

			return $current;
		}

		return null;
	}

	/**
	 * Actions to take after a bulk task is run.
	 */
	protected function after_run(): void {
		if ( function_exists( 'wp_defer_term_counting' ) ) {
			wp_defer_term_counting( false );
		}

		$this->progress?->set_finished();
	}

	/**
	 * Actions to take before a bulk task is run.
	 */
	protected function before_run(): void {
		if ( function_exists( 'wp_defer_term_counting' ) ) {
			wp_defer_term_counting( true );
		}

		$this->progress?->set_total( $this->max_id );
	}

	/**
	 * Manipulate the WHERE clause of a bulk task post query to paginate by ID.
	 *
	 * This checks the object hash to ensure that we don't manipulate any other
	 * queries that might run during a bulk task.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param mixed $where The WHERE clause of the query.
	 * @param mixed $query The WP_Query instance (passed by reference).
	 *
	 * @return string WHERE clause with our pagination added.
	 */
	public function filter__posts_where( mixed $where, mixed $query ): string {

		if ( ! is_string( $where ) ) {
			$where = '';
		}

		// Bail early.
		if ( ! $query instanceof WP_Query ) {
			return $where;
		}

		if ( spl_object_hash( $query ) === $this->object_hash ) {
			/** @var wpdb $wpdb */
			global $wpdb;

			return sprintf(
				'AND %s.ID > %d %s',
				$wpdb->posts,
				$this->min_id,
				$where
			);
		}

		return $where;
	}

	/**
	 * Manipulate the WHERE clause of a bulk task term query to batch by
	 * term_taxonomy_id. We're using term_taxonomy_id rather than term_id because
	 * they're less likely to span very large ranges.
	 *
	 * This checks the object hash to ensure that we don't manipulate any other
	 * queries that might run during a bulk task.
	 *
	 * @param mixed $clauses Associative array of the clauses for the query.
	 * @return array<mixed> Associative array of the clauses for the query.
	 */
	public function filter__terms_where( mixed $clauses ): array {

		// Reset if not an array.
		if ( ! is_array( $clauses ) ) {
			$clauses = [];
		}

		if ( ! empty( $this->query ) && spl_object_hash( $this->query ) === $this->object_hash ) {

			if ( ! is_string( $clauses['where'] ) ) {
				$clauses['where'] = '';
			}

			$clauses['where'] .= sprintf(
				' AND tt.term_taxonomy_id > %d',
				$this->min_id
			);
		}

		return $clauses;
	}

	/**
	 * Manipulate the WHERE clause of a bulk task user query to paginate by ID.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param mixed $query Current instance of WP_User_Query (passed by reference).
	 */
	public function filter__users_where( mixed $query ): void {

		// Bail early.
		if ( ! $query instanceof WP_User_Query ) {
			return;
		}

		// Bail early.
		if ( spl_object_hash( $query ) !== $this->object_hash ) {
			return;
		}

		/** @var wpdb $wpdb */
		global $wpdb;

		$query_where = $query->query_where ?? '';

		if ( ! is_string( $query_where ) ) {
			$query_where = '';
		}

		$query_where .= sprintf(
			' AND %s.ID > %d',
			$wpdb->users,
			$this->min_id
		);

		$query->query_where = $query_where;
	}

	/**
	 * Loop through any number of objects efficiently with a callback, and output
	 * the progress.
	 *
	 * @throws \Exception If method is not found.
	 *
	 * @param array<string, mixed> $args Array of args to pass to query.
	 * @param callable             $callable Callback function to invoke for each object.
	 *                                       The callable will be passed an object of the
	 *                                       specified type.
	 * @param string               $object_type Type of object to query.
	 * @param ?callable            $after_batch_callback Optional. Callback to run after each batch is processed.
	 */
	public function run(
		array $args,
		callable $callable,
		string $object_type = 'wp_post',
		?callable $after_batch_callback = null,
	): void {
		$this->halted = false;

		$method_callback = [ $this, "run_{$object_type}_query" ];

		if ( ! is_callable( $method_callback ) ) {
			throw new \Exception( 'Invalid method callback.' );
		}

		// Set the user provided callback to run after each batch.
		$this->after_batch_callback = $after_batch_callback;

		call_user_func( $method_callback, $args, $callable );
	}

	/**
	 * Loop through any number of rows in a CSV file efficiently with a callback, and output progress.
	 *
	 * @throws Exception If the CSV file does not exist or is not readable.
	 *
	 * @param array<string, mixed> $args {
	 *     Args for the CSV query.
	 *     @type string $csv    Path to the CSV file.
	 *     @type int    $number Number of rows to clear cursor in each batch.
	 * }
	 * @param callable             $callable Callback function to invoke for each row.
	 *                                   The callable will be passed a row array.
	 */
	public function run_csv_query( array $args, callable $callable ): void {
		$this->halted = false;

		// Apply default arguments.
		$args = wp_parse_args(
			$args,
			[
				'csv'    => '',
				'number' => 100,
			],
		);

		if ( ! is_string( $args['csv'] ) ) {
			throw new Exception( 'The CSV file is invalid.' );
		}

		// Ensure the CSV file exists and is readable.
		if ( empty( $args['csv'] ) || ! is_readable( $args['csv'] ) ) {
			throw new Exception( 'The CSV file does not exist or is not readable.' );
		}

		// It assumes that the file is encoded in UTF-8.
		try {
			$csv = new SplFileObject( $args['csv'], 'r' );
		} catch ( Exception $e ) {
			throw new Exception( $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Set the CSV flags.
		$csv->setFlags( SplFileObject::READ_CSV | SplFileObject::READ_AHEAD | SplFileObject::SKIP_EMPTY | SplFileObject::DROP_NEW_LINE );

		// Set the min ID from the cursor.
		$this->min_id = $this->cursor->get();

		// Set the max ID from CSV file.
		$csv->seek( PHP_INT_MAX );
		$this->max_id = $csv->key();

		// Turn off some automatic behavior that would slow down the process.
		$this->before_run();

		/**
		 * We do not run rows in batches since the CSV file outputs all rows at once.
		 *
		 * But we need it for the cursor, progress to be updated, and resetting
		 * the object cache.
		 */
		$batch_size = 0;

		// All systems go.
		foreach ( $csv as $row ) {
			$line_number = $csv->key();

			// Skip lines outside the range.
			if ( $line_number < $this->min_id || $line_number > $this->max_id ) {
				continue;
			}

			if ( $batch_size < $args['number'] ) {
				$batch_size++;
			}

			try {
				$callable( $row, $line_number );
			} catch ( Gracefully_Halt_Bulk_Task_Exception ) {
				$this->halted = true;

				// The line the callable halted on is processed; resume on the next one.
				$this->min_id = $line_number + 1;

				$this->after_batch();
				break;
			}

			// Batch size reached, so update the cursor.
			if ( 100 === $batch_size ) {
				$batch_size = 0;

				// Update our min ID for the next batch.
				$this->min_id = $line_number;
			}

			$this->after_batch();
		}

		// Unset the CSV file. Required to close the file stream.
		unset( $csv );

		// Re-enable automatic behavior turned off earlier.
		$this->after_run();
	}

	/**
	 * Loop through any number of terms efficiently with a callback, and output
	 * the progress.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param array<string, mixed> $args {
	 *     WP_Term_Query args. Some have overridden defaults, and some are fixed.
	 *     Anything not mentioned below will operate as normal.
	 *
	 *     @type string $order                  Always 'ASC'.
	 *     @type string $orderby                Always 'term_taxonomy_id', the same ID the cursor stores.
	 *     @type bool   $update_term_meta_cache Always false.
	 *     @type int    $number                 Defaults to 0 (all).
	 * }
	 * @param callable             $callable Callback function to invoke for each post.
	 *                                   The callable will be passed a post object.
	 */
	public function run_wp_term_query( array $args, callable $callable ): void {
		$this->halted = false;

		/** @var wpdb $wpdb */
		global $wpdb;

		// Apply default arguments.
		$args = wp_parse_args( $args, [ 'number' => 0 ] );

		// Force some arguments and don't let them get overridden.
		$args['order']                  = 'ASC';
		$args['orderby']                = 'term_taxonomy_id';
		$args['update_term_meta_cache'] = false;

		// Set the min ID from the cursor.
		$this->min_id = $this->cursor->get();

		// Set the max ID from the database.
		$this->max_id = (int) $wpdb->get_var( 'SELECT MAX(term_taxonomy_id) FROM ' . $wpdb->term_taxonomy );

		// Handle batching.
		add_filter( 'terms_clauses', [ $this, 'filter__terms_where' ], 9999 );

		// Turn off some automatic behavior that would slow down the process.
		$this->before_run();

		// All systems go.
		while ( $this->min_id < $this->max_id ) {
			// Build the query object, but don't run it without the object hash.
			$this->query = new WP_Term_Query();

			// Store the unique object hash to ensure we only filter this query.
			$this->object_hash = spl_object_hash( $this->query );

			// Run the query.
			$this->query->query( $args );

			// Fork for results vs. not.
			if ( ! empty( $this->query->terms ) ) {
				// Invoke the callable over every term.
				$halted_term = $this->walk_batch( $this->query->terms, $callable );

				if ( $this->halted ) {
					// Resume right after the term the callable halted on.
					$this->min_id = $halted_term instanceof WP_Term ? $halted_term->term_taxonomy_id : $this->min_id;
				} else {
					// Update our min ID for the next query.
					$last_term    = end( $this->query->terms );
					$this->min_id = $last_term instanceof WP_Term ? $last_term->term_taxonomy_id : 0;
				}
			} else {
				// No results found in the block of terms, so skip to the end.
				$this->min_id = $this->max_id;
			}

			// Actions to run after each batch of results.
			$this->after_batch();

			// The callable halted the run; the cursor is saved, so stop here.
			if ( $this->halted ) {
				break;
			}
		}

		// Re-enable automatic behavior turned off earlier.
		$this->after_run();

		// Remove filter after task run. Prevents double filtering the query if you're instantiating the class multiple times.
		remove_filter( 'terms_clauses', [ $this, 'filter__terms_where' ], 9999 );
	}

	/**
	 * Loop through any number of posts efficiently with a callback, and output
	 * the progress.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param array<string, mixed> $args {
	 *     WP_Query args. Some have overridden defaults, and some are fixed.
	 *     Anything not mentioned below will operate as normal.
	 *
	 *     @type bool   $ignore_sticky_posts Always true.
	 *     @type bool   $no_found_rows       Always true.
	 *     @type string $order               Always 'ASC'.
	 *     @type string $orderby             Always 'ID'.
	 *     @type int    $paged               Always 1.
	 *     @type string $post_status         Defaults to 'any'.
	 *     @type string $post_type           Defaults to 'any'.
	 *     @type int    $posts_per_page      Defaults to 100.
	 *     @type bool   $suppress_filters    Always false.
	 * }
	 * @param callable             $callable Callback function to invoke for each post.
	 *                                   The callable will be passed a post object.
	 */
	public function run_wp_post_query( array $args, callable $callable ): void {
		$this->halted = false;

		/** @var wpdb $wpdb */
		global $wpdb;

		// Apply default arguments.
		$args = wp_parse_args(
			$args,
			[
				'post_type'      => 'any',
				'post_status'    => 'any',
				'posts_per_page' => 100,
			],
		);

		// Force some arguments and don't let them get overridden.
		$args['ignore_sticky_posts'] = true;
		$args['no_found_rows']       = true;
		$args['order']               = 'ASC';
		$args['orderby']             = 'ID';
		$args['paged']               = 1;
		$args['suppress_filters']    = false;

		// Set the min ID from the cursor.
		$this->min_id = $this->cursor->get();

		// Set the max ID from the database.
		$this->max_id = (int) $wpdb->get_var( 'SELECT MAX(ID) FROM ' . $wpdb->posts );

		// Disable ElasticPress or VIP Search integration by default.
		add_filter( 'ep_skip_query_integration', '__return_true', 100 );

		// Handle pagination.
		add_filter( 'posts_where', [ $this, 'filter__posts_where' ], 9999, 2 );

		// Turn off some automatic behavior that would slow down the process.
		$this->before_run();

		// All systems go.
		while ( $this->min_id < $this->max_id ) {
			// Build the query object, but don't run it without the object hash.
			$this->query = new WP_Query();

			// Store the unique object hash to ensure we only filter this query.
			$this->object_hash = spl_object_hash( $this->query );

			// Run the query.
			$this->query->query( $args );

			// Fork for results vs. not.
			if ( $this->query->have_posts() && ! empty( $this->query->posts ) ) {
				// Invoke the callable over every post.
				$halted_post = $this->walk_batch( $this->query->posts, $callable );

				if ( $this->halted ) {
					// Resume right after the post the callable halted on.
					$this->min_id = $halted_post instanceof WP_Post ? $halted_post->ID : $this->min_id;
				} else {
					// Update our min ID for the next query.
					$last_post    = end( $this->query->posts );
					$this->min_id = $last_post instanceof WP_Post ? $last_post->ID : 0;
				}
			} else {
				// No results found in the block of posts, so skip to the end.
				$this->min_id = $this->max_id;
			}

			// Actions to run after each batch of results.
			$this->after_batch();

			// The callable halted the run; the cursor is saved, so stop here.
			if ( $this->halted ) {
				break;
			}
		}

		// Re-enable automatic behavior turned off earlier.
		$this->after_run();

		// Remove filter after task run. Prevents double filtering the query if you're instantiating the class multiple times.
		remove_filter( 'posts_where', [ $this, 'filter__posts_where' ], 9999 );

		// Remove filter after task run.
		remove_filter( 'ep_skip_query_integration', '__return_true', 100 );
	}

	/**
	 * Loop through any number of users efficiently with a callback, and output
	 * the progress.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param array<string, mixed> $args {
	 *     WP_User_Query args. Some have overridden defaults, and some are fixed.
	 *     Anything not mentioned below will operate as normal.
	 *
	 *     @type string $order               Always 'ASC'.
	 *     @type string $orderby             Always 'ID'.
	 *     @type int    $paged               Always 1.
	 *     @type int    $paged               Always 1.
	 *     @type int    $count_total         Always false.
	 *     @type int    $has_published_posts Always false.
	 *     @type int    $number              Defaults to 100.
	 * }
	 * @param callable             $callable Callback function to invoke for each post.
	 *                                   The callable will be passed a post object.
	 */
	public function run_wp_user_query( array $args, callable $callable ): void {
		$this->halted = false;

		/** @var wpdb $wpdb */
		global $wpdb;

		// Apply default arguments.
		$args = wp_parse_args( $args, [ 'number' => 100 ] );

		// Force some arguments and don't let them get overridden.
		$args['order']               = 'ASC';
		$args['orderby']             = 'ID';
		$args['paged']               = 1;
		$args['has_published_posts'] = false;
		$args['count_total']         = false;

		// Set the min ID from the cursor.
		$this->min_id = $this->cursor->get();

		// Set the max ID from the database.
		$this->max_id = (int) $wpdb->get_var( 'SELECT MAX(ID) FROM ' . $wpdb->users );

		// Handle batching.
		add_action( 'pre_user_query', [ $this, 'filter__users_where' ], 9999 );

		// Turn off some automatic behavior that would slow down the process.
		$this->before_run();

		// All systems go.
		while ( $this->min_id < $this->max_id ) {
			// Build the query object.
			$this->query = new WP_User_Query();

			// Store the unique object hash to ensure we only filter this query.
			$this->object_hash = spl_object_hash( $this->query );

			/**
			 * Prepare the query.
			 *
			 * @phpstan-var array{
			 *   order: string,
			 *   orderby: string,
			 *   paged: int,
			 *   count_total: bool,
			 *   has_published_posts: bool,
			 *   number: int,
			 * } $args
			 */
			$this->query->prepare_query( $args );

			// Run the query.
			$this->query->query();

			// Get the results.
			$results = $this->query->get_results();

			// Fork for results vs. not.
			if ( ! empty( $results ) ) {
				// Invoke the callable over every term.
				$halted_user = $this->walk_batch( $results, $callable );

				if ( $this->halted ) {
					// Resume right after the user the callable halted on.
					$this->min_id = $halted_user instanceof WP_User ? $halted_user->ID : $this->min_id;
				} else {
					// Update our min ID for the next query.
					$last_user    = end( $results );
					$this->min_id = $last_user instanceof WP_User ? $last_user->ID : 0;
				}
			} else {
				// No results found in the block of users, so skip to the end.
				$this->min_id = $this->max_id;
			}

			// Actions to run after each batch of results.
			$this->after_batch();

			// The callable halted the run; the cursor is saved, so stop here.
			if ( $this->halted ) {
				break;
			}
		}

		// Re-enable automatic behavior turned off earlier.
		$this->after_run();

		// Remove action after task run. Prevents double filtering the query if you're instantiating the class multiple times.
		remove_action( 'pre_user_query', [ $this, 'filter__users_where' ], 9999 );
	}
}
