<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoTag;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoParty;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use Carbon\CarbonImmutable;

/**
 * Starts and stops the working-time clocks on a memo's steps (section 4 of
 * the plan). Phase 2 opens and closes clocks as a memo moves; colour changes,
 * reminders and escalation are added with ememo:tick in phase 6.
 */
class MemoClockService
{
    public function __construct(private WorkingCalendar $calendar, private EMemoSettings $settings) {}

    public function start(
        Memo $memo,
        MemoClockKind $kind,
        ?Position $position = null,
        ?MemoParty $party = null,
        ?OrganizationalUnit $unit = null,
        ?CarbonImmutable $at = null,
    ): MemoClock {
        $start = $at ?? CarbonImmutable::now();
        $days = $kind === MemoClockKind::Gateway ? $this->settings->gatewayTatDays() : $this->settings->tatDays($memo->priority);
        $budget = $days * $this->calendar->minutesPerDay();

        $clock = MemoClock::query()->create([
            'memo_id' => $memo->id,
            'party_id' => $party?->id,
            'kind' => $kind,
            'position_id' => $position?->id ?? $party?->position_id,
            'user_id' => $party?->user_id,
            'organizational_unit_id' => $unit?->id,
            'started_at' => $start,
            'budget_minutes' => $budget,
            'due_at' => $this->calendar->addWorkingMinutes($start, $budget),
            'tag' => MemoTag::Green,
        ]);
        $this->refreshMemo($memo);

        return $clock;
    }

    /** Stop every open clock of the given kinds (all kinds when empty), optionally for one office. */
    public function complete(Memo $memo, array $kinds = [], ?int $positionId = null, string $outcome = 'done'): int
    {
        $query = MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at');
        if ($kinds !== []) {
            $query->whereIn('kind', array_map(fn (MemoClockKind $kind) => $kind->value, $kinds));
        }
        if ($positionId !== null) {
            $query->where('position_id', $positionId);
        }

        $count = 0;
        foreach ($query->get() as $clock) {
            $clock->forceFill(['completed_at' => now(), 'outcome' => $outcome])->save();
            $count++;
        }
        $this->refreshMemo($memo);

        return $count;
    }

    /** The memo shows the worst open clock and the latest due date among them (BR-14). */
    public function refreshMemo(Memo $memo): void
    {
        $open = MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')->get(['tag', 'due_at']);
        $tag = $open->isEmpty() ? MemoTag::Grey : MemoTag::worst($open->pluck('tag')->all());
        $due = $open->max('due_at');

        $changed = $memo->current_tag !== $tag;
        $memo->forceFill([
            'current_tag' => $tag,
            'due_at' => $due,
            'tag_changed_at' => $changed ? now() : $memo->tag_changed_at,
        ])->save();
    }
}
