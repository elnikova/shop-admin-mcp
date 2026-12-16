<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\TreatsBlankAsMissing;
use App\Mcp\Tools\Concerns\ValidatesLimit;
use App\Models\Product;
use App\Queries\ListProductsWithoutImagesQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-products-without-images')]
#[Title('List products without images')]
#[Description('Lists products that have no image at all, sorted by SKU: sku and name. Only active products unless active_only is false. Reports how many products match in total ("Showing 20 of 34").')]
#[IsReadOnly]
class ListProductsWithoutImagesTool extends Tool
{
    use TreatsBlankAsMissing;
    use ValidatesLimit;

    public function __construct(private readonly ListProductsWithoutImagesQuery $query)
    {
        //
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->treatBlankAsMissing($request, ['active_only', 'limit']);

        $validated = $request->validate([
            // Laravel's "boolean" accepts true, false, 0, 1, "0" and "1".
            'active_only' => ['bail', 'nullable', 'boolean'],
            ...$this->limitRules(),
        ], [
            'active_only.boolean' => 'active_only must be true or false.',
            ...$this->limitMessages(),
        ]);

        $activeOnly = (bool) ($validated['active_only'] ?? true);
        $limit = $this->resolveLimit($validated);

        $result = $this->query->get($activeOnly, $limit);

        $products = $result['items']->map(fn (Product $product): array => [
            'sku' => $product->sku,
            'name' => $product->name,
        ])->all();

        $subject = $activeOnly ? 'active products without images' : 'products without images';

        if ($products === []) {
            $text = "No {$subject} found.";
        } else {
            $lines = [sprintf('Showing %d of %d %s, by SKU:', count($products), $result['total'], $subject)];

            foreach ($products as $product) {
                $lines[] = "{$product['sku']} | {$product['name']}";
            }

            $text = implode("\n", $lines);
        }

        return Response::make(Response::text($text))
            ->withStructuredContent([
                'filters' => [
                    'active_only' => $activeOnly,
                    'limit' => $limit,
                ],
                'products' => $products,
                'returned' => count($products),
                'total_matching' => $result['total'],
            ]);
    }

    /**
     * The schema stays simple for clients: optional parameters with their own type only. The server is more
     * lenient than the schema and also treats null and blank strings as omitted.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'active_only' => $schema->boolean()
                ->default(true)
                ->description('Only active products. Set to false to include inactive products. Omit for the default of true.'),
            'limit' => $this->limitSchema($schema, 'products'),
        ];
    }
}
