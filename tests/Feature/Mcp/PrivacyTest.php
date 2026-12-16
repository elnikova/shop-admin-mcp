<?php

use App\Enums\OrderStatus;
use App\Mcp\Servers\ShopServer;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Transport\FakeTransporter;

/*
 * Spec criterion 11: no tool, prompt or resource response contains customer data.
 * The tool list comes from ShopServer itself, so a tool added to the server is checked here
 * without changing this file's loop; it only needs an entry in privacyChecks() saying which
 * records it must find, so the test can never pass on an empty response.
 */

const PRIVATE_CUSTOMER = [
    'name' => 'Olena Testova',
    'email' => 'olena.testova@example.test',
    'phone' => '+380 44 123 45 67',
    'address' => 'Khreshchatyk St 99, Kyiv',
];

/**
 * Values that must never appear, compared case-insensitively: the full customer fields
 * plus the first and last name on their own.
 */
const PRIVATE_VALUES = [
    ...PRIVATE_CUSTOMER,
    'first name' => 'Olena',
    'last name' => 'Testova',
];

/**
 * The phone as digits only. The response is compared without spaces and hyphens,
 * so "+380-44-123-45-67" or "380441234567" is caught as well.
 */
const PRIVATE_PHONE_DIGITS = '380441234567';

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

/**
 * Every tool registered on ShopServer, resolved the same way the server resolves them.
 *
 * @return list<Tool>
 */
function shopServerTools(): array
{
    return app(ShopServer::class, ['transport' => new FakeTransporter])
        ->createContext()
        ->tools()
        ->values()
        ->all();
}

/**
 * Per tool name: the arguments to call it with and the records it must return from the data
 * built in the test (text segments and structured content paths).
 *
 * @return array<string, array{arguments: array<string, mixed>, text: list<string>, structured: array<string, mixed>}>
 */
function privacyChecks(): array
{
    return [
        'count-orders-by-status' => [
            'arguments' => [],
            'text' => ['- paid: 2', 'Total: 2'],
            'structured' => ['counts.paid' => 2, 'total' => 2],
        ],
        'list-orders' => [
            'arguments' => [],
            'text' => ['Showing 2 of 2 orders', 'ORD-900002 | paid', 'ORD-900001 | paid'],
            'structured' => ['returned' => 2, 'total_matching' => 2, 'orders.0.number' => 'ORD-900002'],
        ],
        'list-products-without-images' => [
            'arguments' => [],
            'text' => ['Showing 1 of 1 active products without images', 'SKU-90001 | Bamboo Cutting Board'],
            'structured' => ['returned' => 1, 'total_matching' => 1, 'products.0.sku' => 'SKU-90001'],
        ],
    ];
}

/**
 * The structured content of a tool response as one JSON string (empty array when there is none).
 */
function structuredContentJson(TestResponse $response): string
{
    $content = [];

    $response->assertStructuredContentPath(null, function ($value) use (&$content) {
        $content = $value;

        return true;
    });

    return json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/**
 * All text content of a tool response. The package exposes it only through assertSee/assertDontSee,
 * which cannot normalize the phone, so the protected content() is read through a bound closure.
 */
function responseText(TestResponse $response): string
{
    return implode("\n", (fn (): array => $this->content())->call($response));
}

/**
 * Which customer values (by field) occur in $haystack: names, email and address case-insensitively,
 * the phone by its digits with spaces and hyphens removed from $haystack.
 *
 * @return list<string>
 */
function customerDataIn(string $haystack): array
{
    $found = [];

    foreach (PRIVATE_VALUES as $field => $value) {
        if (str_contains(mb_strtolower($haystack), mb_strtolower($value))) {
            $found[] = $field;
        }
    }

    if (str_contains(str_replace([' ', '-'], '', $haystack), PRIVATE_PHONE_DIGITS)) {
        $found[] = 'phone digits';
    }

    return array_values(array_unique($found));
}

/**
 * Every prompt registered on ShopServer, resolved the same way the server resolves them.
 *
 * @return list<Prompt>
 */
function shopServerPrompts(): array
{
    return app(ShopServer::class, ['transport' => new FakeTransporter])
        ->createContext()
        ->prompts()
        ->values()
        ->all();
}

/**
 * Per prompt name: the arguments to call it with and text it must contain,
 * so the leak check cannot pass on an empty answer.
 *
 * @return array<string, array{arguments: array<string, mixed>, text: list<string>}>
 */
function privacyPromptChecks(): array
{
    return [
        'daily-shop-report' => [
            'arguments' => ['date' => '2026-06-12'],
            'text' => ['daily shop report for 2026-06-12', 'list-orders with status='],
        ],
    ];
}

it('reads the tool list from ShopServer', function () {
    $names = array_map(fn (Tool $tool): string => $tool->name(), shopServerTools());

    expect($names)->toContain('count-orders-by-status', 'list-orders', 'list-products-without-images')
        ->and(count($names))->toBeGreaterThanOrEqual(3);
});

it('returns no customer data from any tool', function () {
    $customer = Customer::factory()->create(PRIVATE_CUSTOMER);
    Order::factory()->for($customer)->status(OrderStatus::Paid)->createdAt('2026-06-10 10:00:00')->create(['number' => 'ORD-900001']);
    Order::factory()->for($customer)->status(OrderStatus::Paid)->createdAt('2026-06-12 10:00:00')->create(['number' => 'ORD-900002']);
    Product::factory()->active()->create(['sku' => 'SKU-90001', 'name' => 'Bamboo Cutting Board']);
    Product::factory()->active()->withImages()->create(['sku' => 'SKU-90002']);

    $checks = privacyChecks();
    $tools = shopServerTools();

    expect($tools)->not->toBeEmpty();

    foreach ($tools as $tool) {
        $name = $tool->name();

        expect(array_key_exists($name, $checks))
            ->toBeTrue("Add an entry for the tool [{$name}] to privacyChecks() in this test.");

        $check = $checks[$name];
        $response = ShopServer::tool($tool, $check['arguments'])->assertOk();

        // First prove the call found the records, so the leak check below cannot pass on an empty answer.
        $response->assertSee($check['text'])
            ->assertStructuredContentPaths($check['structured']);

        // Then: no customer value, whole or in part, in the text or the structured content.
        $channels = [
            'text content' => responseText($response),
            'structured content' => structuredContentJson($response),
        ];

        foreach ($channels as $channel => $haystack) {
            $found = customerDataIn($haystack);

            expect($found)->toBe([], "The tool [{$name}] returned customer data (".implode(', ', $found).") in its {$channel}.");
        }
    }
});

it('returns no customer data from any prompt', function () {
    $customer = Customer::factory()->create(PRIVATE_CUSTOMER);
    Order::factory()->for($customer)->status(OrderStatus::Paid)->createdAt('2026-06-12 10:00:00')->create(['number' => 'ORD-900001']);

    $checks = privacyPromptChecks();
    $prompts = shopServerPrompts();

    expect($prompts)->not->toBeEmpty();

    foreach ($prompts as $prompt) {
        $name = $prompt->name();

        expect(array_key_exists($name, $checks))
            ->toBeTrue("Add an entry for the prompt [{$name}] to privacyPromptChecks() in this test.");

        $response = ShopServer::prompt($prompt, $checks[$name]['arguments'])
            ->assertOk()
            ->assertSee($checks[$name]['text']);

        $found = customerDataIn(responseText($response));

        expect($found)->toBe([], "The prompt [{$name}] returned customer data (".implode(', ', $found).').');
    }
});

it('returns no customer data from any resource', function () {
    $customer = Customer::factory()->create(PRIVATE_CUSTOMER);
    Order::factory()->for($customer)->status(OrderStatus::Paid)->createdAt('2026-06-12 10:00:00')->create(['number' => 'ORD-900001']);

    $resources = app(ShopServer::class, ['transport' => new FakeTransporter])->createContext()->resources()->values()->all();

    expect($resources)->not->toBeEmpty();

    foreach ($resources as $resource) {
        $response = ShopServer::resource($resource)->assertOk();
        $content = responseText($response);

        // Prove the read returned the page, so the leak check below cannot pass on an empty answer.
        expect($content)->not->toBe('');

        $found = customerDataIn($content);

        expect($found)->toBe([], "The resource [{$resource->uri()}] returned customer data (".implode(', ', $found).').');
    }
});
