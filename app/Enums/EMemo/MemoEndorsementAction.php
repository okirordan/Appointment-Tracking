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
    case ClarificationRequested = 'clarification_requested';
    case ClarificationGiven = 'clarification_given';
    case ClarificationWithdrawn = 'clarification_withdrawn';
    case Received = 'received';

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
            self::ClarificationRequested => 'Clarification requested',
            self::ClarificationGiven => 'Clarification given',
            self::ClarificationWithdrawn => 'Clarification request withdrawn',
            self::Received => 'Received and acknowledged',
        };
    }

    /** The action and who it concerned, as it reads on the minute. */
    public function describe(?string $target): string
    {
        if ($target === null || $target === '') {
            return $this->label();
        }

        return match ($this) {
            self::ClarificationRequested => "{$this->label()} from {$target}",
            self::ClarificationWithdrawn => "{$this->label()} ({$target} had not replied)",
            self::Forwarded, self::Returned, self::Resubmitted, self::ClarificationGiven => "{$this->label()} to {$target}",
            default => "{$this->label()}, returned to {$target}",
        };
    }

    /** Minutes that can end a memo: the last of these on a closed memo is its outcome. */
    public static function closingValues(): array
    {
        return array_map(fn (self $action) => $action->value, [
            self::Approved, self::ApprovedWithConditions, self::NotApproved, self::Deferred, self::Closed,
        ]);
    }

    /** Colour of the action on the minute: never the only signal, the label is always shown. */
    public function tone(): string
    {
        return match ($this) {
            self::Approved, self::ApprovedWithConditions, self::Received => 'good',
            self::NotApproved, self::Returned => 'bad',
            self::Deferred, self::ClarificationRequested => 'warn',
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
