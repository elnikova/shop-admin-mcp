<?php

use App\Enums\OrderStatus;
use App\Mcp\Servers\ShopServer;
use App\Mcp\Tools\CountOrdersByStatusTool;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

function zeroCounts(): array
{
    return array_fill_keys(OrderStatus::values(), 0);
}

it('describes itself as read-only count-orders-by-status with optional string date_from and date_to', function () {
    $tool = app(CountOrdersByStatusTool::class)->toArray();
    $properties = (array) $tool['inputSchema']['properties'];

    expect($tool['name'])->toBe('count-orders-by-status')
        ->and($tool['annotations']['readOnlyHint'])->toBeTrue()
        ->and(array_keys($properties))->toBe(['date_from', 'date_to'])
        ->and($properties['date_from']['type'])->toBe('string')
        ->and($properties['date_to']['type'])->toBe('string')
        ->and($properties['date_from']['description'])->toEndWith('Omit for no lower bound.')
        ->and($properties['date_to']['description'])->toEndWith('Omit for no upper bound.')
        ->and($properties['date_from']['description'].$properties['date_to']['description'])
        ->not->toContain('null')
        ->not->toContain('empty')
        ->and($tool['inputSchema'])->not->toHaveKey('required');
});

it('treats a null, empty or blank date in one or both fields as a missing parameter', function (?string $missing) {
    Order::factory()->createdAt('2026-06-01 10:00:00')->create();
    Order::factory()->createdAt('2026-06-10 10:00:00')->create();
    Order::factory()->createdAt('2026-06-14 10:00:00')->create();

    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => $missing, 'date_to' => $missing])
        ->assertOk()
        ->assertSee('Orders by status (all time):')
        ->assertStructuredContentPaths(['date_from' => null, 'date_to' => null, 'total' => 3]);

    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => $missing, 'date_to' => '2026-06-12'])
        ->assertOk()
        ->assertSee('until 2026-06-12')
        ->assertStructuredContentPaths(['date_from' => null, 'total' => 2]);

    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => '2026-06-05', 'date_to' => $missing])
        ->assertOk()
        ->assertSee('from 2026-06-05')
        ->assertStructuredContentPaths(['date_to' => null, 'total' => 2]);
})->with([
    'null' => [null],
    'empty string' => [''],
    'blank string' => ['  '],
]);

it('returns every status, including zeros, and a total equal to the sum', function () {
    Order::factory()->count(3)->status(OrderStatus::Paid)->create();
    Order::factory()->count(2)->status(OrderStatus::Shipped)->create();
    Order::factory()->status(OrderStatus::Refunded)->create();

    ShopServer::tool(CountOrdersByStatusTool::class)
        ->assertOk()
        ->assertSee(['Orders by status (all time):', '- paid: 3', '- shipped: 2', '- refunded: 1', '- pending: 0', 'Total: 6'])
        ->assertStructuredContent([
            'date_from' => null,
            'date_to' => null,
            'counts' => [...zeroCounts(), 'paid' => 3, 'shipped' => 2, 'refunded' => 1],
            'total' => 6,
        ]);
});

it('returns all statuses with zero when there are no orders', function () {
    ShopServer::tool(CountOrdersByStatusTool::class)
        ->assertOk()
        ->assertSee('Total: 0')
        ->assertStructuredContentPaths(['counts' => zeroCounts(), 'total' => 0]);
});

it('counts only orders created inside the date range, both days inclusive', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-09 23:59:59')->create();   // before
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-10 00:00:00')->create();   // first second
    Order::factory()->status(OrderStatus::Pending)->createdAt('2026-06-12 08:30:00')->create();
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-14 23:59:59')->create();   // last second
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-15 00:00:00')->create();   // after

    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => '2026-06-10', 'date_to' => '2026-06-14'])
        ->assertOk()
        ->assertSee(['Orders by status (2026-06-10..2026-06-14):', 'Total: 3'])
        ->assertStructuredContent([
            'date_from' => '2026-06-10',
            'date_to' => '2026-06-14',
            'counts' => [...zeroCounts(), 'paid' => 2, 'pending' => 1],
            'total' => 3,
        ]);
});

it('counts a single day when date_from equals date_to', function () {
    Order::factory()->createdAt('2026-06-12 00:00:00')->create();
    Order::factory()->createdAt('2026-06-12 23:59:59')->create();
    Order::factory()->createdAt('2026-06-13 00:00:00')->create();

    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => '2026-06-12', 'date_to' => '2026-06-12'])
        ->assertOk()
        ->assertStructuredContentPath('total', 2);
});

it('accepts only date_from or only date_to', function () {
    Order::factory()->createdAt('2026-06-01 10:00:00')->create();
    Order::factory()->createdAt('2026-06-10 10:00:00')->create();

    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => '2026-06-05'])
        ->assertOk()
        ->assertSee('from 2026-06-05')
        ->assertStructuredContentPath('total', 1);

    ShopServer::tool(CountOrdersByStatusTool::class, ['date_to' => '2026-06-05'])
        ->assertOk()
        ->assertSee('until 2026-06-05')
        ->assertStructuredContentPath('total', 1);
});

it('returns a validation error for a wrong date format', function (array $arguments, string $message) {
    ShopServer::tool(CountOrdersByStatusTool::class, $arguments)
        ->assertHasErrors([$message]);
})->with([
    'date_from d-m-Y' => [['date_from' => '16-12-2026'], 'date_from must be a date in Y-m-d format'],
    'date_to with time' => [['date_to' => '2026-12-16 10:00'], 'date_to must be a date in Y-m-d format'],
    'impossible date' => [['date_from' => '2026-02-30'], 'date_from must be a date in Y-m-d format'],
    'date with surrounding spaces' => [['date_from' => ' 2026-06-10 '], 'date_from must be a date in Y-m-d format'],
    'wrong date_to with null date_from' => [['date_from' => null, 'date_to' => '10.06.2026'], 'date_to must be a date in Y-m-d format'],
    'wrong date_to with empty date_from' => [['date_from' => '', 'date_to' => 'bad'], 'date_to must be a date in Y-m-d format'],
    'wrong date_from with blank date_to' => [['date_from' => 'bad', 'date_to' => ' '], 'date_from must be a date in Y-m-d format'],
    'number instead of date' => [['date_from' => 20260610], 'date_from must be a date in Y-m-d format'],
]);

it('returns one clear format message, not the generic string message, for a non-string date', function (string $field) {
    ShopServer::tool(CountOrdersByStatusTool::class, [$field => 20260610])
        ->assertHasErrors(["{$field} must be a date in Y-m-d format"])
        ->assertDontSee('must be a string');
})->with(['date_from', 'date_to']);

it('returns a validation error when date_from is after date_to', function () {
    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => '2026-06-14', 'date_to' => '2026-06-10'])
        ->assertHasErrors(['date_to must be the same day as date_from or later.']);
});

it('returns only the format error, not the date order error, when date_from has a wrong format', function () {
    // "16-12-2026" is readable by strtotime as a later day than date_to, so the order rule must not run.
    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => '16-12-2026', 'date_to' => '2026-06-10'])
        ->assertHasErrors(['date_from must be a date in Y-m-d format'])
        ->assertDontSee('same day as date_from or later');
});

it('returns the format error, not an exception, for a date with a null byte', function (array $arguments, string $message) {
    ShopServer::tool(CountOrdersByStatusTool::class, $arguments)
        ->assertHasErrors([$message])
        ->assertDontSee('same day as date_from or later');
})->with([
    'date_from' => [['date_from' => "2026-06-10\0", 'date_to' => '2026-06-14'], 'date_from must be a date in Y-m-d format'],
    'date_to' => [['date_from' => '2026-06-10', 'date_to' => "2026-06-14\0"], 'date_to must be a date in Y-m-d format'],
]);

it('does not change the database', function () {
    Order::factory()->count(5)->create();
    Product::factory()->withImages(2)->create();
    User::factory()->create();

    $before = tableRowCounts();
    $updatedAt = Order::orderBy('id')->pluck('updated_at')->all();

    ShopServer::tool(CountOrdersByStatusTool::class)->assertOk();
    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => '2026-06-01', 'date_to' => '2026-06-15'])->assertOk();
    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => null, 'date_to' => null])->assertOk();
    ShopServer::tool(CountOrdersByStatusTool::class, ['date_from' => 'bad'])->assertHasErrors();

    expect($before)->toHaveKeys(['customers', 'orders', 'products', 'product_images', 'users'])
        ->and(tableRowCounts())->toBe($before)
        ->and(Order::orderBy('id')->pluck('updated_at')->all())->toEqual($updatedAt)
        ->and(Customer::count())->toBe(5)
        ->and(ProductImage::count())->toBe(2);
});
