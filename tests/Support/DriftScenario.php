<?php

namespace IsmailElbery\MigrationDataCheck\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use IsmailElbery\MigrationDataCheck\Drift\Difference;

/**
 * The same schema, built by Laravel's Schema builder on any connection, for
 * the drift tests on each server.
 */
final class DriftScenario
{
    public static function build(Connection $db): void
    {
        $schema = $db->getSchemaBuilder();

        $schema->create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
        });

        $schema->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email')->unique();
            $table->string('phone', 20)->nullable()->index();
            $table->decimal('balance', 10, 2)->default(0);
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    /** @param  list<Difference>  $differences */
    public static function summary(array $differences): array
    {
        return array_map(fn (Difference $d) => trim(sprintf('%s %s %s%s %s',
            $d->kind, $d->object, $d->table, $d->name === null ? '' : '.'.$d->name, implode(',', $d->attributes))), $differences);
    }
}
