<?php

namespace App\Enums\EMemo;

/**
 * Status colour. Always shown with its plain word, never colour alone.
 * The memo's tag is the worst tag among its open clocks (BR-14).
 */
enum MemoTag: string
{
    case Grey = 'grey';
    case Green = 'green';
    case Orange = 'orange';
    case Red = 'red';

    public function label(): string
    {
        return match ($this) {
            self::Grey => 'No clock',
            self::Green => 'On track',
            self::Orange => 'Due soon',
            self::Red => 'Overdue',
        };
    }

    public function severity(): int
    {
        return match ($this) {
            self::Grey => 0,
            self::Green => 1,
            self::Orange => 2,
            self::Red => 3,
        };
    }

    /** @param iterable<self> $tags */
    public static function worst(iterable $tags): self
    {
        $worst = self::Grey;
        foreach ($tags as $tag) {
            if ($tag->severity() > $worst->severity()) {
                $worst = $tag;
            }
        }

        return $worst;
    }
}
