<?php

use App\Enums\OrderStatus;
use App\Mcp\Prompts\DailyShopReportPrompt;
use App\Mcp\Servers\ShopServer;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Transport\FakeTransporter;

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

/**
 * The tools the prompt tells the client to call, with the argument names it uses for each.
 */
const REPORT_TOOL_CALLS = [
    'count-orders-by-status' => ['date_from', 'date_to'],
    'list-orders' => ['status', 'sort', 'limit'],
    'list-products-without-images' => ['limit'],
];

const PARTIAL_DAY_LINE = 'Start the report with the line "Partial day:';

it('is listed by prompts/list with one optional date argument', function () {
    ShopServer::prompts()->assertRegistered(DailyShopReportPrompt::class);

    $prompt = app(DailyShopReportPrompt::class)->toArray();

    expect($prompt['name'])->toBe('daily-shop-report')
        ->and($prompt['title'])->toBe('Daily shop report')
        ->and($prompt['description'])->not->toBeEmpty()
        ->and($prompt['arguments'])->toHaveCount(1)
        ->and($prompt['arguments'][0]['name'])->toBe('date')
        ->and($prompt['arguments'][0]['required'])->toBeFalse()
        ->and($prompt['arguments'][0]['description'])->toContain('Omit for yesterday');
});

it('reports on yesterday (UTC) when date is omitted and names all three tools', function () {
    ShopServer::prompt(DailyShopReportPrompt::class)
        ->assertOk()
        ->assertSee([
            'Write a short daily shop report for 2026-06-14 (UTC)',
            'count-orders-by-status with date_from="2026-06-14" and date_to="2026-06-14"',
            'list-orders with status=["paid","processing"], sort="oldest" and limit=10, without dates',
            'list-products-without-images with limit=10',
            'Orders on 2026-06-14',
        ])
        ->assertDontSee(PARTIAL_DAY_LINE);
});

it('treats a null, empty or blank date as omitted', function (?string $date) {
    ShopServer::prompt(DailyShopReportPrompt::class, ['date' => $date])
        ->assertOk()
        ->assertSee('date_from="2026-06-14" and date_to="2026-06-14"');
})->with([
    'null' => [null],
    'empty string' => [''],
    'blank string' => ['   '],
]);

it('uses the given date for both date_from and date_to', function () {
    ShopServer::prompt(DailyShopReportPrompt::class, ['date' => '2026-06-10'])
        ->assertOk()
        ->assertSee([
            'Write a short daily shop report for 2026-06-10 (UTC)',
            'date_from="2026-06-10" and date_to="2026-06-10"',
            'Orders on 2026-06-10',
        ])
        ->assertDontSee(['2026-06-14', PARTIAL_DAY_LINE]);
});

it('marks the report as a partial day when date is today', function () {
    ShopServer::prompt(DailyShopReportPrompt::class, ['date' => '2026-06-15'])
        ->assertOk()
        ->assertSee([
            'date_from="2026-06-15" and date_to="2026-06-15"',
            '2026-06-15 is today (UTC) and the day is not over yet.',
            'Start the report with the line "Partial day: 2026-06-15 is not over yet, figures are up to now."',
        ]);
});

it('keeps the approved report rules in the text', function () {
    ShopServer::prompt(DailyShopReportPrompt::class)
        ->assertOk()
        ->assertSee([
            '- Waiting for shipment as of now: if total_matching is 0,',
            'Otherwise give the count (total_matching)',
            '- Products without images as of now: the count (total_matching)',
            'list-orders with status=["paid","processing"], sort="oldest" and limit=10, without dates',
            'the oldest of these orders by creation date (its number and created_at)',
            'if total_matching is greater than 10, add that only the 10 oldest are listed and newer ones are not shown.',
            'Skip this list, and that note with it, only if you know for certain that the orders table of this list-orders call is already shown to the user; if you are not sure, list the orders.',
            'if total_matching is 0, write "No orders are waiting for shipment." and nothing else here: name no oldest order and list nothing.',
            'If no orders are waiting for shipment, do not suggest checking shipments.',
            'created_at is the date an order was created, not the date it was paid',
            'do not say how long an order has been waiting',
            'many cancelled orders among those created that day',
            'Do not estimate or add up revenue',
            'The tools return no customer data; do not ask for it.',
        ])
        ->assertDontSee('newest');
});

it('rejects a wrongly formatted date with a clear message', function (mixed $date) {
    ShopServer::prompt(DailyShopReportPrompt::class, ['date' => $date])
        ->assertHasErrors(['date must be a date in Y-m-d format, for example 2026-12-01.']);
})->with([
    'day first' => ['16-12-2026'],
    'not a date' => ['yesterday'],
    'impossible day' => ['2026-02-30'],
    'not a string' => [20260614],
]);

it('rejects a date after today (UTC)', function () {
    ShopServer::prompt(DailyShopReportPrompt::class, ['date' => '2026-06-16'])
        ->assertHasErrors(['date cannot be later than today (UTC).']);
});

it('names only tools and arguments that exist on ShopServer', function () {
    $tools = collect(app(ShopServer::class, ['transport' => new FakeTransporter])->createContext()->tools()->values())
        ->keyBy(fn (Tool $tool): string => $tool->name());

    $response = ShopServer::prompt(DailyShopReportPrompt::class)->assertOk();

    foreach (REPORT_TOOL_CALLS as $name => $arguments) {
        expect($tools->has($name))->toBeTrue("The prompt names [{$name}], which is not a ShopServer tool.");

        $properties = array_keys((array) $tools[$name]->toArray()['inputSchema']['properties']);

        foreach ($arguments as $argument) {
            expect($properties)->toContain($argument);
            $response->assertSee("{$argument}=");
        }
    }

    // The status values the prompt asks for are real order statuses.
    expect(OrderStatus::values())->toContain('paid', 'processing');
});

it('reads nothing from the database and changes nothing', function () {
    Order::factory()->count(3)->create();
    Product::factory()->count(2)->create();
    $before = tableRowCounts();

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    ShopServer::prompt(DailyShopReportPrompt::class, ['date' => '2026-06-10'])->assertOk();

    expect($queries)->toBe(0)
        ->and(tableRowCounts())->toBe($before);
});
