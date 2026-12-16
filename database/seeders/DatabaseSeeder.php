<?php

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Demo data only. Tests build their own data with factories.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public const CUSTOMERS = 50;

    public const PRODUCTS = 80;

    public const PRODUCTS_WITHOUT_IMAGES = 12;

    public const ORDERS = 300;

    public function run(): void
    {
        // Fixed seed: the same demo data on every run (dates are relative to "now").
        fake()->seed(42);
        fake()->unique(reset: true);

        $customers = Customer::factory()->count(self::CUSTOMERS)->create();

        Product::factory()
            ->count(self::PRODUCTS - self::PRODUCTS_WITHOUT_IMAGES)
            ->create()
            ->each(fn (Product $product) => ProductImage::factory()
                ->count(fake()->numberBetween(1, 3))
                ->for($product)
                ->create());

        Product::factory()->count(self::PRODUCTS_WITHOUT_IMAGES)->create();

        // One order per status first, so every status is guaranteed to exist.
        foreach (OrderStatus::cases() as $status) {
            Order::factory()->recycle($customers)->status($status)->create();
        }

        Order::factory()
            ->count(self::ORDERS - count(OrderStatus::cases()))
            ->recycle($customers)
            ->create();
    }
}
