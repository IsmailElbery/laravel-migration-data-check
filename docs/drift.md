# `migration:drift`: schema drift

`migration:data-check` assumes the inspected database matches its migration history. Often it does not: a column added by hand during an incident, an index created from a SQL console, a table left behind by a removed package. `migration:drift` finds those differences.

```bash
php artisan migration:drift --connection=preflight --against=reference
```

| Option | |
|---|---|
| `--connection` | the real database (a replica or copy), through the dedicated read-only connection |
| `--against` | a database built **only** from the migration files: an empty database on which CI ran `php artisan migrate` |
| `--ignore-table=` | a table to leave out; repeatable; `*` and `?` wildcards (`--ignore-table='telescope_*'`) |
| `--format` | `text` (default), `json` or `github` |
| `--allow-drift` | exit 0 instead of 1 when drift is found; the report is unchanged |
| `--generate` | also write a migration that adopts what exists only in `--connection`; it is not run. See [Generating a migration](#generating-a-migration) |

Both connections must use the same driver (`mysql` or `pgsql`) and follow the rules for the inspection connection: no read/write split, no table prefix, no persistent connection. The migrations table (`config('database.migrations')`) is never compared.

Without `--generate`, nothing is written.

## Output

```text
Schema drift: preflight vs. reference (migrations)
Status: DRIFT (exit 1) · 41 tables compared · 5 differences · 38.2 ms

  EXTRA      table        audit_logs  not created by any migration
  DIFFERENT  column       users.active  default differs
  EXTRA      column       users.legacy_code  varchar(40)
  DIFFERENT  column       users.phone  type varchar(30), expected varchar(20)
  MISSING    index        users (phone)  name users_phone_index

Migration history differs: the differences above may come from these migrations.
  Recorded only in reference:
    2026_01_10_000000_add_phone_index

To write migrations for extra tables, see https://github.com/kitloong/laravel-migrations-generator
```

| Kind | Meaning |
|---|---|
| `EXTRA` | only in `--connection` |
| `MISSING` | only in `--against`: the migrations create it, the real database does not have it |
| `DIFFERENT` | in both, with the listed attributes differing |

| Status | Exit code |
|---|---|
| `PASS` | 0 |
| `DRIFT` | 1 (0 with `--allow-drift`) |
| `ERROR` | 3 |

The status depends on the schema only. When the two migrations tables differ, the names recorded in only one of them are listed and the comparison still runs: each pending migration shows up as drift until it is deployed.

## Generating a migration

With `--generate`, after a run that ends in `DRIFT`, one file is written to `database/migrations/` (named `<timestamp>_adopt_schema_drift.php`). **It is never run.** Review it, edit the TODO items, then commit it like any other migration.

It adopts what exists only in the inspected database, the `EXTRA` objects: tables with their columns, indexes and foreign keys; columns; indexes; foreign keys. Every step is guarded:

```php
if (! Schema::hasColumn('users', 'legacy_code')) {
    Schema::table('users', function (Blueprint $table) {
        $table->string('legacy_code', 40)->nullable(); // TODO column users.legacy_code: has a default; its value is not read, add ->default(...) or ->useCurrent() by hand
    });
}
```

So the same file does nothing when `migrate` runs it on the inspected database (it is only recorded), and adds the objects on every database built from the migrations. Foreign keys come last, so their parent tables exist first. `down()` is empty: these objects existed before the migration, and dropping them could lose data.

| Not adopted | In the file |
|---|---|
| `MISSING` and `DIFFERENT` objects: which side is right is a decision | a comment per difference, under "Not adopted" |
| default values: never read | the column without a default, and a TODO |
| generated columns: the expression is not read | a TODO instead of the column |
| types without a Blueprint call (`enum`, `set`, spatial types, PostgreSQL `real`, `money`, `varchar` or `timestamp` without a length or precision, …) | a TODO instead of the column |
| auto-increment columns and primary keys added to an existing table | a TODO |
| expression and prefix indexes | a TODO |

Nothing is dropped, and an existing file is never overwritten: if the file cannot be created, the run ends in `ERROR` with `GENERATE_FAILED` and the report is kept. With no `EXTRA` object, no file is written ("Nothing to generate"). The JSON report gives `generated`: `{"file", "adopted", "todos"}`, or `null` without `--generate`.

Every name in the file is a PHP string literal, and comments are reduced to printable text without `?>` or `*/`, so a table or column name cannot inject code. For a whole existing schema, rather than drift, use [kitloong/laravel-migrations-generator](https://github.com/kitloong/laravel-migrations-generator).

## What is compared

| Object | Matched by | Differences reported |
|---|---|---|
| Table | name | extra, missing; on MySQL, engine and collation |
| Column | table + name | extra, missing; type (with length, precision, scale, unsigned), nullable, default present or not, auto-increment / identity, generated, `ON UPDATE` (MySQL), charset and collation |
| Index | table + kind (primary, unique, index) + columns | extra, missing. **The name is ignored**: a renamed index is not drift |
| Foreign key | table + columns + parent table + parent columns | extra, missing; `ON DELETE` / `ON UPDATE` actions |

Names are compared case-insensitively. On PostgreSQL, only the connection's current schema (the first one in `search_path`) is read; partitions are skipped (the partitioned table is compared).

**Default values are never read or shown.** A default can hold anything, so the report says only that a default is present on one side and not on the other. Changing a default's value is not detected.

Not compared: views, triggers, stored routines, check constraints, partitioning, comments, column order, sequences, and PostgreSQL types and extensions.

## Safety

- Read-only on both connections: each is read inside its own read-only snapshot (`START TRANSACTION READ ONLY, WITH CONSISTENT SNAPSHOT` on MySQL, `BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY` on PostgreSQL), with the same statement and lock time limits as `migration:data-check`.
- Catalog queries only (`information_schema` on MySQL, `pg_catalog` on PostgreSQL), plus the names in the migrations table. No row of any other table is read.
- No default value, comment or row in any output; errors are fixed codes and messages, never exception text.
- The account needs to read the catalog and the migrations table: the read-only account from the installation steps is enough.
- Neither database is ever written. `--generate` writes one new file in `database/migrations/` and never runs it.

## JSON

```json
{
    "schema_version": 1,
    "command": "drift",
    "status": "DRIFT",
    "exit_code": 1,
    "connection": "preflight",
    "against": "reference",
    "tables_compared": 41,
    "errors": [],
    "differences": [
        {
            "kind": "different",
            "object": "column",
            "table": "users",
            "name": "phone",
            "attributes": ["type"],
            "details": {"type": {"actual": "varchar(30)", "expected": "varchar(20)"}}
        },
        {
            "kind": "different",
            "object": "column",
            "table": "users",
            "name": "active",
            "attributes": ["default"]
        }
    ],
    "migrations": {"only_here": [], "only_in_reference": ["2026_01_10_000000_add_phone_index"]},
    "generated": null,
    "summary": {"differences": 2, "extra": 0, "missing": 0, "different": 2, "errors": 0, "elapsed_ms": 38.2},
    "environment": {
        "driver": "mysql",
        "connection": {"name": "preflight", "mysql_version": "8.4.3", "snapshot": "repeatable-read, read-only"},
        "against": {"name": "reference", "mysql_version": "8.4.3", "snapshot": "repeatable-read, read-only"}
    }
}
```

| Field | |
|---|---|
| `differences[].object` | `table`, `column`, `index` or `foreign_key` |
| `differences[].attributes` | for `different`: what differs (`type`, `nullable`, `default`, `auto_increment`, `generated`, `on_update`, `charset`, `collation`, `engine`, `on_delete`, `on_update`) |
| `differences[].details` | `actual` and `expected` values of catalog facts; absent for `default` |
| `differences[].description` | for indexes the kind; for foreign keys what they reference |
| `errors[].side` | `connection`, `against`, or `null` for input errors |

Error codes are those of `migration:data-check`, plus `SAME_CONNECTION` (`--connection` and `--against` name the same connection) and `GENERATE_FAILED` (`--generate` could not create the file).

With `--format=github`, each difference is a `::warning` annotation without a file or line: drift lives in the database, not in a file.

## In CI

Build the reference in a service container, then compare. Run it on trusted code only, as described in [Running it in CI](../README.md#running-it-in-ci).

```yaml
jobs:
  drift:
    runs-on: ubuntu-latest
    environment: preflight
    services:
      reference:
        image: mysql:8.4
        env:
          MYSQL_ALLOW_EMPTY_PASSWORD: 'yes'
          MYSQL_DATABASE: reference
        ports: ['3306:3306']
        options: --health-cmd="mysqladmin ping" --health-interval=5s --health-retries=20
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          extensions: pdo_mysql
      - run: composer install --no-interaction --prefer-dist
      - name: Build the reference from the migrations
        env:
          REFERENCE_DB_HOST: 127.0.0.1
          REFERENCE_DB_DATABASE: reference
          REFERENCE_DB_USERNAME: root
        run: php artisan migrate --database=reference --force
      - name: Compare
        env:
          PREFLIGHT_DB_HOST: ${{ secrets.PREFLIGHT_DB_HOST }}
          PREFLIGHT_DB_DATABASE: ${{ secrets.PREFLIGHT_DB_DATABASE }}
          PREFLIGHT_DB_USERNAME: ${{ secrets.PREFLIGHT_DB_USERNAME }}
          PREFLIGHT_DB_PASSWORD: ${{ secrets.PREFLIGHT_DB_PASSWORD }}
        run: php artisan migration:drift --connection=preflight --against=reference --format=github
```

`reference` is an ordinary connection in `config/database.php`, next to `preflight`:

```php
'reference' => [
    'driver' => 'mysql',
    'host' => env('REFERENCE_DB_HOST', '127.0.0.1'),
    'port' => env('REFERENCE_DB_PORT', '3306'),
    'database' => env('REFERENCE_DB_DATABASE', 'reference'),
    'username' => env('REFERENCE_DB_USERNAME', 'root'),
    'password' => env('REFERENCE_DB_PASSWORD', ''),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'strict' => true,
],
```

Use the same server version, charset and collation as production: types and defaults can differ between versions, and a different collation is reported as drift on every table.
