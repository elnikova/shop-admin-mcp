<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    private const ADJECTIVES = [
        'Classic', 'Organic', 'Waterproof', 'Wireless', 'Compact', 'Premium',
        'Recycled', 'Linen', 'Ceramic', 'Bamboo', 'Leather', 'Wool',
    ];

    private const ITEMS = [
        'Backpack', 'Coffee Mug', 'Desk Lamp', 'Notebook', 'Water Bottle', 'Throw Blanket',
        'Headphones', 'Phone Case', 'Tote Bag', 'Candle', 'Cutting Board', 'Scarf',
    ];

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sku' => 'SKU-'.fake()->unique()->numerify('#####'),
            'name' => fake()->randomElement(self::ADJECTIVES).' '.fake()->randomElement(self::ITEMS),
            'is_active' => fake()->boolean(90),
        ];
    }

    public function active(): static
    {
        return $this->state(fn (): array => ['is_active' => true]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function withImages(int $count = 1): static
    {
        return $this->has(ProductImage::factory()->count($count), 'images');
    }
}
