# Contributing

Thanks for helping. Bug reports, fixes and small focused features are welcome. For a larger change, such as a new rule, please open an issue first so we can agree on the approach.

## Running the tests

```bash
composer install
composer test
```

Only the parser and environment unit tests run without a database. The MySQL tests are skipped unless `MDC_MYSQL_HOST` is set, and the PostgreSQL tests (`tests/Feature/Postgres`) unless `MDC_PG_HOST` is set:

```bash
docker run -d --name mdc-mysql -p 3306:3306 -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MYSQL_DATABASE=mdc_test mysql:8.4
docker run -d --name mdc-pg -p 5432:5432 -e POSTGRES_PASSWORD=postgres -e POSTGRES_DB=mdc_test postgres:17

MDC_MYSQL_HOST=127.0.0.1 MDC_MYSQL_DATABASE=mdc_test MDC_MYSQL_USERNAME=root \
MDC_PG_HOST=127.0.0.1 MDC_PG_DATABASE=mdc_test MDC_PG_USERNAME=postgres MDC_PG_PASSWORD=postgres \
composer test
```

The tests create a read-only user named `mdc_inspector` on each server, and drop and recreate tables (on PostgreSQL, the whole `public` schema) in that database. **Use a throwaway database.**

CI runs every supported Laravel and PHP combination against MySQL 8.4 and PostgreSQL 14 and 17, and fails on skipped tests, so a pull request may fail on a version you did not test locally. The job name shows which one.

## Pull requests

- **Add a test for every change.** A bug fix should come with a test that fails without the fix. A rule change needs a test on each server, ideally one that runs the migration for real (see `tests/Feature/RulesPredictionTest.php` and `tests/Feature/Postgres/PostgresPredictionTest.php`).
- **Never put data in output.** Findings and errors are built from fixed text and identifiers only. Exception messages are never printed. See [SECURITY.md](SECURITY.md).
- **Never execute migration code.** The parser only reads the syntax tree.
- **When unsure, report REVIEW.** A guessed PASS is worse than an honest "not analyzed".
- **Add a line under `[Unreleased]` in [CHANGELOG.md](CHANGELOG.md)** describing the change for users.

## Reporting a bug

Include the package version, the Laravel, PHP and MySQL or PostgreSQL versions, the JSON output (`--format=json`) and the smallest migration that reproduces the problem. Replace real table and column names if they are sensitive.

Security problems should not be reported as issues. See [SECURITY.md](SECURITY.md).
