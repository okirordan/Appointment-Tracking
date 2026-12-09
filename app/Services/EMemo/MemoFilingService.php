<?php

namespace App\Services\EMemo;

use App\Models\EMemo\Memo;
use App\Models\SubjectFile;
use Illuminate\Support\Facades\DB;

/**
 * Files a memo on a subject file (FR-8.2): the memo takes the file's next
 * folio number, under a row lock so two memos never share a folio.
 */
class MemoFilingService
{
    /** @return int the folio number the memo took */
    public function file(Memo $memo, SubjectFile $file): int
    {
        return DB::transaction(function () use ($memo, $file) {
            $locked = SubjectFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            $folio = (int) $locked->next_folio;
            $locked->forceFill(['next_folio' => $folio + 1])->save();
            $memo->forceFill(['subject_file_id' => $locked->id, 'folio_number' => $folio])->save();

            return $folio;
        });
    }
}
