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
    /** Away with an earlier officer who was asked for clarification; comes back to the one who asked. */
    case Clarification = 'clarification';
    /** Closed by the final recipient and sent back; complete once the originator has received it. */
    case ClosedReturned = 'closed_returned';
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
            self::Clarification => 'Clarification Requested',
            self::ClosedReturned => 'Closed – Returned to Originator',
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
        return in_array($this, [self::AtThru, self::AtGateway, self::WithHolder, self::Minuted, self::ForDecision, self::Acknowledging, self::Clarification], true);
    }

    /** The final recipient has closed it, whether or not the originator has received it yet. */
    public function isClosed(): bool
    {
        return in_array($this, [self::ClosedReturned, self::Closed], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Returned, self::Recalled, self::ClosedReturned, self::Closed], true);
    }

    /** @return list<string> */
    public static function closedValues(): array
    {
        return [self::ClosedReturned->value, self::Closed->value];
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
