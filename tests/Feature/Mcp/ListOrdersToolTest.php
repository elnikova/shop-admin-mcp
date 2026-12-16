<?php

use App\Enums\OrderStatus;
use App\Mcp\Servers\ShopServer;
use App\Mcp\Tools\ListOrdersTool;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

/**
 * Structured content of a list-orders call.
 *
 * @return array<string, mixed>
 */
function listOrders(array $arguments = []): array
{
    $content = null;

    ShopServer::tool(ListOrdersTool::class, $arguments)
        ->assertOk()
        // The package has no public getter; a path closure receives the value. An empty path returns the whole array.
        ->assertStructuredContentPath(null, function ($value) use (&$content) {
            $content = $value;

            return is_array($value);
        });

    return $content;
}

it('describes itself as read-only list-orders with a simple input schema', function () {
    $tool = app(ListOrdersTool::class)->toArray();
    $properties = (array) $tool['inputSchema']['properties'];
    $descriptions = implode(' ', array_column($properties, 'description'));

    expect($tool['name'])->toBe('list-orders')
        ->and($tool['description'])->toContain('created_at is when the order was created, not when it was paid or changed status.')
        ->and($tool['annotations']['readOnlyHint'])->toBeTrue()
        ->and(array_keys($properties))->toBe(['status', 'date_from', 'date_to', 'limit', 'sort'])
        ->and($properties['status']['type'])->toBe('array')
        ->and((array) $properties['status']['items'])->toEqual(['type' => 'string', 'enum' => OrderStatus::values()])
        ->and($properties['date_from']['type'])->toBe('string')
        ->and($properties['date_to']['type'])->toBe('string')
        ->and($properties['limit'])->toMatchArray(['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20])
        ->and($properties['sort'])->toMatchArray(['type' => 'string', 'enum' => ['newest', 'oldest'], 'default' => 'newest'])
        ->and($properties['sort']['description'])->toEndWith('Omit for newest first.')
        ->and($properties['status']['description'])->toEndWith('Omit for all statuses.')
        ->and($properties['limit']['description'])->toEndWith('Omit for the default of 20.')
        ->and($descriptions)->not->toContain('null')->not->toContain('empty')
        ->and($tool['inputSchema'])->not->toHaveKey('required');
});

it('returns only orders with the requested statuses, newest first', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-01 10:00:00')->create(['number' => 'ORD-000001']);
    Order::factory()->status(OrderStatus::Processing)->createdAt('2026-06-10 10:00:00')->create(['number' => 'ORD-000002']);
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-05 10:00:00')->create(['number' => 'ORD-000003']);
    Order::factory()->status(OrderStatus::Shipped)->createdAt('2026-06-12 10:00:00')->create(['number' => 'ORD-000004']);
    Order::factory()->status(OrderStatus::Pending)->createdAt('2026-06-14 10:00:00')->create(['number' => 'ORD-000005']);

    $content = listOrders(['status' => ['paid', 'processing']]);

    expect(array_column($content['orders'], 'number'))->toBe(['ORD-000002', 'ORD-000003', 'ORD-000001'])
        ->and(array_unique(array_column($content['orders'], 'status')))->toEqualCanonicalizing(['paid', 'processing'])
        ->and($content['filters']['status'])->toBe(['paid', 'processing'])
        ->and($content['total_matching'])->toBe(3);

    ShopServer::tool(ListOrdersTool::class, ['status' => ['paid', 'processing']])
        ->assertSee([
            'Showing 3 of 3 orders, newest first (status=paid,processing):',
            'ORD-000002 | processing | 2026-06-10T10:00:00Z',
        ])
        ->assertDontSee(['ORD-000004', 'ORD-000005']);
});

it('orders created in the same second keep a stable newest-first order', function () {
    Order::factory()->count(3)->createdAt('2026-06-10 10:00:00')->sequence(
        ['number' => 'ORD-000001'], ['number' => 'ORD-000002'], ['number' => 'ORD-000003'],
    )->create();

    expect(array_column(listOrders()['orders'], 'number'))->toBe(['ORD-000003', 'ORD-000002', 'ORD-000001']);
});

it('sorts oldest first with sort=oldest, keeping filters, limit and total_matching', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-01 10:00:00')->create(['number' => 'ORD-000001']);
    Order::factory()->status(OrderStatus::Processing)->createdAt('2026-06-10 10:00:00')->create(['number' => 'ORD-000002']);
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-05 10:00:00')->create(['number' => 'ORD-000003']);
    Order::factory()->status(OrderStatus::Shipped)->createdAt('2026-05-20 10:00:00')->create(['number' => 'ORD-000004']);

    $content = listOrders(['status' => ['paid', 'processing'], 'sort' => 'oldest', 'limit' => 2]);

    expect(array_column($content['orders'], 'number'))->toBe(['ORD-000001', 'ORD-000003'])
        ->and($content)->toMatchArray(['returned' => 2, 'total_matching' => 3])
        ->and($content['filters'])->toMatchArray(['status' => ['paid', 'processing'], 'limit' => 2, 'sort' => 'oldest']);

    ShopServer::tool(ListOrdersTool::class, ['status' => ['paid', 'processing'], 'sort' => 'oldest', 'limit' => 2])
        ->assertSee([
            'Showing 2 of 3 orders, oldest first (status=paid,processing):',
            'ORD-000001 | paid | 2026-06-01T10:00:00Z',
        ])
        ->assertDontSee(['ORD-000002', 'ORD-000004', 'newest first']);
});

it('says "oldest first" with a date filter too', function () {
    Order::factory()->createdAt('2026-06-09 10:00:00')->create(['number' => 'ORD-000001']);
    Order::factory()->createdAt('2026-06-11 10:00:00')->create(['number' => 'ORD-000002']);
    Order::factory()->createdAt('2026-06-12 10:00:00')->create(['number' => 'ORD-000003']);

    expect(array_column(listOrders(['sort' => 'oldest', 'date_from' => '2026-06-10'])['orders'], 'number'))
        ->toBe(['ORD-000002', 'ORD-000003']);

    ShopServer::tool(ListOrdersTool::class, ['sort' => 'oldest', 'date_from' => '2026-06-10'])
        ->assertSee('Showing 2 of 2 orders, oldest first (from 2026-06-10):');
});

it('orders created in the same second keep a stable oldest-first order by id', function () {
    Order::factory()->count(3)->createdAt('2026-06-10 10:00:00')->sequence(
        ['number' => 'ORD-000001'], ['number' => 'ORD-000002'], ['number' => 'ORD-000003'],
    )->create();

    expect(array_column(listOrders(['sort' => 'oldest'])['orders'], 'number'))->toBe(['ORD-000001', 'ORD-000002', 'ORD-000003']);
});

it('treats sort=newest exactly like no sort', function () {
    Order::factory()->createdAt('2026-06-01 10:00:00')->create(['number' => 'ORD-000001']);
    Order::factory()->createdAt('2026-06-10 10:00:00')->create(['number' => 'ORD-000002']);

    expect(listOrders(['sort' => 'newest']))->toBe(listOrders())
        ->and(listOrders()['filters']['sort'])->toBe('newest')
        ->and(array_column(listOrders()['orders'], 'number'))->toBe(['ORD-000002', 'ORD-000001']);
});

it('keeps the text result without sort exactly as before', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-10 10:00:00')
        ->create(['number' => 'ORD-000002', 'total' => 125000, 'currency' => 'EUR']);
    Order::factory()->status(OrderStatus::Shipped)->createdAt('2026-06-01 10:00:00')
        ->create(['number' => 'ORD-000001', 'total' => 990, 'currency' => 'USD']);

    $expected = implode("\n", [
        'Showing 2 of 2 orders, newest first:',
        'ORD-000002 | paid | 2026-06-10T10:00:00Z | 1250.00 EUR',
        'ORD-000001 | shipped | 2026-06-01T10:00:00Z | 9.90 USD',
    ]);

    foreach ([[], ['sort' => null], ['sort' => ''], ['sort' => '  '], ['sort' => 'newest']] as $arguments) {

        $response = ShopServer::tool(ListOrdersTool::class, $arguments)->assertOk();
        $text = implode("\n", (fn (): array => $this->content())->call($response));

        expect($text)->toBe($expected, 'Text for arguments '.json_encode($arguments));
    }
});

it('returns exactly number, status, created_at, total_cents and currency per order', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-14 09:05:07')
        ->create(['number' => 'ORD-000123', 'total' => 125005, 'currency' => 'EUR']);

    $content = listOrders();

    expect($content['orders'])->toBe([[
        'number' => 'ORD-000123',
        'status' => 'paid',
        'created_at' => '2026-06-14T09:05:07Z',
        'total_cents' => 125005,
        'currency' => 'EUR',
    ]])
        ->and($content['orders'][0]['total_cents'])->toBe(Order::first()->getRawOriginal('total') + 0)
        ->and($content['orders'][0])->not->toHaveKey('total');

    ShopServer::tool(ListOrdersTool::class)
        ->assertSee('ORD-000123 | paid | 2026-06-14T09:05:07Z | 1250.05 EUR');
});

it('formats small amounts with two decimals', function () {
    Order::factory()->create(['number' => 'ORD-000001', 'total' => 5, 'currency' => 'USD']);

    ShopServer::tool(ListOrdersTool::class)->assertSee('ORD-000001 |')->assertSee('| 0.05 USD');
});

it('returns 20 orders by default and never more than limit', function () {
    Order::factory()->count(25)->create();

    expect(listOrders())->toMatchArray(['returned' => 20, 'total_matching' => 25])
        ->and(listOrders()['orders'])->toHaveCount(20)
        ->and(listOrders()['filters']['limit'])->toBe(20)
        ->and(listOrders(['limit' => 7])['orders'])->toHaveCount(7)
        ->and(listOrders(['limit' => 1])['orders'])->toHaveCount(1)
        ->and(listOrders(['limit' => 100])['orders'])->toHaveCount(25);
});

it('says "Showing 10 of 25" with 25 matching orders and limit 10', function () {
    Order::factory()->count(25)->status(OrderStatus::Paid)->create();
    Order::factory()->count(4)->status(OrderStatus::Cancelled)->create();

    ShopServer::tool(ListOrdersTool::class, ['status' => ['paid'], 'limit' => 10])
        ->assertOk()
        ->assertSee('Showing 10 of 25 orders')
        ->assertStructuredContentPaths(['returned' => 10, 'total_matching' => 25]);
});

it('lists only orders created inside the date range, both days inclusive', function () {
    Order::factory()->createdAt('2026-06-09 23:59:59')->create(['number' => 'ORD-000001']);
    Order::factory()->createdAt('2026-06-10 00:00:00')->create(['number' => 'ORD-000002']);
    Order::factory()->createdAt('2026-06-14 23:59:59')->create(['number' => 'ORD-000003']);
    Order::factory()->createdAt('2026-06-15 00:00:00')->create(['number' => 'ORD-000004']);

    $content = listOrders(['date_from' => '2026-06-10', 'date_to' => '2026-06-14']);

    expect(array_column($content['orders'], 'number'))->toBe(['ORD-000003', 'ORD-000002'])
        ->and($content['filters'])->toMatchArray(['date_from' => '2026-06-10', 'date_to' => '2026-06-14']);

    ShopServer::tool(ListOrdersTool::class, ['date_from' => '2026-06-10'])
        ->assertSee('Showing 3 of 3 orders, newest first (from 2026-06-10):');
    ShopServer::tool(ListOrdersTool::class, ['date_to' => '2026-06-14'])
        ->assertSee('Showing 3 of 3 orders, newest first (until 2026-06-14):');
});

it('treats null, empty and blank values as missing parameters', function (?string $missing) {
    Order::factory()->count(22)->create();

    expect(listOrders(['status' => $missing, 'date_from' => $missing, 'date_to' => $missing, 'limit' => $missing, 'sort' => $missing]))
        ->toMatchArray([
            'filters' => ['status' => null, 'date_from' => null, 'date_to' => null, 'limit' => 20, 'sort' => 'newest'],
            'returned' => 20,
            'total_matching' => 22,
        ]);
})->with([
    'null' => [null],
    'empty string' => [''],
    'blank string' => ['  '],
]);

it('treats an empty status list as no status filter', function () {
    Order::factory()->status(OrderStatus::Paid)->create();
    Order::factory()->status(OrderStatus::Refunded)->create();

    expect(listOrders(['status' => []]))->toMatchArray(['total_matching' => 2])
        ->and(listOrders(['status' => []])['filters']['status'])->toBeNull();
});

it('accepts a numeric string limit', function () {
    Order::factory()->count(5)->create();

    expect(listOrders(['limit' => '3'])['orders'])->toHaveCount(3);
});

it('returns a "No orders found" text that names the filters', function () {
    Order::factory()->status(OrderStatus::Shipped)->createdAt('2026-06-03 10:00:00')->create();

    ShopServer::tool(ListOrdersTool::class, ['status' => ['paid'], 'date_from' => '2026-06-01', 'date_to' => '2026-06-07'])
        ->assertOk()
        ->assertSee('No orders found for status=paid, 2026-06-01..2026-06-07.')
        ->assertStructuredContentPaths(['orders' => [], 'returned' => 0, 'total_matching' => 0]);
});

it('says "No orders found." when the shop has no orders at all', function () {
    ShopServer::tool(ListOrdersTool::class)
        ->assertOk()
        ->assertSee('No orders found.')
        ->assertDontSee('Showing');
});

it('returns a validation error for wrong input', function (array $arguments, string $message) {
    ShopServer::tool(ListOrdersTool::class, $arguments)
        ->assertHasErrors([$message]);
})->with([
    'limit 101' => [['limit' => 101], 'limit must be a whole number from 1 to 100.'],
    'limit 0' => [['limit' => 0], 'limit must be a whole number from 1 to 100.'],
    'negative limit' => [['limit' => -5], 'limit must be a whole number from 1 to 100.'],
    'fractional limit' => [['limit' => 10.5], 'limit must be a whole number from 1 to 100.'],
    'text limit' => [['limit' => 'ten'], 'limit must be a whole number from 1 to 100.'],
    'boolean limit' => [['limit' => true], 'limit must be a whole number from 1 to 100.'],
    'unknown status' => [['status' => ['unknown']], 'Unknown status "unknown". Allowed statuses: pending, paid, processing, shipped, delivered, cancelled, refunded.'],
    'one unknown among known' => [['status' => ['paid', 'lost']], 'Unknown status "lost".'],
    'status as a plain string' => [['status' => 'paid'], 'status must be a list of order statuses'],
    'status as an object' => [['status' => ['a' => 'paid']], 'status must be a list of order statuses'],
    'status item not a string' => [['status' => [5]], 'status must be a list of order statuses'],
    'date_from d-m-Y' => [['date_from' => '16-12-2026'], 'date_from must be a date in Y-m-d format'],
    'date_to with time' => [['date_to' => '2026-06-10 10:00'], 'date_to must be a date in Y-m-d format'],
    'date_from after date_to' => [['date_from' => '2026-06-14', 'date_to' => '2026-06-10'], 'date_to must be the same day as date_from or later.'],
    'unknown sort' => [['sort' => 'asc'], 'Unknown sort "asc". Allowed values: newest, oldest.'],
    'sort in capitals' => [['sort' => 'OLDEST'], 'Unknown sort "OLDEST". Allowed values: newest, oldest.'],
    'sort with spaces around' => [['sort' => ' oldest '], 'Unknown sort " oldest ". Allowed values: newest, oldest.'],
    'sort as a number' => [['sort' => 1], 'sort must be one of: newest, oldest.'],
    'sort as a boolean' => [['sort' => true], 'sort must be one of: newest, oldest.'],
    'sort as a list' => [['sort' => ['oldest']], 'sort must be one of: newest, oldest.'],
]);

it('explains that a list of statuses is expected when status holds a nested list', function () {
    ShopServer::tool(ListOrdersTool::class, ['status' => [['paid']]])
        ->assertHasErrors(['status must be a list of order statuses, for example ["paid", "processing"].'])
        ->assertDontSee([':input', 'Unknown status']);
});

it('returns the format error, not an exception, for a date with a null byte', function (array $arguments, string $message) {
    ShopServer::tool(ListOrdersTool::class, $arguments)
        ->assertHasErrors([$message])
        ->assertDontSee('same day as date_from or later');
})->with([
    'date_from' => [['date_from' => "2026-06-10\0", 'date_to' => '2026-06-14'], 'date_from must be a date in Y-m-d format'],
    'date_to' => [['date_from' => '2026-06-10', 'date_to' => "2026-06-14\0"], 'date_to must be a date in Y-m-d format'],
]);

it('returns only the format error, not the date order error, when date_from has a wrong format', function () {
    ShopServer::tool(ListOrdersTool::class, ['date_from' => '16-12-2026', 'date_to' => '2026-06-10'])
        ->assertHasErrors(['date_from must be a date in Y-m-d format'])
        ->assertDontSee('same day as date_from or later');
});

it('never returns customer data', function () {
    $customer = Customer::factory()->create([
        'name' => 'Olena Testova',
        'email' => 'olena.testova@example.test',
        'phone' => '+380 44 123 45 67',
        'address' => 'Khreshchatyk St 99, Kyiv',
    ]);
    Order::factory()->count(3)->for($customer)->create();

    $response = ShopServer::tool(ListOrdersTool::class)->assertOk();

    $response->assertDontSee(['Olena Testova', 'olena.testova@example.test', '+380 44 123 45 67', 'Khreshchatyk St 99, Kyiv']);

    $structured = json_encode(listOrders(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    expect($structured)->toContain('ORD-')
        ->not->toContain('Olena Testova')
        ->not->toContain('olena.testova@example.test')
        ->not->toContain('+380 44 123 45 67')
        ->not->toContain('Khreshchatyk St 99, Kyiv')
        ->not->toContain('customer');
});

it('does not load customers at all', function () {
    Order::factory()->count(3)->create();

    DB::enableQueryLog();
    listOrders();
    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));

    expect($queries)->not->toContain('customers');
});

it('does not change the database', function () {
    Order::factory()->count(5)->create();
    Product::factory()->withImages(2)->create();
    User::factory()->create();

    $before = tableRowCounts();
    $updatedAt = Order::orderBy('id')->pluck('updated_at')->all();

    ShopServer::tool(ListOrdersTool::class)->assertOk();
    ShopServer::tool(ListOrdersTool::class, ['status' => ['paid'], 'date_from' => '2026-06-01', 'date_to' => '2026-06-15', 'limit' => 3])->assertOk();
    ShopServer::tool(ListOrdersTool::class, ['limit' => 500])->assertHasErrors();

    expect($before)->toHaveKeys(['customers', 'orders', 'products', 'product_images', 'users'])
        ->and(tableRowCounts())->toBe($before)
        ->and(Order::orderBy('id')->pluck('updated_at')->all())->toEqual($updatedAt)
        ->and(Customer::count())->toBe(5)
        ->and(ProductImage::count())->toBe(2);
});
