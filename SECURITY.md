# Security Policy

## Supported versions

| Version | Supported |
|---|---|
| 0.5.x | ✅ |
| < 0.5 | ❌ |

Fixes are released for the latest minor version only.

## Reporting a vulnerability

Please **do not open a public issue**. Report it privately through GitHub:

**[Report a vulnerability](https://github.com/IsmailElbery/laravel-migration-data-check/security/advisories/new)**

Include the package version, the Laravel, PHP and MySQL or PostgreSQL versions, and the smallest migration that reproduces the problem. You will get a first answer within 7 days. Once a fix is released, the advisory is published with credit to you, unless you prefer to stay anonymous.

## What counts as a vulnerability here

This package connects to a database that usually holds production data. Its security promises are:

1. **No data leaves through the report.** No row value, SQL, binding, exception message or credential appears in any output format (text, JSON, GitHub annotations, stderr).
2. **No database is written.** All reads happen in a read-only transaction that is rolled back, on every connection (`migration:drift` reads two).
3. **The migration is never executed.** Its PHP is only parsed.
4. **`migration:drift --generate` writes one new file and nothing else.** It never overwrites a file, never runs the migration it writes, and no database name can inject code into it.

For example, these are security issues:

- A stored value, a password or an exception message appearing in any output
- A migration that makes the package execute its code, or write to the inspected database
- A way to make `--file` read a file outside `database/migrations`, or `--pending` read a file outside the migration paths Laravel's migrator knows
- A table, column, index or foreign key name that makes the file written by `--generate` run code of its choosing, or makes `--generate` write or overwrite a file other than a new one in `database/migrations`
- A default value or comment appearing in a `migration:drift` report or in the file written by `--generate`

These are **not** vulnerabilities in this package:

- Running the command in CI with database secrets on untrusted pull-request code. `php artisan` boots the application, so that code can read the secrets. See "Running it in CI" in the README.
- Metadata locks taken when the command is pointed at a primary during DDL. The README warns against it, and the lock wait is bounded.
