<?php

use App\Enums\OrderStatus;
use App\Mcp\Servers\ShopServer;
use App\Mcp\Tools\ListOrdersTool;
use App\Providers\AppServiceProvider;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Transport\FakeTransporter;

/*
 * Keeps README.md in step with the code: names, arguments, defaults and numbers.
 * Wording is never checked, so the prose can be edited freely.
 */

/**
 * @return array{tools: array<string, Tool>, prompts: array<string, Prompt>}
 */
function shopPrimitives(): array
{
    $context = app(ShopServer::class, ['transport' => new FakeTransporter])->createContext();

    return [
        'tools' => $context->tools()->keyBy(fn (Tool $tool): string => $tool->name())->all(),
        'prompts' => $context->prompts()->keyBy(fn (Prompt $prompt): string => $prompt->name())->all(),
    ];
}

it('lists every tool and prompt of ShopServer, and nothing else, in "What it does"', function () {
    ['tools' => $tools, 'prompts' => $prompts] = shopPrimitives();

    $rows = readmeTableRows(readmeSection('## What it does'));

    expect(array_keys($rows))->toEqualCanonicalizing([...array_keys($tools), ...array_keys($prompts)]);

    foreach ($rows as $name => $cells) {
        expect($cells[0])->toBe(isset($tools[$name]) ? 'tool' : 'prompt');
    }
});

it('documents exactly the arguments of every tool, with its defaults and limits', function () {
    foreach (shopPrimitives()['tools'] as $name => $tool) {
        $properties = (array) $tool->toArray()['inputSchema']['properties'];
        $rows = readmeTableRows(readmeSection("### `{$name}`"));

        expect(array_keys($rows))->toEqualCanonicalizing(array_keys($properties), "Arguments of [{$name}] in README.");

        foreach ($properties as $argument => $schema) {
            $schema = (array) $schema;
            [$type, $default, $notes] = $rows[$argument];

            expect($type)->toContain($schema['type'] === 'array' ? 'array' : $schema['type']);

            if (array_key_exists('default', $schema)) {
                // A string default is written without quotes (newest), others as PHP literals (true, 20).
                $expected = is_string($schema['default']) ? $schema['default'] : var_export($schema['default'], true);

                expect($default)->toBe($expected, "Default of [{$name}.{$argument}] in README.");
            }

            if ($argument === 'limit') {
                expect($default)->toBe((string) ListOrdersTool::DEFAULT_LIMIT)
                    ->and($notes)->toContain('1 to '.ListOrdersTool::MAX_LIMIT);
            }
        }
    }
});

it('documents exactly the arguments of every prompt and whether they are required', function () {
    foreach (shopPrimitives()['prompts'] as $name => $prompt) {
        $arguments = collect($prompt->toArray()['arguments'])->keyBy('name');
        $rows = readmeTableRows(readmeSection("## Prompt `{$name}`"));

        expect(array_keys($rows))->toEqualCanonicalizing($arguments->keys()->all(), "Arguments of prompt [{$name}] in README.");

        foreach ($rows as $argument => $cells) {
            expect($cells[0])->toBe($arguments[$argument]['required'] ? 'yes' : 'no');
        }
    }
});

it('names every order status', function () {
    preg_match('/^Order statuses: (.+)$/m', readmeSection('## Tools reference'), $match);
    preg_match_all('/`([^`]+)`/', $match[1] ?? '', $statuses);

    expect($statuses[1])->toEqualCanonicalizing(OrderStatus::values());
});

it('shows the seeder numbers, and status counts that add up to all orders', function () {
    $section = readmeSection('## Demo data');

    foreach ([DatabaseSeeder::CUSTOMERS, DatabaseSeeder::PRODUCTS, DatabaseSeeder::PRODUCTS_WITHOUT_IMAGES, DatabaseSeeder::ORDERS] as $number) {
        expect($section)->toMatch('/^\|[^|\n]+\|\s*'.$number.'\s*\|$/m');
    }

    $byStatus = array_map(fn (array $cells): int => (int) $cells[0], readmeTableRows($section));

    expect(array_keys($byStatus))->toEqualCanonicalizing(OrderStatus::values())
        ->and(array_sum($byStatus))->toBe(DatabaseSeeder::ORDERS);
});

it('states the rate limit of the HTTP route', function () {
    expect(readmeSection('## Security and privacy'))
        ->toMatch('/\b'.AppServiceProvider::MCP_REQUESTS_PER_MINUTE.'\b/')
        ->toMatch('/\b429\b/')
        ->toMatch('/\b401\b/');
});

it('uses only artisan commands and routes that exist', function () {
    preg_match_all('/php artisan ([a-z][a-z:-]*)/', readme(), $commands);
    $available = array_keys(Artisan::all());

    expect($commands[1])->not->toBeEmpty();
    foreach (array_unique($commands[1]) as $command) {
        expect($available)->toContain($command);
    }

    preg_match_all('#/mcp/[a-z-]+#', readme(), $paths);
    foreach (array_unique($paths[0]) as $path) {
        expect(Route::getRoutes()->match(request()->create($path, 'POST'))->uri())->toBe(ltrim($path, '/'));
    }

    expect(readme())->toContain('mcp:start shop')
        ->toContain('mcp:inspector mcp/shop');
});

it('has valid Claude Desktop configs that start the shop server through an absolute artisan path', function () {
    preg_match_all('/```json\n(.*?)```/s', readmeSection('### Claude Desktop (stdio, no token)'), $blocks);

    expect($blocks[1])->toHaveCount(2);

    foreach ($blocks[1] as $json) {
        $config = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $args = $config['mcpServers']['shop']['args'];

        expect($config['mcpServers']['shop']['command'])->toBe('php')
            ->and(array_slice($args, 1))->toBe(['mcp:start', 'shop'])
            ->and($args[0])->toMatch('#^(<ABSOLUTE_PATH_TO_PROJECT>/|[A-Z]:\\\\).*artisan$#');
    }
});

it('shows only local images that exist, in <img> and in every srcset entry', function () {
    preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"/i', readme(), $sources);
    preg_match_all('/\bsrcset="([^"]+)"/i', readme(), $sourceSets);
    preg_match_all('/!\[[^\]]*\]\(([^)\s]+)/', readme(), $markdownImages);

    $paths = [...$sources[1], ...$markdownImages[1]];
    foreach ($sourceSets[1] as $sourceSet) {
        // "a.png 1x, b.png 2x": each entry is a URL, optionally followed by a descriptor.
        foreach (explode(',', $sourceSet) as $entry) {
            $paths[] = strtok(trim($entry), ' ');
        }
    }

    $localPaths = array_unique(array_filter($paths, fn (string $path): bool => ! preg_match('#^[a-z][a-z0-9+.-]*:#i', $path)));

    expect($localPaths)->not->toBeEmpty();
    foreach ($localPaths as $path) {
        expect(base_path($path))->toBeFile("README image [{$path}] does not exist.");
    }
});

it('has a CI badge for a workflow that exists', function () {
    preg_match_all('#actions/workflows/([^/\s)"]+)/badge\.svg#', readme(), $workflows);

    expect($workflows[1])->not->toBeEmpty();
    foreach (array_unique($workflows[1]) as $workflow) {
        expect(base_path(".github/workflows/{$workflow}"))->toBeFile("Badge workflow [{$workflow}] does not exist.");
    }
});

it('contains no real token, only the <token> placeholder', function () {
    expect(readme())->not->toMatch('/\d+\|[A-Za-z0-9]{40,}/');

    preg_match_all('/Authorization: Bearer (\S+?)["`\s]/', readme(), $tokens);

    expect($tokens[1])->not->toBeEmpty()
        ->and(array_values(array_unique($tokens[1])))->toBe(['<token>']);
});
