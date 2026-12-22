<?php

namespace IsmailElbery\MigrationDataCheck\Environment;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Parsing\ConnectionDeclaration;
use IsmailElbery\MigrationDataCheck\Rules\Findings;

/**
 * Decides, from literal declarations in the migration, whether it runs on the
 * target connection. The inspector connection is never part of the decision.
 *
 * | Declaration                              | Decision           |
 * |------------------------------------------|--------------------|
 * | none                                     | use the target     |
 * | literal name(s), all equal to the target | continue           |
 * | a literal name different from the target | REVIEW whole file  |
 * | computed name, or several distinct names | REVIEW whole file  |
 */
final class ConnectionPolicy
{
    /** @param list<ConnectionDeclaration> $declarations */
    public function decide(array $declarations, string $target): ?Finding
    {
        foreach ($declarations as $declaration) {
            if ($declaration->name === null) {
                return Findings::connectionOverride('computed_connection', $declaration->line);
            }
        }

        $names = array_values(array_unique(array_map(fn ($d) => $d->name, $declarations)));

        if (count($names) > 1) {
            return Findings::connectionOverride('multiple_connections', $declarations[0]->line);
        }

        if ($names !== [] && $names[0] !== $target) {
            return Findings::connectionOverride('connection_mismatch', $declarations[0]->line);
        }

        return null;
    }
}
