<?php

namespace App\Enums\EMemo;

enum MemoDecisionOutcome: string
{
    case Approved = 'approved';
    case ApprovedWithConditions = 'approved_with_conditions';
    case NotApproved = 'not_approved';
    case Deferred = 'deferred';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'Approved',
            self::ApprovedWithConditions => 'Approved with conditions',
            self::NotApproved => 'Not approved',
            self::Deferred => 'Deferred',
        };
    }
}
