<?php

namespace App\Mcp\Tools;

use App\Queries\CountOrdersByStatusQuery;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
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
    public function __construct(private readonly CountOrdersByStatusQuery $query)
    {
        //
    }

    public function handle(Request $request): ResponseFactory
    {
        $validated = $request->validate([
            'date_from' => $this->dateRules($request, 'date_from'),
            // after_or_equal only when date_from is given: without it Laravel would parse "date_from" as a literal date.
            'date_to' => [...$this->dateRules($request, 'date_to'), Rule::when(filled($request->get('date_from')), 'after_or_equal:date_from')],
        ], [
            ...$this->dateMessages('date_from', '2026-12-01'),
            ...$this->dateMessages('date_to', '2026-12-07'),
            'date_to.after_or_equal' => 'date_to must be the same day as date_from or later.',
        ]);

        $from = isset($validated['date_from']) ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['date_from'], 'UTC') : null;
        $to = isset($validated['date_to']) ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['date_to'], 'UTC') : null;

        $result = $this->query->get($from, $to);

        $period = match (true) {
            $from && $to => "{$from->toDateString()}..{$to->toDateString()}",
            (bool) $from => "from {$from->toDateString()}",
            (bool) $to => "until {$to->toDateString()}",
            default => 'all time',
        };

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
     * Rules for an optional Y-m-d date.
     * null means the same as a missing parameter (no filter).
     * "" and " " are rejected: "filled" is an implicit rule, so it runs for blank strings,
     * which Laravel would otherwise skip. It is added only for non-null values, because
     * "filled" also fails for null.
     * "bail" stops at the first failed rule, so the client gets one message, not several.
     *
     * @return list<mixed>
     */
    private function dateRules(Request $request, string $field): array
    {
        return [
            'bail',
            'nullable',
            Rule::when($request->get($field) !== null, 'filled'),
            'string',
            'date_format:Y-m-d',
        ];
    }

    /**
     * The same format message for every way a date can be wrong (blank, not a string, wrong format).
     *
     * @return array<string, string>
     */
    private function dateMessages(string $field, string $example): array
    {
        $message = "{$field} must be a date in Y-m-d format, for example {$example}.";

        return [
            "{$field}.filled" => $message,
            "{$field}.string" => $message,
            "{$field}.date_format" => $message,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'date_from' => $schema->string()
                ->format('date')
                ->nullable()
                ->description('Count only orders created on or after this day (Y-m-d, UTC). null or omitted: no lower bound.'),
            'date_to' => $schema->string()
                ->format('date')
                ->nullable()
                ->description('Count only orders created on or before this day (Y-m-d, UTC). null or omitted: no upper bound.'),
        ];
    }
}
