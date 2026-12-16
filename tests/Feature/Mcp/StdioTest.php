<?php

use Illuminate\Support\Facades\Process;

/**
 * Smoke test of the local stdio transport (spec criterion 14): a real
 * `php artisan mcp:start shop` process answers tools/list without any token.
 */
it('lists the 3 tools over stdio without a token', function () {
    $messages = collect([
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new stdClass,
            'clientInfo' => ['name' => 'stdio-smoke-test', 'version' => '1.0'],
        ]],
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new stdClass],
    ])->map(fn (array $message): string => json_encode($message))->implode("\n")."\n";

    $result = Process::path(base_path())
        ->timeout(60)
        ->input($messages)
        ->run([PHP_BINARY, 'artisan', 'mcp:start', 'shop']);

    $toolsList = collect(preg_split('/\R/', trim($result->output())))
        ->map(fn (string $line): ?array => json_decode($line, true))
        ->first(fn (?array $message): bool => ($message['id'] ?? null) === 2);

    expect($toolsList)->not->toBeNull('No tools/list answer. Output: '.$result->output().' Errors: '.$result->errorOutput())
        ->and(collect($toolsList['result']['tools'])->pluck('name')->sort()->values()->all())
        ->toBe(['count-orders-by-status', 'list-orders', 'list-products-without-images']);
});
