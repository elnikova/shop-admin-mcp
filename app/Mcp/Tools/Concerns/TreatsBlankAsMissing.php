<?php

namespace App\Mcp\Tools\Concerns;

use Laravel\Mcp\Request;

/**
 * Spec rule for every tool: an optional parameter sent as null, "" or a whitespace-only string
 * behaves exactly as if it were left out. Clients such as MCP Inspector send "" for a cleared form field.
 */
trait TreatsBlankAsMissing
{
    /**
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
}
