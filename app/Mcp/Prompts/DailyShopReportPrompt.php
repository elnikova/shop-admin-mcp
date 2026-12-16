<?php

namespace App\Mcp\Prompts;

use App\Mcp\Tools\Concerns\TreatsBlankAsMissing;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

/**
 * Tells the client which tools to call for one day and how to write the report.
 * The prompt reads no data itself: the numbers come from the tools the client calls.
 */
#[Name('daily-shop-report')]
#[Title('Daily shop report')]
#[Description('Asks the client to call all three shop tools for one day and write a short report.')]
class DailyShopReportPrompt extends Prompt
{
    use TreatsBlankAsMissing;

    public function handle(Request $request): Response
    {
        $this->treatBlankAsMissing($request, ['date']);

        // One clock reading for "today" and "yesterday", so both agree even across midnight.
        $now = CarbonImmutable::now('UTC');
        $today = $now->toDateString();
        $formatMessage = 'date must be a date in Y-m-d format, for example 2026-12-01.';

        $validated = $request->validate([
            'date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'before_or_equal:'.$today],
        ], [
            'date.string' => $formatMessage,
            'date.date_format' => $formatMessage,
            'date.before_or_equal' => 'date cannot be later than today (UTC).',
        ]);

        $date = $validated['date'] ?? $now->subDay()->toDateString();

        return Response::text($this->text($date, isToday: $date === $today));
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'date',
                description: 'Day of the report in Y-m-d format (UTC), for example 2026-12-01. Omit for yesterday.',
                required: false,
            ),
        ];
    }

    private function text(string $date, bool $isToday): string
    {
        $partialDay = $isToday
            ? "\n\n{$date} is today (UTC) and the day is not over yet. Start the report with the line \"Partial day: {$date} is not over yet, figures are up to now.\""
            : '';

        return <<<TEXT
            Write a short daily shop report for {$date} (UTC) using the Shop Server tools. Call each tool once with exactly these arguments:

            1. count-orders-by-status with date_from="{$date}" and date_to="{$date}": orders created that day, by status.
            2. list-orders with status=["paid","processing"] and limit=10, without dates: orders that are paid but not shipped yet, from any date. Use total_matching for the count.
            3. list-products-without-images with limit=10: active products that have no photo. Use total_matching for the count.

            Then write the report in this order, at most 15 lines:
            - Orders on {$date}: the total and the count per status; leave out statuses with 0.
            - Waiting for shipment as of now: the count (total_matching) and up to 10 order numbers with their date and amount, as the tool shows them. If total_matching is greater than 10, say that only the 10 newest are listed and older ones are not shown.
            - Products without images as of now: the count (total_matching) and up to 10 SKUs with names.
            - Attention: one or two points that need action, for example many orders waiting for shipment or many cancelled orders among those created that day. Write "Nothing urgent." if there are none.

            Rules: use only numbers the tools return. Do not estimate or add up revenue: list-orders returns at most 10 rows here, and orders can be in different currencies. If a tool returns an error, say which tool failed and continue with the others. The tools return no customer data; do not ask for it.{$partialDay}
            TEXT;
    }
}
