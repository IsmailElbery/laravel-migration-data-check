<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use IsmailElbery\MigrationDataCheck\Tests\Support\CapturedOutput;
use IsmailElbery\MigrationDataCheck\Tests\TestCase;

/**
 * --pending: every pending migration, in migrate's order, in one snapshot.
 * Where it matters, the batch then really runs with php artisan migrate.
 */
final class PendingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture()->unprepared('SET FOREIGN_KEY_CHECKS = 0; DROP TABLE IF EXISTS posts, teams; SET FOREIGN_KEY_CHECKS = 1');
        @unlink($this->schemaDump());
    }

    protected function tearDown(): void
    {
        if (self::mysqlConfigured() && isset($this->app)) {
            $this->fixture()->unprepared('SET FOREIGN_KEY_CHECKS = 0; DROP TABLE IF EXISTS posts, teams; SET FOREIGN_KEY_CHECKS = 1');
            @unlink($this->schemaDump());
        }

        parent::tearDown();
    }

    private function schemaDump(): string
    {
        return $this->migrationsPath.'/schema/mysql-schema.sql';
    }

    /** @return array{exit: int, stdout: string, stderr: string, json: ?array} */
    private function pending(string $format = 'json', array $options = []): array
    {
        $output = new CapturedOutput;
        $exit = Artisan::call('migration:data-check', ['--pending' => true, '--connection' => 'preflight', '--format' => $format] + $options, $output);

        return [
            'exit' => $exit,
            'stdout' => $output->stdout(),
            'stderr' => $output->stderr(),
            'json' => $format === 'json' ? json_decode($output->stdout(), true, flags: JSON_THROW_ON_ERROR) : null,
        ];
    }

    private function migration(string $name, string $up): void
    {
        $this->installMigration($name, <<<PHP
        <?php

        use Illuminate\\Database\\Migrations\\Migration;
        use Illuminate\\Database\\Schema\\Blueprint;
        use Illuminate\\Support\\Facades\\DB;
        use Illuminate\\Support\\Facades\\Schema;

        return new class extends Migration {
            public function up(): void
            {
                {$up}
            }
        };
        PHP);
    }

    private function table(string $table, string $body): string
    {
        return "Schema::table('{$table}', function (Blueprint \$table) { {$body} });";
    }

    private function recordAsRun(string ...$names): void
    {
        $this->fixture()->unprepared('CREATE TABLE IF NOT EXISTS migrations (id INT AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(255), batch INT)');
        foreach ($names as $name) {
            $this->fixture()->insert('INSERT INTO migrations (migration, batch) VALUES (?, 1)', [$name]);
        }
    }

    /** @return list<string> "file: CODE STATUS reason" for every finding, in order */
    private static function findings(array $json): array
    {
        $all = [];
        foreach ($json['files'] as $file) {
            foreach ($file['findings'] as $f) {
                $all[] = trim(basename($file['file']).': '.$f['code'].' '.$f['status'].' '.($f['reason'] ?? ''));
            }
        }

        return $all;
    }

    /** Runs php artisan migrate for real; returns the MySQL error number, or null. */
    private function migrate(): ?int
    {
        try {
            Artisan::call('migrate', ['--force' => true]);

            return null;
        } catch (QueryException $e) {
            return (int) $e->errorInfo[1];
        }
    }

    public function test_nothing_pending_is_a_pass(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_a.php', $this->table('users', "\$table->unique('email');"));
        $this->recordAsRun('2026_01_01_000001_a');

        $r = $this->pending();

        self::assertSame(0, $r['exit']);
        self::assertSame(['pending', 'PASS', 'complete', []], [$r['json']['mode'], $r['json']['status'], $r['json']['coverage'], $r['json']['files']]);
        self::assertSame(0, $r['json']['summary']['files']);
    }

    public function test_only_pending_files_are_checked_in_run_order(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000003_c.php', $this->table('users', "\$table->string('nickname', 20)->nullable()->change();"));
        $this->migration('2026_01_01_000001_a.php', $this->table('users', "\$table->unique('phone');"));
        $this->migration('2026_01_01_000002_b.php', $this->table('users', "\$table->unique('email');"));
        $this->recordAsRun('2026_01_01_000001_a');

        $r = $this->pending();

        self::assertSame(1, $r['exit']);
        self::assertSame(['database/migrations/2026_01_01_000002_b.php', 'database/migrations/2026_01_01_000003_c.php'], array_column($r['json']['files'], 'file'));
        self::assertSame(['2026_01_01_000002_b.php: DC001 CONFLICT', '2026_01_01_000003_c.php: DC003 CONFLICT'], self::findings($r['json']));
        self::assertSame(['CONFLICT', 'CONFLICT'], array_column($r['json']['files'], 'status'));
        self::assertSame('complete', $r['json']['coverage']);
        self::assertSame(['files' => 2, 'conflicts' => 2, 'reviews' => 0, 'errors' => 0], array_intersect_key($r['json']['summary'], array_flip(['files', 'conflicts', 'reviews', 'errors'])));
        self::assertArrayNotHasKey('schema_version', $r['json']['files'][0]);
        self::assertStringStartsWith('migration:data-check CONFLICT (exit 1), 2 pending', $r['stderr']);
    }

    public function test_a_backfill_before_not_null_turns_the_conflict_into_a_review(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_backfill.php', "DB::table('users')->whereNull('phone')->update(['phone' => '000']);");
        $this->migration('2026_01_01_000002_constrain.php', $this->table('users', "\$table->string('phone', 30)->comment('E.164 without plus sign')->change();"));

        $r = $this->pending();

        self::assertSame(2, $r['exit'], 'not a CONFLICT: the backfill may fix the data');
        self::assertSame([
            '2026_01_01_000001_backfill.php: DC010 REVIEW raw_statement',
            '2026_01_01_000002_constrain.php: DC002 REVIEW earlier_unanalyzed_migration',
        ], self::findings($r['json']));
        self::assertStringContainsString('2026_01_01_000001_backfill.php runs first', $r['json']['files'][1]['findings'][0]['message']);

        self::assertNull($this->migrate(), 'the batch really succeeds');
    }

    public function test_the_same_conflict_without_a_backfill_stays_a_conflict(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_unrelated.php', $this->table('users', "\$table->string('nickname', 100)->nullable()->comment('x')->change();"));
        $this->migration('2026_01_01_000002_constrain.php', $this->table('users', "\$table->string('phone', 30)->comment('E.164 without plus sign')->change();"));

        $r = $this->pending();

        self::assertSame(1, $r['exit']);
        self::assertContains('2026_01_01_000002_constrain.php: DC002 CONFLICT', self::findings($r['json']));
        self::assertSame(1138, $this->migrate(), 'the batch really fails');
    }

    public function test_a_column_changed_by_an_earlier_migration_is_not_checked_again(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_widen.php', $this->table('users', "\$table->string('nickname', 150)->nullable()->change();"));
        $this->migration('2026_01_01_000002_unique.php', $this->table('users', "\$table->unique('nickname');"));

        $r = $this->pending();

        self::assertSame(['2026_01_01_000002_unique.php: DC010 REVIEW changed_by_earlier_migration'], self::findings($r['json']));
        self::assertSame(2, $r['exit']);
    }

    public function test_tables_created_earlier_are_empty(): void
    {
        $this->createUsersFixture();
        $this->fixture()->unprepared('CREATE TABLE posts (id INT PRIMARY KEY, team_id BIGINT UNSIGNED NULL) ENGINE=InnoDB');
        $this->fixture()->unprepared('INSERT INTO posts VALUES (1, 7), (2, NULL)');
        $this->migration('2026_01_01_000001_teams.php', "Schema::create('teams', function (Blueprint \$table) { \$table->id(); \$table->string('name'); });");
        $this->migration('2026_01_01_000002_team_names.php', $this->table('teams', "\$table->unique('name');"));
        $this->migration('2026_01_01_000003_posts.php', $this->table('posts', "\$table->foreign('team_id')->references('id')->on('teams');"));

        $r = $this->pending();

        self::assertSame(['2026_01_01_000003_posts.php: DC005 CONFLICT orphans'], self::findings($r['json']), 'teams will be empty: post 1 points to nothing');
        self::assertSame(['PASS', 'PASS', 'CONFLICT'], array_column($r['json']['files'], 'status'));
        self::assertSame(1452, $this->migrate(), 'the batch really fails on the foreign key');
    }

    public function test_one_file_on_another_connection_does_not_stop_the_others(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_other.php', "Schema::connection('reporting')->table('users', function (Blueprint \$table) { \$table->unique('email'); });");
        $this->migration('2026_01_01_000002_mine.php', $this->table('users', "\$table->unique('email');"));

        $r = $this->pending();

        self::assertSame(['2026_01_01_000001_other.php: DC012 REVIEW connection_mismatch', '2026_01_01_000002_mine.php: DC001 CONFLICT'], self::findings($r['json']));
        self::assertSame(1, $r['exit']);
    }

    public function test_a_schema_dump_on_a_fresh_database_is_an_error(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_a.php', $this->table('users', "\$table->unique('email');"));
        @mkdir(dirname($this->schemaDump()), 0777, true);
        file_put_contents($this->schemaDump(), '-- dump');

        $r = $this->pending();

        self::assertSame(3, $r['exit']);
        self::assertSame(['SCHEMA_DUMP_NOT_SUPPORTED'], array_column($r['json']['errors'], 'code'));
        self::assertSame([], $r['json']['files']);
    }

    public function test_a_probe_error_is_attributed_to_its_file(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_a.php', $this->table('users', "\$table->string('nickname', 20)->nullable()->change();"));
        $this->migration('2026_01_01_000002_b.php', $this->table('users', "\$table->unique('email');"));

        $killed = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $event) use (&$killed) {
            if (! $killed && $event->connectionName === 'preflight' && stripos($event->sql, 'char_length') !== false) {
                $killed = true;
                $id = $event->connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
                $this->fixture()->unprepared("KILL {$id}");
            }
        });

        $r = $this->pending();

        self::assertTrue($killed);
        self::assertSame(1, $r['exit'], 'the truncation found before the connection dropped is still a CONFLICT');
        [$a, $b] = $r['json']['files'];
        self::assertSame(['CONFLICT', 'complete'], [$a['status'], $a['coverage']], 'its probe finished before the kill');
        self::assertSame(['ERROR', 'none'], [$b['status'], $b['coverage']]);
        self::assertSame([['file' => 'database/migrations/2026_01_01_000002_b.php', 'code' => 'CONNECTION_LOST']], array_map(fn ($e) => ['file' => $e['file'], 'code' => $e['code']], $b['errors']));
        self::assertSame(['ROLLBACK_FAILED'], array_column($r['json']['errors'], 'code'), 'cleanup errors belong to the whole run');
        self::assertSame('partial', $r['json']['coverage']);
    }

    public function test_text_and_github_formats(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_a.php', $this->table('users', "\$table->unique('email');"));
        $this->migration('2026_01_01_000002_b.php', "Schema::create('teams', function (Blueprint \$table) { \$table->id(); });");

        $text = $this->pending('text');
        self::assertStringContainsString('Migration data check: 2 pending migrations', $text['stdout']);
        self::assertStringContainsString('database/migrations/2026_01_01_000001_a.php  CONFLICT', $text['stdout']);
        self::assertStringContainsString('database/migrations/2026_01_01_000002_b.php  PASS', $text['stdout']);

        $github = $this->pending('github', ['--path-prefix' => 'api']);
        self::assertStringStartsWith('::error file=api/database/migrations/2026_01_01_000001_a.php,line=', $github['stdout']);
        self::assertSame(1, substr_count($github['stdout'], '::'.'error'));
    }

    public function test_schema_create_in_single_file_mode(): void
    {
        $this->migration('2026_01_01_000001_teams.php', "Schema::create('teams', function (Blueprint \$table) { \$table->id(); });");

        $check = function (): array {
            $output = new CapturedOutput;
            $exit = Artisan::call('migration:data-check', ['--file' => '2026_01_01_000001_teams.php', '--connection' => 'preflight', '--format' => 'json'], $output);

            return [$exit, json_decode($output->stdout(), true, flags: JSON_THROW_ON_ERROR)];
        };

        [$exit, $json] = $check();
        self::assertSame([0, 'PASS', 'complete'], [$exit, $json['status'], $json['coverage']], json_encode($json['errors']));

        $this->fixture()->unprepared('CREATE TABLE teams (id INT PRIMARY KEY)');
        [$exit, $json] = $check();
        self::assertSame(2, $exit);
        self::assertSame(['table_exists'], array_column($json['findings'], 'reason'));
    }

    public function test_later_migrations_use_the_new_name_of_a_renamed_column(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_rename.php', $this->table('users', "\$table->renameColumn('email', 'contact_email');"));
        $this->migration('2026_01_01_000002_unique.php', $this->table('users', "\$table->unique('contact_email');"));
        $this->migration('2026_01_01_000003_old_name.php', $this->table('users', "\$table->unique('email');"));

        $r = $this->pending();

        self::assertSame([
            '2026_01_01_000002_unique.php: DC001 CONFLICT',
            '2026_01_01_000003_old_name.php: DC011 REVIEW missing_column',
        ], self::findings($r['json']), 'the duplicates are read from the email column; the old name is gone');
        self::assertSame(['PASS', 'CONFLICT', 'REVIEW'], array_column($r['json']['files'], 'status'));
        self::assertSame(1062, $this->migrate(), 'the batch really fails on the unique index');
    }

    public function test_a_renamed_column_that_was_changed_earlier_is_not_checked_again(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_widen.php', $this->table('users', "\$table->string('nickname', 150)->nullable()->change();"));
        $this->migration('2026_01_01_000002_rename.php', $this->table('users', "\$table->renameColumn('nickname', 'nick');"));
        $this->migration('2026_01_01_000003_unique.php', $this->table('users', "\$table->unique('nick');"));

        $r = $this->pending();

        self::assertSame(['2026_01_01_000003_unique.php: DC010 REVIEW changed_by_earlier_migration'], self::findings($r['json']));
    }

    public function test_rename_in_single_file_mode(): void
    {
        $this->createUsersFixture();
        $this->migration('2026_01_01_000001_rename.php', $this->table('users', "\$table->renameColumn('nickname', 'nick');"));
        $this->migration('2026_01_01_000002_clash.php', $this->table('users', "\$table->renameColumn('nickname', 'phone');"));

        $check = function (string $file): array {
            $output = new CapturedOutput;
            $exit = Artisan::call('migration:data-check', ['--file' => $file, '--connection' => 'preflight', '--format' => 'json'], $output);

            return [$exit, json_decode($output->stdout(), true, flags: JSON_THROW_ON_ERROR)];
        };

        [$exit, $json] = $check('2026_01_01_000001_rename.php');
        self::assertSame([0, 'PASS', 'complete', []], [$exit, $json['status'], $json['coverage'], $json['findings']]);

        [$exit, $json] = $check('2026_01_01_000002_clash.php');
        self::assertSame(['DC011 REVIEW column_exists'], array_map(fn ($f) => $f['code'].' '.$f['status'].' '.$f['reason'], $json['findings']));
    }

    public function test_file_and_pending_together_are_invalid(): void
    {
        $output = new CapturedOutput;
        $exit = Artisan::call('migration:data-check', ['--pending' => true, '--file' => 'x.php', '--connection' => 'preflight', '--format' => 'json'], $output);

        self::assertSame(3, $exit);
        self::assertStringContainsString('INVALID_ARGUMENTS', $output->stdout());
    }
}
