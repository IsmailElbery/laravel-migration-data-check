<?php

/*
 * Writer B for the metadata-lock test. Runs in its own process with its own
 * connection, because a blocked ALTER would stop a single PHP process.
 *
 * Exit 0 when the ALTER completes, 1 on any error.
 */

$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s',
    getenv('MDC_MYSQL_HOST') ?: '127.0.0.1',
    getenv('MDC_MYSQL_PORT') ?: '3306',
    getenv('MDC_MYSQL_DATABASE') ?: 'mdc_test',
);

try {
    $pdo = new PDO($dsn, getenv('MDC_MYSQL_USERNAME') ?: 'root', getenv('MDC_MYSQL_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->exec('SET SESSION lock_wait_timeout = 10');
    $pdo->exec('ALTER TABLE users ADD COLUMN tmp INT');
    exit(0);
} catch (Throwable) {
    exit(1);
}
