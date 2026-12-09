<?php

namespace App\Enums\EMemo;

/**
 * Memo priority. Deliberately separate from App\Enums\Priority, whose
 * low/medium/high/urgent scale belongs to assignments.
 */
enum MemoPriority: string
{
    case Normal = 'normal';
    case Urgent = 'urgent';
    case VeryUrgent = 'very_urgent';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::Urgent => 'Urgent',
            self::VeryUrgent => 'Very urgent',
        };
    }

    /** Default turnaround time in working days (open decision D3). */
    public function defaultTatDays(): int
    {
        return match ($this) {
            self::Normal => 5,
            self::Urgent => 2,
            self::VeryUrgent => 1,
        };
    }

    /** Urgent and very urgent alerts always go out instantly, never in a digest. */
    public function alertsInstantly(): bool
    {
        return $this !== self::Normal;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $priority) => $priority->value, self::cases());
    }
}
