# Laravel Migration Data Check

[![Latest Version on Packagist](https://img.shields.io/packagist/v/ismailelbery/laravel-migration-data-check.svg?style=flat-square)](https://packagist.org/packages/ismailelbery/laravel-migration-data-check)
[![Tests](https://img.shields.io/github/actions/workflow/status/IsmailElbery/laravel-migration-data-check/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/IsmailElbery/laravel-migration-data-check/actions)
[![License](https://img.shields.io/badge/license-MIT-blue.svg?style=flat-square)](LICENSE.md)

Find out whether your **existing data** will break a migration **before** you deploy it.

```bash
php artisan migration:data-check --file=2026_01_01_000001_constrain_users.php --connection=preflight
```

## The problem

```php
Schema::table('users', function (Blueprint $table) {
    $table->unique('email');                                 // two users share an email
    $table->string('phone', 30)->change();                   // some phones are NULL
    $table->string('nickname', 20)->nullable()->change();    // some nicknames are longer
});
```

This migration is valid code, passes review and passes CI on an empty test database. Then it fails in production, halfway through a deployment, because of rows that already exist.

Migration linters read the code. They can tell you that `unique()` *might* fail. This package reads the data, through a read-only account on a replica or copy, and tells you whether it *will*:

```text
Migration data check: database/migrations/2026_01_01_000001_constrain_users.php
Status: CONFLICT (exit 1) · coverage complete · 5/5 checks · 3 operations (3 supported, 0 skipped) · 20 queries · 11.0 ms

  CONFLICT  DC001 UNIQUE_DUPLICATE  line 11
            users.email has duplicate values under utf8mb4_0900_ai_ci
            Fix: Review record ownership before merging or changing the duplicate rows, then rerun.
  CONFLICT  DC002 NOT_NULL_VIOLATION  line 12
            users.phone becomes NOT NULL (no ->nullable() in the change() chain) and has NULL rows
            Fix: Run an approved backfill in a separate deployment, or add ->nullable() if NULL is intended.
  REVIEW    DC004 CHANGE_DROPS_ATTRIBUTES  line 12
            change() will drop the existing comment on users.phone
            Fix: Restate the listed modifiers in the change() chain.
  CONFLICT  DC003 VARCHAR_TRUNCATION  line 13
            users.nickname has values longer than the new limit of 20 characters
            Fix: Shorten or archive the long values first, or keep the current length.
```

The report never contains a value from your tables: only table, column and collation names, counts and fixed text.

## How it stays safe

- **The migration's PHP is never executed.** The file is parsed into a syntax tree and only exact, known shapes are analyzed. Anything else is reported as "not analyzed", never guessed.
- **Read-only, on its own connection.** Every check runs in one read-only, repeatable-read snapshot (`START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT` on MySQL, `BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY` on PostgreSQL), so all checks see the same moment in time, and is rolled back afterwards. Use an account that can only read.
- **Bounded.** Each query has a time limit (5 s) and a shorter lock wait (3 s), so a wait behind DDL is reported as `LOCK_WAIT_TIMEOUT`, not as a slow query. A lost connection is never retried.
- **Self-checking.** The table metadata is fingerprinted before and after the snapshot. If someone altered the table during the check, the result is marked unreliable instead of being trusted.
- **No leaks.** No row value, SQL, binding, exception message or credential appears in any output format.

## Requirements

| | |
|---|---|
| Laravel | 12, 13 |
| PHP | 8.2+ (Laravel 13: 8.3+) |
| Database | MySQL 8.0+ (tested on 8.4), InnoDB tables. MariaDB is not supported. |
| | PostgreSQL 14+ (tested on 14 and 17). |

## Installation

```bash
composer require ismailelbery/laravel-migration-data-check --dev
```

The command is registered automatically.

### 1. Create a read-only account

On the database you will inspect, a replica or a restored copy of production:

MySQL:

```sql
CREATE USER 'migration_check'@'%' IDENTIFIED BY '...';
GRANT SELECT ON your_database.* TO 'migration_check'@'%';
```

`SELECT` on the database covers the data, the migrations table and the `information_schema` rows of those tables.

PostgreSQL:

```sql
CREATE ROLE migration_check LOGIN PASSWORD '...';
GRANT pg_read_all_data TO migration_check;
```

Or, more narrowly: `GRANT CONNECT ON DATABASE`, `GRANT USAGE ON SCHEMA public` and `GRANT SELECT ON ALL TABLES IN SCHEMA public`. The catalog (`pg_catalog`) is readable by every role.

### 2. Add a dedicated connection

In `config/database.php`:

```php
'preflight' => [
    'driver' => 'mysql',
    'host' => env('PREFLIGHT_DB_HOST'),
    'port' => env('PREFLIGHT_DB_PORT', '3306'),
    'database' => env('PREFLIGHT_DB_DATABASE'),
    'username' => env('PREFLIGHT_DB_USERNAME'),
    'password' => env('PREFLIGHT_DB_PASSWORD'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
],
```

For PostgreSQL, use `'driver' => 'pgsql'`, port `5432`, and the **same `search_path`** as the connection the migration runs on: table names are resolved through it, as the migration resolves them.

The connection must be dedicated: no `read`/`write` split, no table prefix, no persistent connections. On PostgreSQL it also needs session pooling (or a direct connection), not transaction pooling, because the limits are set on the session. The inspection connection and the migration connection must use the same driver (`DRIVER_MISMATCH` otherwise).

> [!WARNING]
> **Do not point it at a primary while DDL is running.** Reading a table takes a shared lock (a metadata lock on MySQL, `ACCESS SHARE` on PostgreSQL). An `ALTER TABLE` waiting behind it blocks every later query on that table. The check gives up after 3 s (`LOCK_WAIT_TIMEOUT`), but a replica or a restored copy is the right target.

## Usage

```bash
# every pending migration, in the order migrate runs them
php artisan migration:data-check --pending --connection=preflight

# one migration
php artisan migration:data-check --file=<migration>.php --connection=preflight
```

| Option | |
|---|---|
| `--pending` | Check every migration not yet recorded in the migrations table, from `database/migrations` and any path registered with `loadMigrationsFrom()`, in `migrate`'s order. See [Checking all pending migrations](#checking-all-pending-migrations). |
| `--file` | The basename of one migration in `database/migrations`. Paths are refused. Use either `--file` or `--pending`. |
| `--connection` | **Required.** The read-only connection used to inspect the data. |
| `--migration-connection` | The connection the migration will run on. Defaults to `database.default`. **Must match `migrate --database`.** It decides the SQL mode used for predictions and which `$connection` overrides are accepted. |
| `--format` | `text` (default), `json` or `github`. |
| `--path-prefix` | For `github`: the directory of the Laravel app inside the repository, e.g. `apps/api`. Otherwise paths are made relative to `GITHUB_WORKSPACE`. |
| `--allow-review` | Exit 0 instead of 2 when the status is REVIEW. |

`--connection` must point at a copy of the same database that `--migration-connection` will migrate. The package cannot verify that for you.

The report goes to stdout. With `json` and `github`, a one-line summary and any error messages go to stderr, so stdout stays machine-readable.

### Checking all pending migrations

`--pending` reads the migrations table and the migration files inside the same read-only snapshot, then checks each pending file in order. It predicts what the earlier files do where it can:

- A table created by an earlier pending migration (`Schema::create('literal', ...)`) is empty when the later files run. A foreign key to it on a table with rows is a CONFLICT, because every non-NULL value is an orphan.
- A column changed by an earlier pending migration is not checked again: the check would read a definition that will no longer exist. It is reported as [DC010](docs/rules/DC010.md) `changed_by_earlier_migration`.
- A column renamed by an earlier pending migration (`renameColumn('a', 'b')`) is checked under its new name, against the data in `a`. The old name is gone: a later statement on `a` is [DC011](docs/rules/DC011.md) `missing_column`.
- A file whose statements are not analyzed (for example a `DB::table()->update()` backfill) may change the data. A CONFLICT in a later file becomes a REVIEW with reason `earlier_unanalyzed_migration`: it is true of the current data, but the backfill may fix it.

The run's status is the worst file status. Each file has its own status, coverage and findings in the report, and an error is attributed to the file whose check was running. A project with a schema dump and an empty migrations table is refused with `SCHEMA_DUMP_NOT_SUPPORTED`: `migrate` would load the dump first.

## Results

### Status and exit codes

| Status | Exit | Meaning |
|---|---|---|
| `PASS` | 0 | Coverage is complete and no check found a problem. |
| `CONFLICT` | 1 | The data will make the migration fail or lose data. |
| `REVIEW` | 2 (0 with `--allow-review`) | Something needs a human: an attribute will be dropped, or part of the migration was not analyzed. |
| `ERROR` | 3 | The check could not run or finish (connection, privileges, timeout...). |

When several apply, the precedence is **CONFLICT > ERROR > REVIEW > PASS**. A conflict found before the connection dropped is still a conflict.

### Coverage

| Coverage | Meaning |
|---|---|
| `complete` | Every operation was checked and every check finished, inside one reliable snapshot. |
| `partial` | Something was skipped or did not finish, or the result is unreliable. |
| `none` | No check ran. |

PASS requires `complete`. Anything less is at best REVIEW.

### What PASS means

PASS means the implemented checks found no conflicts in the inspected data at the moment of the snapshot. It does **not** promise the migration will succeed: rows written after the check, missing privileges, disk space, long-running locks and differences between the inspected copy and production can still make it fail.

## Rules

| Code | Title | Status |
|---|---|---|
| [DC001](docs/rules/DC001.md) | UNIQUE_DUPLICATE | CONFLICT |
| [DC002](docs/rules/DC002.md) | NOT_NULL_VIOLATION | CONFLICT |
| [DC003](docs/rules/DC003.md) | VARCHAR_TRUNCATION | CONFLICT, or REVIEW for trailing spaces |
| [DC004](docs/rules/DC004.md) | CHANGE_DROPS_ATTRIBUTES | REVIEW |
| [DC005](docs/rules/DC005.md) | FOREIGN_KEY_ORPHANS | CONFLICT |
| [DC006](docs/rules/DC006.md) | INTEGER_OUT_OF_RANGE | CONFLICT |
| [DC007](docs/rules/DC007.md) | ENUM_VALUE_NOT_ALLOWED | CONFLICT, or REVIEW when values would be rewritten |
| [DC008](docs/rules/DC008.md) | NEW_COLUMN_ON_EXISTING_ROWS | CONFLICT or REVIEW |
| [DC009](docs/rules/DC009.md) | DECIMAL_OUT_OF_RANGE | CONFLICT or REVIEW |
| [DC010](docs/rules/DC010.md) | UNSUPPORTED_SYNTAX | REVIEW |
| [DC011](docs/rules/DC011.md) | UNSUPPORTED_SCHEMA | REVIEW |
| [DC012](docs/rules/DC012.md) | CONNECTION_OVERRIDE | REVIEW |
| [DC100](docs/rules/DC100.md) | NON_STRICT_SQL_MODE | REVIEW |
| [DC101](docs/rules/DC101.md) | ALREADY_APPLIED | REVIEW |

### What is analyzed

`Schema::create('literal', ...)` is checked only for the table already existing ([DC011](docs/rules/DC011.md) `table_exists`); a new table has no rows. Inside `Schema::table('literal', function (Blueprint $table) { ... })` (or `Schema::connection('literal')->table(...)`):

| Statement | Rules |
|---|---|
| `unique('a')`, `unique(['a', 'b'])`, with or without a literal index name | DC001 |
| `primary('a')`, `primary(['a', 'b'])`, with or without a literal name | DC001, DC002 |
| `string('a', <int>)->change()` with `nullable()`, `default()`, `comment()`, `charset()`, `collation()` | DC002, DC003, DC004 |
| `tinyInteger` ... `bigInteger`, `unsigned*`, with `->unsigned()`, `->autoIncrement()`, then `->change()` | DC002, DC006, DC004 |
| `enum('a', [...])->change()` | DC002, DC007, DC004 |
| `decimal('a', <int>, <int>)->change()` with `nullable()`, `default()`, `comment()` | DC002, DC009, DC004 |
| `foreign('a')->references('id')->on('parents')`, composite, with actions such as `cascadeOnDelete()` | DC005 |
| a new column: `string('a')`, `date('a')`, `foreignId('a')->constrained()`, with `nullable()`, `default()`, `unique()`, `useCurrent()`... | DC008, DC005 |
| `timestamps()`, `softDeletes()`, `rememberToken()` | nullable: always safe |
| `renameColumn('a', 'b')` | `a` must exist and `b` must be free (DC011); the data does not change |

Everything else is reported as [DC010](docs/rules/DC010.md) with a reason. Statements that may change the data the checks read, such as `DB::statement()`, an `if`, or an unknown macro, stop **all** checks for the file: a check after them would describe data that will have changed.

### PostgreSQL

The rules are the same; PostgreSQL is stricter, so some results differ. Each difference below is checked against a real migration on PostgreSQL 14 and 17.

| | MySQL | PostgreSQL |
|---|---|---|
| Invalid values (DC100) | depends on the SQL mode | never coerced: DC100 does not apply, `migration_strict_mode` is `not_applicable` |
| Unique keys (DC001) | compared under the column's collation (`'a'` = `'A'` under `_ci`) | compared exactly under the default deterministic collations, trailing spaces included |
| Trailing spaces beyond a shorter `string()` (DC003) | REVIEW: trimmed with a warning | REVIEW: trimmed silently |
| `change()` drops (DC004) | default, comment, charset, collation, `auto_increment`, `unsigned` | default, comment, collation, and a `serial` sequence or identity (`auto_increment`) |
| `tinyInteger`, `mediumInteger`, `unsigned*` (DC006) | as declared | `smallint`, `integer`, signed: Laravel ignores `unsigned` |
| `enum()->change()` (DC007) | checked | DC011 `enum_not_supported`: Laravel 12 and 13 compile it to a statement PostgreSQL rejects |
| Foreign key between `int` and `bigint` (DC005) | CONFLICT `incompatible_types` | accepted |
| New NOT NULL column without a default (DC008) | REVIEW `implicit_default`: rows get `0`, `''`... | CONFLICT `null_rows`: rows would get NULL |

A failed migration is rolled back on PostgreSQL, because Laravel runs each migration in a transaction there. It is still a failed deployment.

## JSON output

`--format=json` prints one object (schema version 1):

```json
{
    "schema_version": 1,
    "file": "database/migrations/2026_01_01_000001_constrain_users.php",
    "status": "CONFLICT",
    "exit_code": 1,
    "coverage": "complete",
    "has_errors": false,
    "errors": [],
    "operations_detected": 3,
    "operations_supported": 3,
    "operations_skipped": 0,
    "checks_planned": 5,
    "checks_completed": 5,
    "summary": { "conflicts": 3, "reviews": 1, "errors": 0, "queries": 20, "elapsed_ms": 11.0 },
    "environment": {
        "driver": "mysql",
        "migration_connection": "mysql",
        "migration_strict_mode": "enabled",
        "mode_source": "configuration",
        "mysql_version": "8.4.13",
        "replica_lag_seconds": null,
        "replica_lag_source": "unknown",
        "snapshot": "repeatable-read, read-only"
    },
    "findings": [
        {
            "code": "DC001",
            "title": "UNIQUE_DUPLICATE",
            "status": "CONFLICT",
            "table": "users",
            "column": "email",
            "line": 11,
            "message": "users.email has duplicate values under utf8mb4_0900_ai_ci",
            "remediation": "Review record ownership before merging or changing the duplicate rows, then rerun.",
            "docs": "https://github.com/IsmailElbery/laravel-migration-data-check/blob/main/docs/rules/DC001.md"
        }
    ]
}
```

Each error has a `phase`, a `code` (for example `PROBE_TIMEOUT`, `ACCESS_DENIED`, `METADATA_CHANGED`), the `rule` and `line` of the check that was running, if any, and a fixed `message`.

With `--pending`, the object has `"mode": "pending"`, the run's `status`, `exit_code`, `coverage`, `errors` and `findings` that concern the whole run (such as DC100), and a `files` list in run order. Each entry of `files` has the single-file fields above except `schema_version`, `environment` and the query count and time, which are given once in `summary` (with a `files` count). An error raised by a file's check also carries that `file`.

## Running it in CI

> [!CAUTION]
> `php artisan` boots your application, including code from the branch being tested. **Never give database credentials to a workflow that runs code from an untrusted pull request.** A pull request can change any file artisan loads and send the credentials anywhere.

Run the check only on trusted code: after merge, on a protected branch, or behind a GitHub environment with required reviewers. Never use `pull_request_target` with a checkout of the pull request's code.

```yaml
name: migration data check

on:
  push:
    branches: [main]

jobs:
  check:
    runs-on: ubuntu-latest
    environment: preflight          # holds the secrets; add required reviewers
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: pdo_mysql
      - run: composer install --no-interaction --prefer-dist
      - name: Check pending migrations
        env:
          PREFLIGHT_DB_HOST: ${{ secrets.PREFLIGHT_DB_HOST }}
          PREFLIGHT_DB_DATABASE: ${{ secrets.PREFLIGHT_DB_DATABASE }}
          PREFLIGHT_DB_USERNAME: ${{ secrets.PREFLIGHT_DB_USERNAME }}
          PREFLIGHT_DB_PASSWORD: ${{ secrets.PREFLIGHT_DB_PASSWORD }}
        run: php artisan migration:data-check --pending --connection=preflight --format=github
```

The target database must have the same migrations recorded as production, so that `--pending` sees what the next deploy will run.

With `--format=github`, findings appear as annotations on the migration's lines. GitHub shows a limited number of annotations per step, so for long reports use `--format=json` as the source of truth.

## Schema drift

The checks assume the inspected database matches its migration history. `migration:drift` verifies that: it compares the real database with one built only from the migration files, and reports tables, columns, indexes and foreign keys that differ.

```bash
php artisan migration:drift --connection=preflight --against=reference
```

```text
Status: DRIFT (exit 1) · 41 tables compared · 3 differences

  EXTRA      table        audit_logs  not created by any migration
  EXTRA      column       users.legacy_code  varchar(40)
  DIFFERENT  column       users.phone  type varchar(30), expected varchar(20)
```

Read-only and catalog-only, like the data check; default values and comments are never shown. Index names are ignored: indexes are matched by their columns. Exit codes: 0 no drift, 1 drift (0 with `--allow-drift`), 3 error.

With `--generate`, it also writes a migration (never run) that adopts the extra tables, columns, indexes and foreign keys. Each step is guarded with `hasTable` / `hasColumn` / `hasIndex`, so it does nothing on the inspected database. Defaults, generated columns and types without a Blueprint method become TODO comments, and missing or different objects are only described: which side is right is your decision.

See [docs/drift.md](docs/drift.md) for what is compared, the generated file, the JSON format and a CI example.

## Limitations

- MySQL 8 with InnoDB, and PostgreSQL 14+. On PostgreSQL, schema-qualified table names (`Schema::table('billing.invoices', ...)`) are not analyzed.
- With `--pending`, the effect of an earlier pending migration is predicted only for `Schema::create()` and for columns it changes; anything else it does is assumed not to change the data, and a later CONFLICT becomes a REVIEW. See [Checking all pending migrations](#checking-all-pending-migrations).
- Only the operations listed under [What is analyzed](#what-is-analyzed). Plain indexes, `foreignIdFor()`, computed defaults and type changes across families (string to integer, `decimal`, dates) are reported, not checked.
- Statements in one closure that touch the same column are reported, not checked: Laravel runs column changes before indexes and foreign keys, so a check could read a definition that will no longer exist.
- The SQL mode is estimated from the migration connection's configuration, not read from the deployment session. See [DC100](docs/rules/DC100.md).

## Testing

```bash
composer test
```

Most tests need a MySQL 8 or PostgreSQL 14+ server. They are skipped unless `MDC_MYSQL_HOST` or `MDC_PG_HOST` is set. See [CONTRIBUTING.md](CONTRIBUTING.md).

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Security

See [SECURITY.md](SECURITY.md) to report a vulnerability.

## License

MIT. See [LICENSE.md](LICENSE.md).
