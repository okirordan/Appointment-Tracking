<?php

namespace App\Enums\EMemo;

enum MemoAction: string
{
    case ForInformation = 'for_information';
    case ForAction = 'for_action';
    case ForApproval = 'for_approval';
    case ForComment = 'for_comment';

    public function label(): string
    {
        return match ($this) {
            self::ForInformation => 'For information',
            self::ForAction => 'For action',
            self::ForApproval => 'For approval',
            self::ForComment => 'For comment',
        };
    }

    /** A For-approval memo cannot close without a recorded decision (FR-6.1). */
    public function requiresDecision(): bool
    {
        return $this === self::ForApproval;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $action) => $action->value, self::cases());
    }
}
