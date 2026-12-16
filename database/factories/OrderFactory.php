<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Within the last 90 days. Based on now() so frozen time in tests is respected.
        $createdAt = Carbon::now()->subSeconds(fake()->numberBetween(0, 90 * 24 * 60 * 60));

        return [
            'number' => sprintf('ORD-%06d', fake()->unique()->numberBetween(1, 999999)),
            'customer_id' => Customer::factory(),
            'status' => fake()->randomElement(OrderStatus::cases()),
            // Minor units (cents): 5.00 .. 2500.00
            'total' => fake()->numberBetween(500, 250000),
            'currency' => fake()->randomElement(['EUR', 'USD']),
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];
    }

    public function status(OrderStatus $status): static
    {
        return $this->state(fn (): array => ['status' => $status]);
    }

    public function createdAt(string $dateTime): static
    {
        return $this->state(fn (): array => [
            'created_at' => $dateTime,
            'updated_at' => $dateTime,
        ]);
    }
}
