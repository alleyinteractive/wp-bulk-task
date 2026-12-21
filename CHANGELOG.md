# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 2.0.0 [Unreleased]

### Added

- Allow an implementer-provided callback to be executed after each batch.
- Add `Alley\WP_Bulk_Task\Gracefully_Halt_Bulk_Task_Exception`. A callable can
  throw it to halt a bulk task for any object type (posts, terms, users, and
  CSV rows). The cursor is saved at the item that was being processed, the
  task is torn down as usual (including `after_run()`), and a later run resumes
  right after that item. Opt-in: tasks that don't throw it, including callables
  that return `false`, behave exactly as before.
- Add `Bulk_Task::was_halted()` to check whether the last run was halted.
- Fix term tasks skipping terms when the `term_id` and `term_taxonomy_id` orders
  differ: they are now ordered by `term_taxonomy_id`, the same ID the cursor
  stores. Visit order is otherwise unchanged for normally created terms.

### Updated

- PHPStan: upgraded to 2.0.
- CI: test PHP 8.3, 8.4 and 8.5.

### Changed

- Breaking: the minimum PHP version is now 8.3.
- Breaking: `Bulk_Task::run()` now throws an `Exception` ("Invalid method
  callback.") for an unsupported object type instead of returning silently.

## 1.1.0 - 2025-07-17

- Migrate cursors to a interface: `Alley\WP_Bulk_Task\Cursor\Cursor`.
- Deprecated the `Alley\WP_Bulk_Task\Cursor` class, which now extends the
  `Alley\WP_Bulk_Task\Cursor\Option_Cursor` class. Preserved the old class for
  backward compatibility.
- Added a new `Alley\WP_Bulk_Task\Cursor\Memory_Cursor` class that does not
  store the cursor in the database.

## 1.0.0 - 2024-08-13

- Stable release.
- Bump minimum PHP version to 8.1.

## [0.3.0] - 2024-06-22

### Added

- Removed the `stepping` property and refactored the query to only use a minimum ID and a limit, which should improve performance in most cases.
- The current query object is now passed to the callback.

## [0.2.3] - 2024-04-08

### Added

- Support for CSV files in bulk tasks.
- Support for user queries in bulk tasks.
- Support for PHPStan.

## [0.2.2] - 2024-03-12

### Changed

- Fixed incorrect usage of `@global`.
- Improve typecasting of the `filter__terms_where` and `filter__posts_where` methods.
- Support for `declare(strict_types=1);`, to return any PHP errors.

### Added

- Adds compatibility with Edit Flow plugin; prevents notifications during bulk tasks.
- Stop `Cursor` option from autoloading its option.

## [0.2.1] - 2024-01-18

### Changed

- Upgrade to WPCS/VIPCS 3.0 (See https://github.com/alleyinteractive/alley-coding-standards)

### Added

- A new trait, `Bulk_Task_Side_Effects`, to optionally disable common integrations.
- Support for term queries.
- Disable common Elasticsearch integrations (ElasticPress or VIP Search) by default.

## [0.2.0] - 2023-12-13

- Add `Null_Progress_Bar`.
- Fix logic to reset runtime cache when using Object Cache Pro.

## [0.1.2] - 2022-12-23

- Remove `posts_where` filter after task is run.

## [0.1.1] - 2022-11-16

- Fix package type, use Composer default of "library" instead of "project"

## [0.1.0] - 2022-11-16

- Initial creation of the package
- Add a class to handle running bulk tasks
- Add a class to handle keeping a cursor
