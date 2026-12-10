<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Models\Position;
use App\Models\UserPosition;
use Illuminate\Support\Facades\DB;

/**
 * Coverage gaps (FR-7.4): active offices that memos are waiting on, with no
 * current holder, substantive or acting. Counts only: a gap never reveals
 * which memos are waiting, so confidential memos stay hidden.
 */
class CoverageGapDetector
{
    public function __construct(
        private MemoReportingLine $line,
        private MemoOfficeDirectory $offices,
    ) {}

    /**
     * @param  list<int>|null  $supervisedBy  only offices reporting to these offices; null for all
     * @return list<array{position_id: int, office: string, open: int, supervisor: string|null, supervisor_position_id: int|null}>
     */
    public function gaps(?array $supervisedBy = null): array
    {
        $waiting = DB::table('memo_parties')
            ->join('memos', 'memos.id', '=', 'memo_parties.memo_id')
            ->where('memo_parties.state', MemoPartyState::Current->value)
            ->whereIn('memos.status', MemoStatus::openValues())
            ->whereNotNull('memo_parties.position_id')
            ->groupBy('memo_parties.position_id')
            ->selectRaw('memo_parties.position_id, count(distinct memo_parties.memo_id) as open')
            ->pluck('open', 'position_id');
        // A merged post's memos wait on the post it became.
        $into = Position::withTrashed()->whereIn('id', $waiting->keys())->whereNotNull('merged_into_position_id')->pluck('merged_into_position_id', 'id');
        $covered = UserPosition::query()->current()
            ->whereHas('user', fn ($user) => $user->where('active', true)->where('locked', false))
            ->pluck('position_id')->flip();
        $waiting = $waiting->groupBy(fn ($open, $id) => $into[$id] ?? $id, preserveKeys: true)->map->sum()
            ->reject(fn ($open, $id) => $covered->has($id));
        if ($waiting->isEmpty()) {
            return [];
        }

        $positions = Position::query()->where('active', true)->whereIn('id', $waiting->keys())->orderBy('title')->get()
            ->when($supervisedBy !== null, fn ($all) => $all->filter(fn (Position $position) => in_array($this->line->supervisorOf($position)?->id, $supervisedBy, true)));
        $labels = $this->offices->labelsFor($positions);

        return $positions->map(function (Position $position) use ($waiting, $labels) {
            $supervisor = $this->line->supervisorOf($position);

            return [
                'position_id' => $position->id,
                'office' => $labels[$position->id] ?? $position->title,
                'open' => (int) $waiting[$position->id],
                'supervisor' => $supervisor === null ? null : $this->offices->label($supervisor),
                'supervisor_position_id' => $supervisor?->id,
            ];
        })->values()->all();
    }
}
