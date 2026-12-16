<?php

use App\Mcp\Servers\ShopServer;
use App\Mcp\Tools\ListProductsWithoutImagesTool;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

/**
 * Structured content of a list-products-without-images call.
 *
 * @return array<string, mixed>
 */
function listProductsWithoutImages(array $arguments = []): array
{
    $content = null;

    ShopServer::tool(ListProductsWithoutImagesTool::class, $arguments)
        ->assertOk()
        ->assertStructuredContentPath(null, function ($value) use (&$content) {
            $content = $value;

            return is_array($value);
        });

    return $content;
}

it('describes itself as read-only list-products-without-images with a simple input schema', function () {
    $tool = app(ListProductsWithoutImagesTool::class)->toArray();
    $properties = (array) $tool['inputSchema']['properties'];
    $descriptions = implode(' ', array_column($properties, 'description'));

    expect($tool['name'])->toBe('list-products-without-images')
        ->and($tool['annotations']['readOnlyHint'])->toBeTrue()
        ->and(array_keys($properties))->toBe(['active_only', 'limit'])
        ->and($properties['active_only'])->toMatchArray(['type' => 'boolean', 'default' => true])
        ->and($properties['limit'])->toMatchArray(['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20])
        ->and($properties['active_only']['description'])->toEndWith('Omit for the default of true.')
        ->and($properties['limit']['description'])->toBe('Maximum number of products to return. Omit for the default of 20.')
        ->and($descriptions)->not->toContain('null')->not->toContain('empty')
        ->and($tool['inputSchema'])->not->toHaveKey('required');
});

it('is registered on the shop server', function () {
    ShopServer::tools()->assertRegistered(ListProductsWithoutImagesTool::class);
});

it('returns only products with no images, and a product disappears once it gets one image', function () {
    $withoutImage = Product::factory()->active()->create(['sku' => 'SKU-00002', 'name' => 'Linen Scarf']);
    Product::factory()->active()->withImages(1)->create(['sku' => 'SKU-00001']);
    Product::factory()->active()->withImages(3)->create(['sku' => 'SKU-00003']);
    Product::factory()->active()->create(['sku' => 'SKU-00004', 'name' => 'Wool Tote Bag']);

    expect(array_column(listProductsWithoutImages()['products'], 'sku'))->toBe(['SKU-00002', 'SKU-00004']);

    ProductImage::factory()->for($withoutImage)->create();

    expect(listProductsWithoutImages())->toMatchArray([
        'products' => [['sku' => 'SKU-00004', 'name' => 'Wool Tote Bag']],
        'returned' => 1,
        'total_matching' => 1,
    ]);
});

it('returns exactly sku and name per product, as structured content and as text', function () {
    Product::factory()->active()->create(['sku' => 'SKU-00123', 'name' => 'Ceramic Coffee Mug']);

    expect(listProductsWithoutImages()['products'])->toBe([['sku' => 'SKU-00123', 'name' => 'Ceramic Coffee Mug']]);

    ShopServer::tool(ListProductsWithoutImagesTool::class)
        ->assertSee([
            'Showing 1 of 1 active products without images, by SKU:',
            'SKU-00123 | Ceramic Coffee Mug',
        ]);
});

it('sorts by SKU, with a stable order', function () {
    Product::factory()->active()->count(4)->sequence(
        ['sku' => 'SKU-00030'], ['sku' => 'SKU-00010'], ['sku' => 'SKU-00040'], ['sku' => 'SKU-00020'],
    )->create();

    $expected = ['SKU-00010', 'SKU-00020', 'SKU-00030', 'SKU-00040'];

    expect(array_column(listProductsWithoutImages()['products'], 'sku'))->toBe($expected)
        ->and(array_column(listProductsWithoutImages(['limit' => 2])['products'], 'sku'))->toBe(['SKU-00010', 'SKU-00020']);
});

it('returns only active products by default and when active_only is true', function (array $arguments) {
    Product::factory()->active()->create(['sku' => 'SKU-00001']);
    Product::factory()->inactive()->create(['sku' => 'SKU-00002']);

    expect(listProductsWithoutImages($arguments))->toMatchArray([
        'filters' => ['active_only' => true, 'limit' => 20],
        'total_matching' => 1,
    ])->and(array_column(listProductsWithoutImages($arguments)['products'], 'sku'))->toBe(['SKU-00001']);
})->with([
    'omitted' => [[]],
    'true' => [['active_only' => true]],
    '1' => [['active_only' => 1]],
    '"1"' => [['active_only' => '1']],
]);

it('includes inactive products when active_only is false', function (mixed $false) {
    Product::factory()->active()->create(['sku' => 'SKU-00001']);
    Product::factory()->inactive()->create(['sku' => 'SKU-00002']);

    expect(listProductsWithoutImages(['active_only' => $false]))->toMatchArray([
        'filters' => ['active_only' => false, 'limit' => 20],
        'total_matching' => 2,
    ])->and(array_column(listProductsWithoutImages(['active_only' => $false])['products'], 'sku'))->toBe(['SKU-00001', 'SKU-00002']);

    ShopServer::tool(ListProductsWithoutImagesTool::class, ['active_only' => $false])
        ->assertSee('Showing 2 of 2 products without images, by SKU:')
        ->assertDontSee('active products');
})->with([
    'false' => [false],
    '0' => [0],
    '"0"' => ['0'],
]);

it('returns 20 products by default and never more than limit', function () {
    Product::factory()->active()->count(25)->create();

    expect(listProductsWithoutImages())->toMatchArray(['returned' => 20, 'total_matching' => 25])
        ->and(listProductsWithoutImages()['products'])->toHaveCount(20)
        ->and(listProductsWithoutImages(['limit' => 7])['products'])->toHaveCount(7)
        ->and(listProductsWithoutImages(['limit' => 1])['products'])->toHaveCount(1)
        ->and(listProductsWithoutImages(['limit' => 100])['products'])->toHaveCount(25)
        ->and(listProductsWithoutImages(['limit' => '3'])['products'])->toHaveCount(3);
});

it('says "Showing 10 of 25" with 25 matching products and limit 10', function () {
    Product::factory()->active()->count(25)->create();
    Product::factory()->active()->withImages()->count(4)->create();

    ShopServer::tool(ListProductsWithoutImagesTool::class, ['limit' => 10])
        ->assertOk()
        ->assertSee('Showing 10 of 25 active products without images')
        ->assertStructuredContentPaths(['returned' => 10, 'total_matching' => 25]);
});

it('treats null, empty and blank values as missing parameters', function (?string $missing) {
    Product::factory()->active()->count(22)->create();
    Product::factory()->inactive()->count(3)->create();

    expect(listProductsWithoutImages(['active_only' => $missing, 'limit' => $missing]))->toMatchArray([
        'filters' => ['active_only' => true, 'limit' => 20],
        'returned' => 20,
        'total_matching' => 22,
    ]);
})->with([
    'null' => [null],
    'empty string' => [''],
    'blank string' => ['  '],
]);

it('says "No active products without images found." when every active product has an image', function () {
    Product::factory()->active()->withImages()->create();
    Product::factory()->inactive()->create();

    ShopServer::tool(ListProductsWithoutImagesTool::class)
        ->assertOk()
        ->assertSee('No active products without images found.')
        ->assertDontSee('Showing')
        ->assertStructuredContentPaths(['products' => [], 'returned' => 0, 'total_matching' => 0]);
});

it('says "No products without images found." when active_only is false and nothing matches', function () {
    ShopServer::tool(ListProductsWithoutImagesTool::class, ['active_only' => false])
        ->assertOk()
        ->assertSee('No products without images found.')
        ->assertDontSee('active products');
});

it('returns a validation error for wrong input', function (array $arguments, string $message) {
    ShopServer::tool(ListProductsWithoutImagesTool::class, $arguments)
        ->assertHasErrors([$message]);
})->with([
    'limit 101' => [['limit' => 101], 'limit must be a whole number from 1 to 100.'],
    'limit 0' => [['limit' => 0], 'limit must be a whole number from 1 to 100.'],
    'fractional limit' => [['limit' => 10.5], 'limit must be a whole number from 1 to 100.'],
    'text limit' => [['limit' => 'ten'], 'limit must be a whole number from 1 to 100.'],
    'boolean limit' => [['limit' => true], 'limit must be a whole number from 1 to 100.'],
    'active_only "yes"' => [['active_only' => 'yes'], 'active_only must be true or false.'],
    'active_only "true"' => [['active_only' => 'true'], 'active_only must be true or false.'],
    'active_only 5' => [['active_only' => 5], 'active_only must be true or false.'],
    'active_only list' => [['active_only' => [true]], 'active_only must be true or false.'],
]);

it('does not change the database', function () {
    Order::factory()->count(3)->create();
    Product::factory()->count(3)->create();
    Product::factory()->withImages(2)->create();
    User::factory()->create();

    $before = tableRowCounts();
    $updatedAt = Product::orderBy('id')->pluck('updated_at')->all();

    ShopServer::tool(ListProductsWithoutImagesTool::class)->assertOk();
    ShopServer::tool(ListProductsWithoutImagesTool::class, ['active_only' => false, 'limit' => 2])->assertOk();
    ShopServer::tool(ListProductsWithoutImagesTool::class, ['limit' => 500])->assertHasErrors();

    expect($before)->toHaveKeys(['customers', 'orders', 'products', 'product_images', 'users'])
        ->and(tableRowCounts())->toBe($before)
        ->and(Product::orderBy('id')->pluck('updated_at')->all())->toEqual($updatedAt)
        ->and(Customer::count())->toBe(3)
        ->and(ProductImage::count())->toBe(2);
});
