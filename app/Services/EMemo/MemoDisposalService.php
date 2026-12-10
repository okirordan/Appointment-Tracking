<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoDisposalList;
use App\Models\RetentionClass;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Retention and disposal (FR-8.6, BR-18). A memo is due once it is closed,
 * filed, and its file's retention period has passed since it was closed. It
 * is disposed of only through a list one Records officer prepares and another
 * approves. Disposal marks the memo: no memo, attachment or history is deleted.
 */
class MemoDisposalService
{
    public function __construct(private MemoHistory $history, private AuditLogger $audit) {}

    /**
     * Memos past their retention period and not yet on a list.
     *
     * @return Builder<Memo>
     */
    public function due(bool $confidential = false): Builder
    {
        return $this->pastRetention($confidential)->whereNull('memos.disposal_list_id');
    }

    /** @param list<int> $memoIds */
    public function create(MemoActor $actor, string $title, array $memoIds): MemoDisposalList
    {
        return DB::transaction(function () use ($actor, $title, $memoIds) {
            $memos = $this->due()->whereKey($memoIds)->lockForUpdate()->get();
            if ($memos->isEmpty() || $memos->count() !== count(array_unique($memoIds))) {
                throw ValidationException::withMessages(['memos' => 'Some of these memos are no longer due for disposal. Reload the page and choose again.']);
            }
            $list = MemoDisposalList::query()->create(['title' => $title, 'status' => 'draft', 'created_by_user_id' => $actor->realUser()->id]);
            foreach ($memos as $memo) {
                $list->items()->create(['memo_id' => $memo->id]);
                $memo->forceFill(['disposal_list_id' => $list->id])->save();
                $this->history->record($memo, MemoEventType::MarkedForDisposal, $actor->user, ['list' => $title]);
            }
            $this->audit->log('ememo', 'Prepared a disposal list', $actor->user, 'MemoDisposalList', $list->id, ['title' => $title, 'memos' => $memos->count()]);

            return $list;
        });
    }

    public function approve(MemoDisposalList $list, MemoActor $actor, string $authority): void
    {
        DB::transaction(function () use ($list, $actor, $authority) {
            $list = $this->lock($list, ['draft']);
            if ($list->created_by_user_id === $actor->realUser()->id) {
                throw ValidationException::withMessages(['list' => 'Another Records officer must approve a list you prepared.']);
            }
            $this->assertStillDue($list);
            $list->forceFill(['status' => 'approved', 'authority_reference' => $authority, 'approved_by_user_id' => $actor->realUser()->id, 'approved_at' => now()])->save();
            $this->audit->log('ememo', 'Approved a disposal list', $actor->user, 'MemoDisposalList', $list->id, ['title' => $list->title, 'authority' => $authority]);
        });
    }

    /** Record that an approved list was carried out: its memos are marked as disposed of. */
    public function carryOut(MemoDisposalList $list, MemoActor $actor): int
    {
        return DB::transaction(function () use ($list, $actor) {
            $list = $this->lock($list, ['approved']);
            $this->assertStillDue($list);
            $memos = Memo::query()->where('disposal_list_id', $list->id)->with('subjectFile.retentionClass')->lockForUpdate()->get();
            foreach ($memos as $memo) {
                $class = $memo->subjectFile->retentionClass;
                $memo->forceFill(['disposed_at' => now(), 'retention_class_id' => $class->id])->save();
                $this->history->record($memo, MemoEventType::Disposed, $actor->user, [
                    'note' => "{$class->actionLabel()}, list “{$list->title}”, authority {$list->authority_reference}",
                ]);
            }
            $list->forceFill(['status' => 'carried_out', 'carried_out_by_user_id' => $actor->realUser()->id, 'carried_out_at' => now()])->save();
            $this->audit->log('ememo', 'Carried out a disposal list', $actor->user, 'MemoDisposalList', $list->id, ['title' => $list->title, 'memos' => $memos->count()]);

            return $memos->count();
        });
    }

    /** Give up a list that has not been carried out. Its memos can go on another one; the list is kept. */
    public function cancel(MemoDisposalList $list, MemoActor $actor, string $reason): void
    {
        DB::transaction(function () use ($list, $actor, $reason) {
            $list = $this->lock($list, ['draft', 'approved']);
            foreach (Memo::query()->where('disposal_list_id', $list->id)->lockForUpdate()->get() as $memo) {
                $memo->forceFill(['disposal_list_id' => null])->save();
                $this->history->record($memo, MemoEventType::ReleasedFromDisposal, $actor->user, ['list' => $list->title]);
            }
            $list->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();
            $this->audit->log('ememo', 'Cancelled a disposal list', $actor->user, 'MemoDisposalList', $list->id, ['title' => $list->title, 'reason' => $reason]);
        });
    }

    /** @return Builder<Memo> */
    private function pastRetention(bool $confidential): Builder
    {
        $classes = RetentionClass::query()->whereNotNull('retention_years')->where('disposal_action', '!=', 'permanent')->get();

        return Memo::query()->where('memos.status', MemoStatus::Closed->value)->where('memos.confidential', $confidential)
            ->whereNotNull('memos.folio_number')->whereNull('memos.disposed_at')
            ->where(function (Builder $past) use ($classes) {
                $past->whereRaw('1 = 0');
                foreach ($classes as $class) {
                    $past->orWhere(fn (Builder $memo) => $memo->where('memos.closed_at', '<=', now()->subYears($class->retention_years))
                        ->whereHas('subjectFile', fn (Builder $file) => $file->where('retention_class_id', $class->id)));
                }
            });
    }

    /** The retention class of a file may have changed since the list was prepared. */
    private function assertStillDue(MemoDisposalList $list): void
    {
        $listed = $list->items()->count();
        $due = $this->pastRetention(false)->where('memos.disposal_list_id', $list->id)->count();
        if ($listed === 0 || $due !== $listed) {
            throw ValidationException::withMessages(['list' => ($listed - $due).' of the memos on this list are no longer past their retention period. Cancel the list and prepare a new one.']);
        }
    }

    /** @param list<string> $statuses */
    private function lock(MemoDisposalList $list, array $statuses): MemoDisposalList
    {
        $locked = MemoDisposalList::query()->lockForUpdate()->findOrFail($list->id);
        if (! in_array($locked->status, $statuses, true)) {
            throw ValidationException::withMessages(['list' => 'This list has changed. Reload the page.']);
        }

        return $locked;
    }
}
