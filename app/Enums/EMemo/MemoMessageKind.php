<?php

namespace App\Enums\EMemo;

/** Thread message kinds (FR-5.2). Messages are immutable once posted. */
enum MemoMessageKind: string
{
    case Reply = 'reply';
    case Query = 'query';
    case Response = 'response';
    case Feedback = 'feedback';
    case Comment = 'comment';
    case Correction = 'correction';
    case Minute = 'minute';
    case AdviceBrief = 'advice_brief';

    public function label(): string
    {
        return match ($this) {
            self::AdviceBrief => 'Advice brief',
            default => ucfirst($this->value),
        };
    }
}
