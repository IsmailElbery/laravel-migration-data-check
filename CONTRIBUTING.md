# Contributing

Thanks for helping. Bug reports, fixes and small focused features are welcome. For a larger change, such as a new rule, please open an issue first so we can agree on the approach.

## Running the tests

```bash
composer install
composer test
```

Only the parser and environment unit tests run without a database. The rest need a MySQL 8 server and are skipped unless `MDC_MYSQL_HOST` is set:

```bash
docker run -d --name mdc-mysql -p 3306:3306 -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MYSQL_DATABASE=mdc_test mysql:8.4

MDC_MYSQL_HOST=127.0.0.1 MDC_MYSQL_DATABASE=mdc_test MDC_MYSQL_USERNAME=root composer test
```

The tests create a `SELECT`-only user named `mdc_inspector` and drop and recreate tables in that database. **Use a throwaway database.**

CI runs every supported Laravel and PHP combination against MySQL 8.4 and fails on skipped tests, so a pull request may fail on a version you did not test locally. The job name shows which one.

## Pull requests

- **Add a test for every change.** A bug fix should come with a test that fails without the fix. A rule change needs a MySQL test, ideally one that runs the migration for real (see `tests/Feature/PredictionTest.php`).
- **Never put data in output.** Findings and errors are built from fixed text and identifiers only. Exception messages are never printed. See [SECURITY.md](SECURITY.md).
- **Never execute migration code.** The parser only reads the syntax tree.
- **When unsure, report REVIEW.** A guessed PASS is worse than an honest "not analyzed".
- **Add a line under `[Unreleased]` in [CHANGELOG.md](CHANGELOG.md)** describing the change for users.

## Reporting a bug

Include the package version, the Laravel, PHP and MySQL versions, the JSON output (`--format=json`) and the smallest migration that reproduces the problem. Replace real table and column names if they are sensitive.

Security problems should not be reported as issues. See [SECURITY.md](SECURITY.md).
