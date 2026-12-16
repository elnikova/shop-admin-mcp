<?php

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('has the customer columns name, email, phone and address', function () {
    expect(Schema::hasColumns('customers', ['name', 'email', 'phone', 'address']))->toBeTrue();
});

it('seeds the demo shop data', function () {
    $this->seed();

    expect(Customer::count())->toBe(50)
        ->and(Product::count())->toBe(80)
        ->and(Product::doesntHave('images')->count())->toBe(12)
        ->and(ProductImage::count())->toBeGreaterThanOrEqual(68)
        ->and(Order::count())->toBe(300);

    $statuses = Order::query()->distinct()->pluck('status')->map->value->sort()->values()->all();

    expect($statuses)->toBe(collect(OrderStatus::values())->sort()->values()->all());
});

it('seeds exactly the order counts per status that README shows', function () {
    $this->seed();

    $seeded = Order::query()
        ->selectRaw('status, count(*) as orders')
        ->groupBy('status')
        ->pluck('orders', 'status')
        ->map(fn ($orders): int => (int) $orders)
        ->all();

    $readme = array_map(fn (array $cells): int => (int) $cells[0], readmeTableRows(readmeSection('## Demo data')));

    ksort($seeded);
    ksort($readme);

    expect($readme)->toBe($seeded);
});

it('seeds orders only within the last 90 days', function () {
    $this->travelTo('2026-06-15 12:00:00');

    $this->seed();

    expect(Order::where('created_at', '<', now()->subDays(90))->count())->toBe(0)
        ->and(Order::where('created_at', '>', now())->count())->toBe(0);
});

it('produces the same products on every run thanks to the fixed seed', function () {
    $this->seed();
    $first = Product::orderBy('id')->pluck('sku')->all();

    foreach (['product_images', 'orders', 'products', 'customers'] as $table) {
        DB::table($table)->delete();
    }

    $this->seed();
    $second = Product::orderBy('id')->pluck('sku')->all();

    expect($second)->toBe($first);
});
