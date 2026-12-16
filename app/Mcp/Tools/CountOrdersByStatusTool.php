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
    /**
     * Optional Y-m-d date. Blank values are turned into null before validation (treatBlankAsMissing).
     * "bail" stops at the first failed rule, so the client gets one message, not several.
     */
    private const DATE_RULES = ['bail', 'nullable', 'string', 'date_format:Y-m-d'];

    public function __construct(private readonly CountOrdersByStatusQuery $query)
    {
        //
    }

    public function handle(Request $request): ResponseFactory
    {
        $this->treatBlankAsMissing($request, ['date_from', 'date_to']);

        $validated = $request->validate([
            'date_from' => self::DATE_RULES,
            // after_or_equal only when date_from is given: without it Laravel would parse "date_from" as a literal date.
            'date_to' => [...self::DATE_RULES, Rule::when($request->get('date_from') !== null, 'after_or_equal:date_from')],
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
     * Spec rule: null, "" and whitespace-only strings mean the same as a missing parameter.
     * Clients such as MCP Inspector send "" for a cleared form field.
     *
     * @param  list<string>  $fields
     */
    private function treatBlankAsMissing(Request $request, array $fields): void
    {
        foreach ($fields as $field) {
            $value = $request->get($field);

            if (is_string($value) && trim($value) === '') {
                $request->merge([$field => null]);
            }
        }
    }

    /**
     * The same format message for every way a date can be wrong (not a string, wrong format).
     *
     * @return array<string, string>
     */
    private function dateMessages(string $field, string $example): array
    {
        $message = "{$field} must be a date in Y-m-d format, for example {$example}.";

        return [
            "{$field}.string" => $message,
            "{$field}.date_format" => $message,
        ];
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
