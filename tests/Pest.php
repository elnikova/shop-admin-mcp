<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Row count of every table in the test database, read from the database itself,
 * so tables added by later migrations are covered without changing the tests.
 * Used to prove a tool does not write (spec criterion 12).
 *
 * @return array<string, int>
 */
function tableRowCounts(): array
{
    $tables = Schema::getTableListing(schemaQualified: false);
    sort($tables);

    return collect($tables)
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
        ->all();
}
