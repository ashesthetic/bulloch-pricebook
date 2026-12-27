<?php

namespace App\Enums;

enum StockEntryType: string
{
    case Receive = 'receive';
    case Count = 'count';
    case Waste = 'waste';
    case Undo = 'undo';

    /** The types a person can enter; undo entries are only made by undoing one. */
    public static function enterable(): array
    {
        return [self::Receive, self::Count, self::Waste];
    }

    public function label(): string
    {
        return match ($this) {
            self::Receive => 'Receive',
            self::Count => 'Count',
            self::Waste => 'Waste',
            self::Undo => 'Undo',
        };
    }

    public function question(): string
    {
        return match ($this) {
            self::Receive => 'How many arrived?',
            self::Count => 'How many are on the shelf and in the back now?',
            self::Waste => 'How many were thrown out?',
            self::Undo => '',
        };
    }

    public function submitLabel(): string
    {
        return match ($this) {
            self::Receive => 'Add to stock',
            self::Count => 'Save count',
            self::Waste => 'Record waste',
            self::Undo => 'Undo',
        };
    }

    public function describe(int $quantity): string
    {
        return match ($this) {
            self::Receive => "Received {$quantity}",
            self::Count => "Counted {$quantity}",
            self::Waste => "Wasted {$quantity}",
            self::Undo => 'Undone',
        };
    }

    /** A count of zero is real; receiving or wasting zero isn't. */
    public function minimum(): int
    {
        return $this === self::Count ? 0 : 1;
    }
}
