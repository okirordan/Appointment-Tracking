<?php

namespace App\Services\EMemo;

use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoReferenceSeries;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Issues registry references on dispatch (FR-8.1), for example
 * MoES/LEIT/MEMO/2026/0148. Patterns are settings (open decision D2).
 *
 * Each series is one counter row. The counter is incremented in place
 * (UPDATE … SET last_number = last_number + 1) before it is read, so the row
 * lock is taken first and concurrent dispatches queue behind it. A dispatch
 * that rolls back also rolls back its increment: numbers have no gaps and no
 * duplicates. The unique index on memos.reference is a final safeguard.
 */
class MemoReferenceService
{
    /** The series for paper memos Records scans in. */
    public const PAPER = 'paper';

    private const TYPE_CODES = [
        'internal_memo' => 'MEMO',
        'loose_minute' => 'LM',
        'circular' => 'CIRC',
        'submission' => 'SUB',
        'custom' => 'GEN',
        self::PAPER => 'PAPER',
    ];

    public function __construct(private EMemoSettings $settings) {}

    /**
     * Stamp the next reference on the memo and return it. Call this inside
     * the dispatch transaction so a failed dispatch releases the number.
     */
    public function issue(Memo $memo): string
    {
        if ($memo->reference !== null) {
            throw new LogicException('This memo already has a reference; references are never reissued.');
        }

        return DB::transaction(function () use ($memo) {
            $type = $memo->paper_origin ? self::PAPER : $memo->type->value;
            $pattern = $this->settings->referencePattern($type);
            $year = (int) now()->setTimezone(config('ememo.timezone'))->format('Y');
            $office = $this->officeCode($memo);
            $officeKey = str_contains($pattern, '{OFFICE}') ? $office : '*';
            $scope = "{$type}|{$officeKey}|{$year}";

            DB::table('memo_reference_series')->insertOrIgnore([
                'scope_key' => $scope,
                'memo_type' => $type,
                'office_code' => $officeKey,
                'year' => $year,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Increment first: this takes the row lock before anything is read.
            DB::table('memo_reference_series')->where('scope_key', $scope)->update([
                'last_number' => DB::raw('last_number + 1'),
                'last_issued_at' => now(),
                'updated_at' => now(),
            ]);
            $series = MemoReferenceSeries::query()->where('scope_key', $scope)->firstOrFail();
            $reference = $this->render($pattern, $office, $year, $type, $series->last_number);

            $memo->forceFill([
                'reference_series_id' => $series->id,
                'reference_number' => $series->last_number,
                'reference' => $reference,
            ])->save();

            return $reference;
        });
    }

    /** The reference the memo would get if dispatched now. Nothing is reserved. */
    public function preview(Memo $memo): string
    {
        $type = $memo->type->value;
        $pattern = $this->settings->referencePattern($type);
        $year = (int) now()->setTimezone(config('ememo.timezone'))->format('Y');
        $office = $this->officeCode($memo);
        $officeKey = str_contains($pattern, '{OFFICE}') ? $office : '*';
        $last = (int) MemoReferenceSeries::query()->where('scope_key', "{$type}|{$officeKey}|{$year}")->value('last_number');

        return $this->render($pattern, $office, $year, $type, $last + 1);
    }

    /** The next reference in a series. Nothing is reserved. */
    public function nextIn(MemoReferenceSeries $series): string
    {
        return $this->render($this->settings->referencePattern($series->memo_type), $series->office_code, $series->year, $series->memo_type, $series->last_number + 1);
    }

    /** Office code from the originating department (default) or unit. */
    public function officeCode(Memo $memo): string
    {
        $memo->loadMissing(['originDepartment:id,code', 'originUnit:id,code,department_id']);
        $unitCode = $memo->originUnit?->code;
        $departmentCode = $memo->originDepartment?->code;
        $code = $this->settings->officeCodeSource() === 'unit'
            ? ($unitCode ?? $departmentCode)
            : ($departmentCode ?? $unitCode);

        $clean = strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', (string) $code) ?? '');

        return $clean === '' ? 'MOES' : mb_substr($clean, 0, 20);
    }

    public function render(string $pattern, string $office, int $year, string $type, int $number): string
    {
        $text = str_replace(
            ['{OFFICE}', '{YYYY}', '{YY}', '{TYPE}'],
            [$office, (string) $year, substr((string) $year, -2), self::TYPE_CODES[$type]],
            $pattern,
        );

        return (string) preg_replace_callback('/\{(N{3,8})\}/', fn (array $match) => str_pad((string) $number, strlen($match[1]), '0', STR_PAD_LEFT), $text);
    }
}
