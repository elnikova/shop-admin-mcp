<?php

namespace App\Enums;

/**
 * Sort order of list-orders by order creation time (created_at).
 */
enum OrderSort: string
{
    case Newest = 'newest';
    case Oldest = 'oldest';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * "newest first" / "oldest first", as the text result and the orders table show it.
     */
    public function label(): string
    {
        return "{$this->value} first";
    }
}
