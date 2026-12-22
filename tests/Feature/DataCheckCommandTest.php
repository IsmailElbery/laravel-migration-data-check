<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;

/**
 * Checkpoint 4: the command end to end, through the SELECT-only account.
 */
final class DataCheckCommandTest extends TestCase
{
    private const FIXTURE = '2026_01_01_000001_constrain_users.php';

    /** Values from tests/Fixtures/users.sql plus credentials: none may ever appear in output. */
    private const SECRETS = [
        'dev@example.test', 'DEV@example.test', 'E.164', 'a-nickname-that-is', 'short', '111', '333', '444',
        self::INSPECTOR_PASSWORD,
    ];

    /** @return array{exit: int, stdout: string, stderr: string, json: ?array} */
    private function check(string $file, array $options = [], string $format = 'json'): array
    {
        $output = new CapturedOutput;
        $exit = Artisan::call('migration:data-check', array_merge(
            ['--file' => $file, '--connection' => 'preflight', '--format' => $format], $options,
        ), $output);

        $stdout = $output->stdout();

        return [
            'exit' => $exit,
            'stdout' => $stdout,
            'stderr' => $output->stderr(),
            'json' => $format === 'json' ? json_decode($stdout, true, flags: JSON_THROW_ON_ERROR) : null,
        ];
    }

    /** @return list<string> e.g. "DC001 CONFLICT 11" */
    private static function findings(array $json): array
    {
        return array_map(fn ($f) => trim($f['code'].' '.$f['status'].' '.($f['line'] ?? '')), $json['findings']);
    }

    private function migration(string $body, string $class = ''): string
    {
        return <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            {$class}
            public function up(): void
            {
                Schema::table('users', function (Blueprint \$table) {
                    {$body}
                });
            }
        };
        PHP;
    }

    private function correctFixtureData(): void
    {
        $this->fixture()->update("UPDATE users SET email = 'other@example.test', phone = '222', nickname = 'short-two' WHERE id = 2");
    }

    public function test_the_guide_fixture_reports_every_conflict(): void
    {
        $this->createUsersFixture();
        $this->installMigration(self::FIXTURE);

        $r = $this->check(self::FIXTURE);
        $json = $r['json'];

        self::assertSame(1, $r['exit']);
        self::assertSame('CONFLICT', $json['status']);
        self::assertSame(1, $json['exit_code']);
        self::assertSame('complete', $json['coverage']);
        self::assertFalse($json['has_errors']);
        self::assertSame(['DC001 CONFLICT 11', 'DC002 CONFLICT 12', 'DC004 REVIEW 12', 'DC003 CONFLICT 13'], self::findings($json));
        self::assertSame(['comment'], $json['findings'][2]['attributes']);
        self::assertSame(5, $json['checks_planned']);
        self::assertSame(5, $json['checks_completed']);
        self::assertSame(3, $json['operations_detected']);
        self::assertSame(3, $json['operations_supported']);
        self::assertSame(0, $json['operations_skipped']);
        self::assertSame(['conflicts' => 3, 'reviews' => 1, 'errors' => 0], array_intersect_key($json['summary'], array_flip(['conflicts', 'reviews', 'errors'])));
        self::assertSame('repeatable-read, read-only', $json['environment']['snapshot']);
        self::assertSame('enabled', $json['environment']['migration_strict_mode']);
        self::assertSame(1, $json['schema_version']);
        self::assertStringStartsWith('migration:data-check CONFLICT (exit 1)', $r['stderr']);
    }

    public function test_the_corrected_fixture_passes(): void
    {
        $this->createUsersFixture();
        $this->correctFixtureData();
        $this->installMigration('pass.php', $this->migration(<<<'PHP'
            $table->unique('email');
            $table->string('phone', 30)->comment('E.164 without plus sign')->change();
            $table->string('nickname', 20)->nullable()->change();
        PHP));

        $r = $this->check('pass.php');

        self::assertSame(0, $r['exit'], $r['stdout']);
        self::assertSame('PASS', $r['json']['status']);
        self::assertSame('complete', $r['json']['coverage']);
        self::assertSame([], $r['json']['findings']);
        self::assertSame([], $r['json']['errors']);

        $text = $this->check('pass.php', [], 'text');
        self::assertSame(0, $text['exit']);
        self::assertStringContainsString('PASS means the implemented checks', $text['stdout']);
    }

    public function test_review_exits_2_unless_allowed(): void
    {
        $this->createUsersFixture();
        $this->correctFixtureData();
        $this->installMigration('review.php', $this->migration('$table->string(\'phone\', 30)->change();'));

        $r = $this->check('review.php');
        self::assertSame(2, $r['exit']);
        self::assertSame('REVIEW', $r['json']['status']);
        self::assertSame(['DC004 REVIEW 12'], self::findings($r['json']));

        $allowed = $this->check('review.php', ['--allow-review' => true]);
        self::assertSame(0, $allowed['exit']);
        self::assertSame('REVIEW', $allowed['json']['status'], 'the status is unchanged, only the exit code');
        self::assertSame(0, $allowed['json']['exit_code']);
    }

    public function test_an_applied_migration_is_not_probed(): void
    {
        $this->createUsersFixture();
        $this->installMigration(self::FIXTURE);
        $this->fixture()->unprepared('CREATE TABLE migrations (id INT AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(255), batch INT)');
        $this->fixture()->insert("INSERT INTO migrations (migration, batch) VALUES ('2026_01_01_000001_constrain_users', 1)");

        $r = $this->check(self::FIXTURE);

        self::assertSame(2, $r['exit']);
        self::assertSame(['DC101 REVIEW'], self::findings($r['json']));
        self::assertSame('none', $r['json']['coverage']);
        self::assertSame(0, $r['json']['checks_planned']);
        self::assertSame(3, $r['json']['operations_skipped']);
    }

    public function test_non_strict_mode_is_reported_and_truncation_is_still_a_conflict(): void
    {
        config()->set('database.connections.mysql.strict', false);
        $this->createUsersFixture();
        $this->installMigration(self::FIXTURE);

        $r = $this->check(self::FIXTURE);

        self::assertSame(1, $r['exit']);
        self::assertContains('DC100 REVIEW', self::findings($r['json']));
        self::assertSame('disabled', $r['json']['environment']['migration_strict_mode']);
        $truncation = array_values(array_filter($r['json']['findings'], fn ($f) => $f['code'] === 'DC003'))[0];
        self::assertStringContainsString('strict', $truncation['message']);
    }

    public function test_a_connection_override_is_never_probed(): void
    {
        $this->createUsersFixture();
        $this->installMigration('other.php', $this->migration('$table->unique(\'email\');', "protected \$connection = 'reporting';"));

        $r = $this->check('other.php');

        self::assertSame(2, $r['exit']);
        self::assertSame('DC012', $r['json']['findings'][0]['code']);
        self::assertSame('connection_mismatch', $r['json']['findings'][0]['reason']);
        self::assertSame(0, $r['json']['summary']['queries']);
        self::assertSame('none', $r['json']['coverage']);
    }

    public function test_migration_connection_option_matches_the_override(): void
    {
        config()->set('database.connections.reporting', config('database.connections.mysql'));
        $this->createUsersFixture();
        $this->installMigration('other.php', $this->migration('$table->unique(\'email\');', "protected \$connection = 'reporting';"));

        $r = $this->check('other.php', ['--migration-connection' => 'reporting']);

        self::assertSame(1, $r['exit']);
        self::assertSame(['DC001 CONFLICT 12'], self::findings($r['json']));
        self::assertSame('reporting', $r['json']['environment']['migration_connection']);
    }

    public function test_charset_conversion_is_not_predicted(): void
    {
        $this->createUsersFixture();
        $this->installMigration('charset.php', $this->migration('$table->string(\'nickname\', 100)->nullable()->charset(\'latin1\')->change();'));

        $r = $this->check('charset.php');

        self::assertSame(2, $r['exit']);
        self::assertSame('DC011', $r['json']['findings'][0]['code']);
        self::assertSame('charset_conversion', $r['json']['findings'][0]['reason']);
        self::assertSame('none', $r['json']['coverage']);
    }

    public function test_a_column_charset_that_differs_from_the_table_is_reported_as_dropped(): void
    {
        $this->fixture()->unprepared('CREATE TABLE users (id INT PRIMARY KEY, nickname VARCHAR(100) CHARACTER SET latin1 NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->installMigration('drops.php', $this->migration('$table->string(\'nickname\', 100)->nullable()->change();'));

        $r = $this->check('drops.php');

        self::assertSame(2, $r['exit']);
        self::assertSame('DC004', $r['json']['findings'][0]['code']);
        self::assertContains('charset', $r['json']['findings'][0]['attributes']);
    }

    public function test_non_innodb_tables_are_skipped(): void
    {
        $this->fixture()->unprepared('CREATE TABLE users (id INT PRIMARY KEY, email VARCHAR(191)) ENGINE=MyISAM');
        $this->installMigration('myisam.php', $this->migration('$table->unique(\'email\');'));

        $r = $this->check('myisam.php');

        self::assertSame(2, $r['exit']);
        self::assertSame('not_innodb', $r['json']['findings'][0]['reason']);
        self::assertSame('none', $r['json']['coverage']);
    }

    public function test_a_lost_connection_after_a_conflict_is_still_a_conflict(): void
    {
        $this->createUsersFixture();
        $this->installMigration(self::FIXTURE);

        $killed = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $event) use (&$killed) {
            if (! $killed && $event->connectionName === 'preflight' && stripos($event->sql, 'group by') !== false) {
                $killed = true;
                $id = $event->connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
                $this->fixture()->unprepared("KILL {$id}");
            }
        });

        $r = $this->check(self::FIXTURE);

        self::assertTrue($killed);
        self::assertSame(1, $r['exit'], 'CONFLICT outranks ERROR');
        self::assertSame('CONFLICT', $r['json']['status']);
        self::assertTrue($r['json']['has_errors']);
        self::assertSame('partial', $r['json']['coverage']);
        self::assertSame(['DC001 CONFLICT 11'], self::findings($r['json']));
        self::assertSame(['CONNECTION_LOST', 'ROLLBACK_FAILED'], array_column($r['json']['errors'], 'code'));
        self::assertSame(1, $r['json']['checks_completed']);
        self::assertStringContainsString('CONNECTION_LOST', $r['stderr']);
    }

    public function test_the_three_formats_agree_and_leak_nothing(): void
    {
        $this->createUsersFixture();
        $this->installMigration(self::FIXTURE);

        $json = $this->check(self::FIXTURE);
        $text = $this->check(self::FIXTURE, [], 'text');
        $github = $this->check(self::FIXTURE, [], 'github');

        self::assertSame([1, 1, 1], [$json['exit'], $text['exit'], $github['exit']]);
        self::assertStringContainsString('Status: CONFLICT (exit 1)', $text['stdout']);
        self::assertStringNotContainsString('PASS means', $text['stdout'], 'the disclaimer is for PASS only');

        $annotations = array_values(array_filter(explode("\n", $github['stdout'])));
        self::assertCount(4, $annotations);
        self::assertStringStartsWith('::error file=database/migrations/'.self::FIXTURE.',line=11,title=DC001 ', $annotations[0]);
        self::assertStringStartsWith('::warning file=database/migrations/'.self::FIXTURE.',line=12,title=DC004 ', $annotations[2]);
        self::assertStringStartsWith('migration:data-check CONFLICT (exit 1)', $github['stderr'], 'diagnostics go to stderr');
        self::assertStringNotContainsString('migration:data-check', $github['stdout']);

        foreach ([$json, $text, $github] as $r) {
            foreach (self::SECRETS as $secret) {
                self::assertStringNotContainsString($secret, $r['stdout'].$r['stderr']);
            }
        }
    }

    public function test_github_paths_use_the_prefix(): void
    {
        $this->createUsersFixture();
        $this->installMigration(self::FIXTURE);

        $r = $this->check(self::FIXTURE, ['--path-prefix' => 'apps/api/'], 'github');

        self::assertStringStartsWith('::error file=apps/api/database/migrations/'.self::FIXTURE.',', $r['stdout']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInput(): iterable
    {
        yield 'missing connection' => [['--file' => self::FIXTURE, '--connection' => ''], 'INVALID_ARGUMENTS'];
        yield 'path in file' => [['--file' => '../'.self::FIXTURE], 'INVALID_ARGUMENTS'];
        yield 'not php' => [['--file' => 'notes.txt'], 'INVALID_ARGUMENTS'];
        yield 'missing file' => [['--file' => 'nope.php'], 'FILE_NOT_FOUND'];
        yield 'unknown target' => [['--file' => self::FIXTURE, '--migration-connection' => 'nope'], 'TARGET_NOT_CONFIGURED'];
        yield 'missing inspection connection' => [['--file' => self::FIXTURE, '--connection' => 'nope'], 'CONNECTION_NOT_CONFIGURED'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidInput')]
    public function test_invalid_input_is_an_error(array $options, string $code): void
    {
        $this->createUsersFixture();
        $this->installMigration(self::FIXTURE);
        $file = $options['--file'];
        unset($options['--file']);

        $r = $this->check($file, $options);

        self::assertSame(3, $r['exit']);
        self::assertSame('ERROR', $r['json']['status']);
        self::assertSame([$code], array_column($r['json']['errors'], 'code'));
    }

    public function test_a_symlink_out_of_the_migrations_folder_is_refused(): void
    {
        $outside = sys_get_temp_dir().'/mdc-outside-'.getmypid().'.php';
        file_put_contents($outside, '<?php return 1;');
        $link = $this->migrationsPath.'/migrations/linked.php';

        if (! @symlink($outside, $link)) {
            self::markTestSkipped('symlinks are not available');
        }

        try {
            $r = $this->check('linked.php');
            self::assertSame(['FILE_OUTSIDE_MIGRATIONS'], array_column($r['json']['errors'], 'code'));
        } finally {
            @unlink($link);
            @unlink($outside);
        }
    }

    public function test_an_unknown_format_is_an_error(): void
    {
        $r = $this->check(self::FIXTURE, [], 'xml');

        self::assertSame(3, $r['exit']);
        self::assertStringContainsString('INVALID_ARGUMENTS', $r['stdout']);
    }
}
