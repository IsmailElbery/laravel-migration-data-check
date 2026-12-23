# Changelog

All notable changes to this package are documented in this file.

## [Unreleased]

## [0.5.0] - 2026-12-23

### Added

- `migration:drift --connection=preflight --against=reference`: compares the real database with one built by `migrate` from the migration files, and reports extra, missing and different tables, columns, indexes (matched by columns, not name) and foreign keys. Read-only and catalog-only; default values and comments are never read into the report, only whether a default is present. Migrations recorded in only one of the two databases are listed. Formats `text`, `json` (`"command": "drift"`) and `github`; exit 0, 1 (drift, or 0 with `--allow-drift`) or 3. See [docs/drift.md](docs/drift.md).
- `migration:drift --generate`: writes one migration, never run, that adopts the objects found only in the inspected database. Every step is guarded (`hasTable`, `hasColumn`, `hasIndex`, existing foreign keys), so it is a no-op there; nothing is dropped and no file is overwritten. Defaults, generated columns and unmapped types are TODO comments; missing and different objects are described, not changed.

### Fixed

- README: named unique indexes were still listed as not checked; they are checked since 0.4.0.

## [0.4.0] - 2026-12-23

### Added

- DC009 DECIMAL_OUT_OF_RANGE: `decimal('col', total, places)->change()` to fewer digits. CONFLICT when a value does not fit after rounding (MySQL 1264, PostgreSQL 22003); REVIEW `rounded` when values lose decimal places, which both servers round silently.
- `renameColumn('a', 'b')` is analyzed: `a` must exist and `b` must be free. With `--pending`, later migrations are checked under the new name, against the renamed column's data.
- `unique()` and `primary()` with a literal index name are checked like unnamed ones.
- PostgreSQL: `string('col', n)->change()` on a `text` column (or `varchar` without a length) is checked for truncation.

## [0.3.0] - 2026-12-23

### Added

- PostgreSQL 14+ (tested on 14 and 17), with the same guarantees as MySQL: one read-only repeatable-read snapshot, `statement_timeout` and a shorter `lock_timeout`, a catalog fingerprint before and after (including `relfilenode`, so a `TRUNCATE` or table rewrite is caught), and no data in any output. Every rule is checked against real migrations on PostgreSQL; see "PostgreSQL" in the README for where results differ.
- DC008 reason `null_rows`: on PostgreSQL, a new NOT NULL column without a default on a table with rows (SQLSTATE 23502).
- Error code `DRIVER_MISMATCH`: the inspection and migration connections use different drivers.
- `environment.driver` in JSON reports, and `environment.postgres_version` on PostgreSQL.

### Changed

- Error code `TARGET_NOT_MYSQL` is now `TARGET_UNSUPPORTED_DRIVER` (the migration connection must use `mysql` or `pgsql`).
- `ext-pdo_mysql` is no longer required; install `ext-pdo_mysql` or `ext-pdo_pgsql` for your database.
- A foreign key between incompatible column types no longer also runs the orphans query: the failure is already certain.

## [0.2.0] - 2026-12-22

### Added

- `--pending`: checks every pending migration, in the order `migrate` runs them, in one snapshot. Tables created by earlier pending migrations are treated as empty; columns they change are reported, not checked; a CONFLICT after an unanalyzed earlier migration becomes a REVIEW (`earlier_unanalyzed_migration`). JSON reports `"mode": "pending"` and a `files` list; errors carry a `file`.
- `Schema::create('literal', ...)` is analyzed: it is reported only when the table already exists (`table_exists`).
- DC005 FOREIGN_KEY_ORPHANS: `foreign()->references()->on()` and `foreignId()->constrained()` are checked for orphan rows, incompatible column types and parent keys MySQL 8.4 refuses.
- DC006 INTEGER_OUT_OF_RANGE: `change()` to a smaller or unsigned integer type.
- DC007 ENUM_VALUE_NOT_ALLOWED: `enum()->change()` with values missing from the list (CONFLICT), or values MySQL would silently rewrite by case, accents or trailing spaces (REVIEW).
- DC008 NEW_COLUMN_ON_EXISTING_ROWS: new columns on tables with rows, including NOT NULL dates (fail), unique columns (every row gets the same value), constrained foreign ids (rows get `0`), and implicit values MySQL fills in silently.
- Composite `unique([...])` and `primary(...)` (DC001, DC002).
- DC004 now reports `auto_increment` and `unsigned` that `change()` drops.
- `timestamps()`, `softDeletes()` and `rememberToken()` are recognized as safe instead of reported.

### Changed

- Internals: server-specific code moved behind a `Dialect` interface, in preparation for PostgreSQL. Reports for v0.1 scenarios are unchanged (verified by golden tests).
- `foreignId()->constrained()`, composite `unique([...])`, `foreign()` and integer `change()` are now checked instead of reported as DC010.

## [0.1.0] - 2026-12-21

### Added

- `php artisan migration:data-check`: checks one pending migration against the existing data, through a dedicated read-only MySQL connection.
- Rules DC001 (unique duplicates under the column's collation), DC002 (NULLs into NOT NULL), DC003 (VARCHAR truncation, counted in characters, with trailing spaces as REVIEW) and DC004 (attributes `change()` will drop).
- REVIEW findings for what is not analyzed (DC010, DC011), connection overrides (DC012), non-strict SQL mode (DC100) and migrations already applied (DC101).
- One read-only consistent snapshot per run, session timeouts, a metadata fingerprint before and after, and no retry on a lost connection.
- `text`, `json` (schema version 1) and `github` output formats; exit codes 0 PASS, 1 CONFLICT, 2 REVIEW, 3 ERROR.
- Laravel 12 and 13, PHP 8.2 – 8.5, MySQL 8.

[Unreleased]: https://github.com/IsmailElbery/laravel-migration-data-check/compare/v0.5.0...HEAD
[0.5.0]: https://github.com/IsmailElbery/laravel-migration-data-check/compare/v0.4.0...v0.5.0
[0.4.0]: https://github.com/IsmailElbery/laravel-migration-data-check/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/IsmailElbery/laravel-migration-data-check/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/IsmailElbery/laravel-migration-data-check/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/IsmailElbery/laravel-migration-data-check/releases/tag/v0.1.0
