<?php

namespace App\Enums\EMemo;

/** What an officer did when they wrote their minute on the memo. */
enum MemoEndorsementAction: string
{
    case Forwarded = 'forwarded';
    case Returned = 'returned';
    case Resubmitted = 'resubmitted';
    case Approved = 'approved';
    case ApprovedWithConditions = 'approved_with_conditions';
    case NotApproved = 'not_approved';
    case Deferred = 'deferred';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Forwarded => 'Forwarded',
            self::Returned => 'Returned',
            self::Resubmitted => 'Resubmitted',
            self::Approved => 'Approved',
            self::ApprovedWithConditions => 'Approved with conditions',
            self::NotApproved => 'Not approved',
            self::Deferred => 'Deferred',
            self::Closed => 'Commented and closed',
        };
    }

    /** Colour of the action on the minute: never the only signal, the label is always shown. */
    public function tone(): string
    {
        return match ($this) {
            self::Approved, self::ApprovedWithConditions => 'good',
            self::NotApproved, self::Returned => 'bad',
            self::Deferred => 'warn',
            default => 'neutral',
        };
    }

    public static function forDecision(MemoDecisionOutcome $outcome): self
    {
        return match ($outcome) {
            MemoDecisionOutcome::Approved => self::Approved,
            MemoDecisionOutcome::ApprovedWithConditions => self::ApprovedWithConditions,
            MemoDecisionOutcome::NotApproved => self::NotApproved,
            MemoDecisionOutcome::Deferred => self::Deferred,
        };
    }
}
