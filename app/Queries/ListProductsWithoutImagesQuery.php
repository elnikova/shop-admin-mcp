<?php

namespace App\Queries;

use App\Models\Product;
use Illuminate\Database\Eloquent\Collection;

class ListProductsWithoutImagesQuery
{
    /**
     * Only these columns ever leave the database.
     */
    private const COLUMNS = ['sku', 'name'];

    /**
     * Products with zero rows in product_images, by SKU, at most $limit of them,
     * plus the count of all matching products before the limit.
     *
     * @return array{items: Collection<int, Product>, total: int}
     */
    public function get(bool $activeOnly, int $limit): array
    {
        $query = Product::query()
            ->whereDoesntHave('images')
            ->when($activeOnly, fn ($query) => $query->where('is_active', true));

        $total = (clone $query)->count();

        $items = $query
            ->select(self::COLUMNS)
            ->orderBy('sku')
            ->orderBy('id') // stable order even if SKUs ever compare equal (e.g. by collation)
            ->limit($limit)
            ->get();

        return [
            'items' => $items,
            'total' => $total,
        ];
    }
}
