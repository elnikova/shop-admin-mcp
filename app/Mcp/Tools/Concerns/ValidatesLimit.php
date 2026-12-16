<?php

namespace App\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Shared handling of the optional "limit" parameter of the list tools (default 20, 1 to 100),
 * so every list tool validates, describes and applies it the same way.
 * Call treatBlankAsMissing() for "limit" first; the trait brings it along.
 */
trait ValidatesLimit
{
    use TreatsBlankAsMissing;

    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    /**
     * @return array<string, array<int, string>>
     */
    private function limitRules(): array
    {
        // "numeric" first: it rejects booleans, which "integer" alone would accept as 1.
        return ['limit' => ['bail', 'nullable', 'numeric', 'integer', 'min:1', 'max:'.self::MAX_LIMIT]];
    }

    /**
     * One message for every way the limit can be wrong.
     *
     * @return array<string, string>
     */
    private function limitMessages(): array
    {
        $message = 'limit must be a whole number from 1 to '.self::MAX_LIMIT.'.';

        return [
            'limit.numeric' => $message,
            'limit.integer' => $message,
            'limit.min' => $message,
            'limit.max' => $message,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveLimit(array $validated): int
    {
        return (int) ($validated['limit'] ?? self::DEFAULT_LIMIT);
    }

    private function limitSchema(JsonSchema $schema, string $items): Type
    {
        return $schema->integer()
            ->min(1)
            ->max(self::MAX_LIMIT)
            ->default(self::DEFAULT_LIMIT)
            ->description("Maximum number of {$items} to return. Omit for the default of ".self::DEFAULT_LIMIT.'.');
    }
}
