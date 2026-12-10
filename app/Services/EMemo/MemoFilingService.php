<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Models\EMemo\Memo;
use App\Models\SubjectFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Files a memo on a subject file (FR-8.2): the memo takes the file's next
 * folio number, under a row lock so two memos never share a folio. Records
 * may move a filed memo with a reason; the folio it leaves is never reused.
 */
class MemoFilingService
{
    public function __construct(private MemoHistory $history) {}

    /** @return int the folio number the memo took */
    public function file(Memo $memo, SubjectFile $file, MemoActor $actor, ?string $reason = null): int
    {
        return DB::transaction(function () use ($memo, $file, $actor, $reason) {
            $current = Memo::query()->lockForUpdate()->with('subjectFile')->findOrFail($memo->id);
            $locked = SubjectFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'open' || ($locked->confidential && ! $current->confidential)) {
                throw ValidationException::withMessages(['subject_file_id' => 'That subject file is closed or not available for this memo.']);
            }
            if ($current->disposal_list_id !== null || $current->disposed_at !== null) {
                throw ValidationException::withMessages(['subject_file_id' => 'This memo is on a disposal list and cannot be moved.']);
            }
            $from = null;
            if ($current->folio_number !== null) {
                $from = "{$current->subjectFile?->code} · Folio {$current->folio_number}";
                if ($current->subject_file_id === $locked->id) {
                    throw ValidationException::withMessages(['subject_file_id' => "This memo is already on {$from}."]);
                }
                if (blank($reason)) {
                    throw ValidationException::withMessages(['reason' => "This memo is already on {$from}. Give the reason for moving it."]);
                }
            }

            $folio = (int) $locked->next_folio;
            $locked->forceFill(['next_folio' => $folio + 1])->save();
            $memo->forceFill([
                'subject_file_id' => $locked->id,
                'folio_number' => $folio,
                'filed_at' => now(),
                'filed_by_user_id' => $actor->realUser()->id,
            ])->save();
            $memo->unsetRelation('subjectFile');
            $this->history->record($memo, MemoEventType::Filed, $actor->user, array_filter([
                'subject_file' => "{$locked->code} · Folio {$folio}",
                'moved_from' => $from,
                'reason' => $from === null ? null : $reason,
            ]));

            return $folio;
        });
    }
}
