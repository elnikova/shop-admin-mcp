<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ValidatesDateRange;
use App\Queries\CountOrdersByStatusQuery;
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

#[Name('count-orders-by-status')]
#[Title('Count orders by status')]
#[Description('Counts shop orders per status (every status, including those with 0) plus the total. Optionally limit to orders created between date_from and date_to (inclusive, Y-m-d, UTC).')]
#[IsReadOnly]
class CountOrdersByStatusTool extends Tool
{
    use ValidatesDateRange;

    public function __construct(private readonly CountOrdersByStatusQuery $query)
    {
        //
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->treatBlankAsMissing($request, ['date_from', 'date_to']);

        $validated = $request->validate($this->dateRangeRules($request), $this->dateRangeMessages());

        [$from, $to] = $this->parseDateRange($validated);

        $result = $this->query->get($from, $to);

        $period = $this->describeDateRange($from, $to) ?? 'all time';

        $lines = ["Orders by status ({$period}):"];

        foreach ($result['items'] as $status => $count) {
            $lines[] = "- {$status}: {$count}";
        }

        $lines[] = "Total: {$result['total']}";

        return Response::make(Response::text(implode("\n", $lines)))
            ->withStructuredContent([
                'date_from' => $from?->toDateString(),
                'date_to' => $to?->toDateString(),
                'counts' => $result['items'],
                'total' => $result['total'],
            ]);
    }

    /**
     * The schema stays simple for clients: optional strings only. The server is more lenient
     * than the schema and also treats null and blank strings as omitted (treatBlankAsMissing, nullable).
     *
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'date_from' => $schema->string()
                ->format('date')
                ->description('Count only orders created on or after this day (Y-m-d, UTC). Omit for no lower bound.'),
            'date_to' => $schema->string()
                ->format('date')
                ->description('Count only orders created on or before this day (Y-m-d, UTC). Omit for no upper bound.'),
        ];
    }
}
