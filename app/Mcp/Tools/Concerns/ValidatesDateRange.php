<?php

namespace App\Mcp\Tools\Concerns;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use ValueError;

/**
 * Shared handling of the optional date_from / date_to filters (inclusive Y-m-d days, UTC),
 * so every tool validates and describes dates the same way.
 */
trait ValidatesDateRange
{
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
     * Rules for date_from and date_to. Call treatBlankAsMissing() for both fields first.
     * "bail" stops at the first failed rule, so the client gets one message per field.
     *
     * @return array<string, array<int, mixed>>
     */
    private function dateRangeRules(Request $request): array
    {
        $rules = ['bail', 'nullable', 'string', 'date_format:Y-m-d'];

        return [
            'date_from' => $rules,
            // The order check runs only when date_from itself is a valid date: a wrong date_from gets
            // its format error alone, and without a date_from Laravel would parse "date_from" as a literal date.
            'date_to' => [...$rules, Rule::when($this->isValidDate($request->get('date_from')), 'after_or_equal:date_from')],
        ];
    }

    /**
     * The same format message for every way a date can be wrong (not a string, wrong format).
     *
     * @return array<string, string>
     */
    private function dateRangeMessages(): array
    {
        $messages = ['date_to.after_or_equal' => 'date_to must be the same day as date_from or later.'];

        foreach (['date_from' => '2026-12-01', 'date_to' => '2026-12-07'] as $field => $example) {
            $message = "{$field} must be a date in Y-m-d format, for example {$example}.";
            $messages["{$field}.string"] = $message;
            $messages["{$field}.date_format"] = $message;
        }

        return $messages;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function parseDateRange(array $validated): array
    {
        $parse = fn (?string $date): ?CarbonImmutable => $date === null
            ? null
            : CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');

        return [$parse($validated['date_from'] ?? null), $parse($validated['date_to'] ?? null)];
    }

    /**
     * "2026-12-01..2026-12-07", "from 2026-12-01", "until 2026-12-07" or null when there is no date filter.
     */
    private function describeDateRange(?CarbonImmutable $from, ?CarbonImmutable $to): ?string
    {
        return match (true) {
            $from && $to => "{$from->toDateString()}..{$to->toDateString()}",
            (bool) $from => "from {$from->toDateString()}",
            (bool) $to => "until {$to->toDateString()}",
            default => null,
        };
    }

    /**
     * Same check as Laravel's date_format:Y-m-d rule, so the order rule runs exactly when the format rule passes.
     * Runs on raw input before validation, so it must never throw.
     */
    private function isValidDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        try {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        } catch (ValueError) {
            // Thrown for a value with a null byte; Laravel's date_format rule catches it the same way.
            return false;
        }

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
