<?php

namespace App\Enums\EMemo;

/** Memo lifecycle (plan section 3). The colour tag is tracked separately. */
enum MemoStatus: string
{
    case Draft = 'draft';
    case UnderReview = 'under_review';
    case AtThru = 'at_thru';
    case AtGateway = 'at_gateway';
    case WithHolder = 'with_holder';
    case Minuted = 'minuted';
    case ForDecision = 'for_decision';
    case Acknowledging = 'acknowledging';
    case Returned = 'returned';
    case Recalled = 'recalled';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::UnderReview => 'Under review',
            self::AtThru => 'At Thru',
            self::AtGateway => 'At gateway',
            self::WithHolder => 'With holder',
            self::Minuted => 'Minuted',
            self::ForDecision => 'For decision',
            self::Acknowledging => 'Acknowledging',
            self::Returned => 'Returned',
            self::Recalled => 'Recalled',
            self::Closed => 'Closed',
        };
    }

    /** Not yet signed and dispatched: the body may still change. */
    public function isPreDispatch(): bool
    {
        return in_array($this, [self::Draft, self::UnderReview], true);
    }

    /** Dispatched and still being worked on. */
    public function isOpen(): bool
    {
        return in_array($this, [self::AtThru, self::AtGateway, self::WithHolder, self::Minuted, self::ForDecision, self::Acknowledging], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Returned, self::Recalled, self::Closed], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $status) => $status->value, self::cases());
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_values(array_map(fn (self $status) => $status->value, array_filter(self::cases(), fn (self $status) => $status->isOpen())));
    }
}
