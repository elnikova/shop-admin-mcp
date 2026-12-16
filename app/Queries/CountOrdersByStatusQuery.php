<?php

namespace App\Queries;

use App\Enums\OrderStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;

class CountOrdersByStatusQuery
{
    /**
     * Count orders per status, every status included (0 when none).
     * Both dates are inclusive calendar days in UTC.
     *
     * @return array{items: array<string, int>, total: int}
     */
    public function get(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): array
    {
        $counts = Order::query()
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from->startOfDay()))
            ->when($to, fn ($query) => $query->where('created_at', '<', $to->startOfDay()->addDay()))
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate')
            ->toBase()
            ->pluck('aggregate', 'status');

        $items = [];

        foreach (OrderStatus::cases() as $status) {
            $items[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        return [
            'items' => $items,
            'total' => array_sum($items),
        ];
    }
}
