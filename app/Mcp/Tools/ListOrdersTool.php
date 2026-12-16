<?php

namespace App\Mcp\Tools;

use App\Enums\OrderSort;
use App\Enums\OrderStatus;
use App\Mcp\Resources\OrdersTableApp;
use App\Mcp\Tools\Concerns\ValidatesDateRange;
use App\Mcp\Tools\Concerns\ValidatesLimit;
use App\Models\Order;
use App\Queries\ListOrdersQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-orders')]
#[Title('List orders')]
#[Description('Lists shop orders by creation time, newest first by default or oldest first with sort=oldest: number, status, created_at (ISO 8601, UTC), total_cents (integer, minor units) and currency. Filter by one or more statuses and by creation day (date_from / date_to, inclusive, Y-m-d, UTC). Reports how many orders match in total ("Showing 20 of 134"). created_at is when the order was created, not when it was paid or changed status. Never returns customer data.')]
#[IsReadOnly]
#[RendersApp(resource: OrdersTableApp::class)]
class ListOrdersTool extends Tool
{
    use ValidatesDateRange;
    use ValidatesLimit;

    public function __construct(private readonly ListOrdersQuery $query)
    {
        //
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->treatBlankAsMissing($request, ['status', 'date_from', 'date_to', 'limit', 'sort']);

        // An empty list means "no status filter", the same as a missing parameter.
        if ($request->get('status') === []) {
            $request->merge(['status' => null]);
        }

        $statusMessage = 'status must be a list of order statuses, for example ["paid", "processing"].';
        $unknownStatusMessage = 'Unknown status ":input". Allowed statuses: '.implode(', ', OrderStatus::values()).'.';
        $allowedSorts = implode(', ', OrderSort::values());

        $validated = $request->validate([
            'status' => ['bail', 'nullable', 'array', 'list'],
            'status.*' => ['bail', 'string', Rule::in(OrderStatus::values())],
            'sort' => ['bail', 'nullable', 'string', Rule::in(OrderSort::values())],
            ...$this->limitRules(),
            ...$this->dateRangeRules($request),
        ], [
            'status.array' => $statusMessage,
            'status.list' => $statusMessage,
            // A non-string item (a nested list, a number) is a wrong shape, not an unknown name;
            // :input would also stay unreplaced for a nested list.
            'status.*.string' => $statusMessage,
            'status.*.in' => $unknownStatusMessage,
            // A number, boolean or list is a wrong shape; :input would not name it well.
            'sort.string' => "sort must be one of: {$allowedSorts}.",
            'sort.in' => 'Unknown sort ":input". Allowed values: '.$allowedSorts.'.',
            ...$this->limitMessages(),
            ...$this->dateRangeMessages(),
        ]);

        $statuses = array_map(
            fn (string $status): OrderStatus => OrderStatus::from($status),
            array_values(array_unique($validated['status'] ?? [])),
        );
        [$from, $to] = $this->parseDateRange($validated);
        $limit = $this->resolveLimit($validated);
        $sort = OrderSort::from($validated['sort'] ?? OrderSort::Newest->value);

        $result = $this->query->get($statuses, $from, $to, $limit, $sort);

        $orders = $result['items']->map(fn (Order $order): array => [
            'number' => $order->number,
            'status' => $order->status->value,
            'created_at' => $order->created_at->utc()->toIso8601ZuluString(),
            'total_cents' => $order->total,
            'currency' => $order->currency,
        ])->all();

        $filters = $this->describeFilters($statuses, $this->describeDateRange($from, $to));

        if ($orders === []) {
            $text = $filters === null ? 'No orders found.' : "No orders found for {$filters}.";
        } else {
            $lines = [sprintf(
                'Showing %d of %d orders, %s%s:',
                count($orders),
                $result['total'],
                $sort->label(),
                $filters === null ? '' : " ({$filters})",
            )];

            foreach ($orders as $order) {
                $lines[] = implode(' | ', [
                    $order['number'],
                    $order['status'],
                    $order['created_at'],
                    $this->formatMoney($order['total_cents'], $order['currency']),
                ]);
            }

            $text = implode("\n", $lines);
        }

        return Response::make(Response::text($text))
            ->withStructuredContent([
                'filters' => [
                    'status' => $statuses === [] ? null : array_map(fn (OrderStatus $status) => $status->value, $statuses),
                    'date_from' => $from?->toDateString(),
                    'date_to' => $to?->toDateString(),
                    'limit' => $limit,
                    'sort' => $sort->value,
                ],
                'orders' => $orders,
                'returned' => count($orders),
                'total_matching' => $result['total'],
            ]);
    }

    /**
     * "status=paid,processing, 2026-12-01..2026-12-07" or null when nothing is filtered.
     *
     * @param  list<OrderStatus>  $statuses
     */
    private function describeFilters(array $statuses, ?string $period): ?string
    {
        $parts = [];

        if ($statuses !== []) {
            $parts[] = 'status='.implode(',', array_map(fn (OrderStatus $status) => $status->value, $statuses));
        }

        if ($period !== null) {
            $parts[] = $period;
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * 125000, "EUR" -> "1250.00 EUR". Integer math only; the shop uses currencies with 2 minor digits.
     */
    private function formatMoney(int $cents, string $currency): string
    {
        return sprintf('%d.%02d %s', intdiv($cents, 100), $cents % 100, $currency);
    }

    /**
     * The schema stays simple for clients: optional parameters with their own type only. The server is more
     * lenient than the schema and also treats null, blank strings and an empty status list as omitted.
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->array()
                ->items($schema->string()->enum(OrderStatus::values()))
                ->description('Only orders with one of these statuses. Omit for all statuses.'),
            'date_from' => $schema->string()
                ->format('date')
                ->description('Only orders created on or after this day (Y-m-d, UTC). Omit for no lower bound.'),
            'date_to' => $schema->string()
                ->format('date')
                ->description('Only orders created on or before this day (Y-m-d, UTC). Omit for no upper bound.'),
            'limit' => $this->limitSchema($schema, 'orders'),
            'sort' => $schema->string()
                ->enum(OrderSort::values())
                ->default(OrderSort::Newest->value)
                ->description('Order by creation time: newest (newest first) or oldest (oldest first). Omit for newest first.'),
        ];
    }
}
