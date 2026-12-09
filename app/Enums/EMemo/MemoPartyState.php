<?php

namespace App\Enums\EMemo;

enum MemoPartyState: string
{
    case Pending = 'pending';
    case Current = 'current';
    case Done = 'done';
    case Skipped = 'skipped';
    case Returned = 'returned';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
