<?php

namespace App\Enums\EMemo;

enum MemoType: string
{
    case InternalMemo = 'internal_memo';
    case LooseMinute = 'loose_minute';
    case Circular = 'circular';
    case Submission = 'submission';
    /** The writer names the type themselves (memos.custom_type). Handled like an internal memo. */
    case Custom = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::InternalMemo => 'Internal Memo',
            self::LooseMinute => 'Loose Minute',
            self::Circular => 'Circular',
            self::Submission => 'Submission to the Minister',
            self::Custom => 'Custom',
        };
    }

    /** Heading printed on the official memo. */
    public function printedHeading(): string
    {
        return match ($this) {
            self::InternalMemo => 'INTERNAL MEMO',
            self::LooseMinute => 'LOOSE MINUTE',
            self::Circular => 'CIRCULAR',
            self::Submission => 'SUBMISSION',
            self::Custom => 'MEMO',
        };
    }

    /** Default reference pattern (open decision D2; editable in settings). */
    public function defaultReferencePattern(): string
    {
        return match ($this) {
            self::InternalMemo => 'MoES/{OFFICE}/MEMO/{YYYY}/{NNNN}',
            self::LooseMinute => 'MoES/{OFFICE}/LM/{YYYY}/{NNNN}',
            self::Circular => 'MoES/PS/CIRC/{YYYY}/{NNNN}',
            self::Submission => 'MoES/SUB/{YYYY}/{NNNN}',
            self::Custom => 'MoES/{OFFICE}/GEN/{YYYY}/{NNNN}',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $type) => $type->value, self::cases());
    }
}
