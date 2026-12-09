<?php

namespace App\Enums\EMemo;

enum MemoPartyRole: string
{
    case From = 'from';
    case To = 'to';
    case Thru = 'thru';
    case Cc = 'cc';
    case Minutee = 'minutee';
    case Forwardee = 'forwardee';
    case Adviser = 'adviser';

    public function label(): string
    {
        return match ($this) {
            self::From => 'From',
            self::To => 'To',
            self::Thru => 'Thru',
            self::Cc => 'Cc',
            self::Minutee => 'Minuted to',
            self::Forwardee => 'Forwarded to',
            self::Adviser => 'Adviser',
        };
    }

    /**
     * Parties who may see a confidential memo. Cc offices never may (BR-15),
     * and confidential memos cannot carry Cc offices at all.
     *
     * @return list<string>
     */
    public static function confidentialValues(): array
    {
        return [self::From->value, self::To->value, self::Thru->value, self::Minutee->value, self::Forwardee->value, self::Adviser->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $role) => $role->value, self::cases());
    }
}
