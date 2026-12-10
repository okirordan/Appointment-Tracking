<?php

namespace App\Enums\EMemo;

/** Each open step on a memo has a clock of one of these kinds (FR-9.3). */
enum MemoClockKind: string
{
    case Review = 'review';
    case Thru = 'thru';
    case Gateway = 'gateway';
    case Holder = 'holder';
    case Assignee = 'assignee';
    case Queried = 'queried';
    case Adviser = 'adviser';
    case Clarification = 'clarification';

    public function label(): string
    {
        return match ($this) {
            self::Review => 'Signatory review',
            self::Thru => 'Thru',
            self::Gateway => 'Gateway',
            self::Holder => 'Holder',
            self::Assignee => 'Assignee',
            self::Queried => 'Queried office',
            self::Adviser => 'Adviser',
            self::Clarification => 'Clarification',
        };
    }
}
