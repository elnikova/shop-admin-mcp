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

/**
 * README.md with Unix line endings. Used by ReadmeTest and the seeder test.
 */
function readme(): string
{
    return str_replace("\r\n", "\n", file_get_contents(base_path('README.md')));
}

/**
 * The text under a heading line (exact match), up to the next heading of the same or a higher level.
 */
function readmeSection(string $heading): string
{
    $level = strlen(strtok($heading, ' '));
    $lines = explode("\n", readme());
    $start = array_search($heading, $lines, true);

    expect($start)->not->toBeFalse("README has no heading [{$heading}].");

    $section = [];
    foreach (array_slice($lines, $start + 1) as $line) {
        if (preg_match('/^(#{1,6}) /', $line, $m) && strlen($m[1]) <= $level) {
            break;
        }
        $section[] = $line;
    }

    return implode("\n", $section);
}

/**
 * Table rows of a section whose first cell is a `code` value, keyed by that value: the other cells.
 *
 * @return array<string, list<string>>
 */
function readmeTableRows(string $section): array
{
    preg_match_all('/^\|\s*`([^`]+)`\s*\|(.*)\|\s*$/m', $section, $matches, PREG_SET_ORDER);

    $rows = [];
    foreach ($matches as [, $key, $rest]) {
        $rows[$key] = array_map('trim', explode('|', $rest));
    }

    return $rows;
}
