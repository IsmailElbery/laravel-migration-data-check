# Changelog

All notable changes to this package are documented in this file.

## [Unreleased]

## [0.1.0] - 2026-12-21

### Added

- `php artisan migration:data-check`: checks one pending migration against the existing data, through a dedicated read-only MySQL connection.
- Rules DC001 (unique duplicates under the column's collation), DC002 (NULLs into NOT NULL), DC003 (VARCHAR truncation, counted in characters, with trailing spaces as REVIEW) and DC004 (attributes `change()` will drop).
- REVIEW findings for what is not analyzed (DC010, DC011), connection overrides (DC012), non-strict SQL mode (DC100) and migrations already applied (DC101).
- One read-only consistent snapshot per run, session timeouts, a metadata fingerprint before and after, and no retry on a lost connection.
- `text`, `json` (schema version 1) and `github` output formats; exit codes 0 PASS, 1 CONFLICT, 2 REVIEW, 3 ERROR.
- Laravel 12 and 13, PHP 8.2 – 8.5, MySQL 8.

[Unreleased]: https://github.com/IsmailElbery/laravel-migration-data-check/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/IsmailElbery/laravel-migration-data-check/releases/tag/v0.1.0
