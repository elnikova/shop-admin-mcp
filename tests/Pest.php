<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * The plain-text Sanctum token ("<id>|<secret>") printed by shop:token.
 */
function shopTokenFromOutput(string $output): string
{
    expect(preg_match_all('/^\d+\|[A-Za-z0-9]{40,}\r?$/m', $output, $matches))->toBe(1);

    return rtrim($matches[0][0], "\r");
}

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
