<?php

namespace IsmailElbery\MigrationDataCheck\Parsing;

use IsmailElbery\MigrationDataCheck\Data\Finding;
use IsmailElbery\MigrationDataCheck\Data\Operation;

final readonly class ParsedMigration
{
    /**
     * @param  list<Operation>  $operations  supported operations that can be checked
     * @param  list<Finding>  $findings  REVIEW findings for everything not analyzed
     * @param  list<ConnectionDeclaration>  $connections
     * @param  bool  $blocksProbes  a statement could change the data the checks read: run no probe
     * @param  int  $detected  statements found in up()
     * @param  int  $supported  statements matching a supported operation (including deferred ones)
     * @param  int  $deferred  supported operations not checked because another statement changes the same column
     * @param  list<string>  $touched  "table.column" (column lowercased) of every column a statement changes or indexes
     * @param  list<string>  $createdTables  tables created by Schema::create() with a literal name
     */
    public function __construct(
        public array $operations,
        public array $findings,
        public array $connections,
        public bool $blocksProbes,
        public int $detected,
        public int $supported,
        public int $deferred,
        public array $touched = [],
        public array $createdTables = [],
    ) {}
}
