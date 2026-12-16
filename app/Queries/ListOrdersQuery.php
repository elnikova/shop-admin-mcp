<?php

namespace App\Queries;

use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

class ListOrdersQuery
{
    /**
     * Only these columns ever leave the database: no customer_id, no customer data.
     */
    private const COLUMNS = ['number', 'status', 'created_at', 'total', 'currency'];

    /**
     * Orders matching the filters, newest first, at most $limit of them,
     * plus the count of all matching orders before the limit.
     * Both dates are inclusive calendar days in UTC.
     *
     * @param  list<OrderStatus>  $statuses  empty = every status
     * @return array{items: Collection<int, Order>, total: int}
     */
    public function get(array $statuses, ?CarbonImmutable $from, ?CarbonImmutable $to, int $limit): array
    {
        $query = Order::query()
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', array_map(fn (OrderStatus $status) => $status->value, $statuses)))
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from->startOfDay()))
            ->when($to, fn ($query) => $query->where('created_at', '<', $to->startOfDay()->addDay()));

        $total = (clone $query)->count();

        $items = $query
            ->select(self::COLUMNS)
            ->orderByDesc('created_at')
            ->orderByDesc('id') // stable order for orders created in the same second
            ->limit($limit)
            ->get();

        return [
            'items' => $items,
            'total' => $total,
        ];
    }
}
