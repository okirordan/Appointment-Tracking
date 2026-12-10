<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoTag;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoBringUp;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoClockPause;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoParty;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Starts and stops the working-time clocks on a memo's steps (section 4 of
 * the plan). Opening a clock tells whoever must now act; colour changes,
 * reminders and escalation run in ememo:tick (MemoClockMonitor).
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
        ?CarbonInterface $at = null,
        ?int $userId = null,
    ): MemoClock {
        $start = $at === null ? CarbonImmutable::now() : CarbonImmutable::instance($at);
        $days = $kind === MemoClockKind::Gateway ? $this->settings->gatewayTatDays() : $this->settings->tatDays($memo->priority);
        $budget = $days * $this->calendar->minutesPerDay();

        $clock = MemoClock::query()->create([
            'memo_id' => $memo->id,
            'party_id' => $party?->id,
            'kind' => $kind,
            'position_id' => $position?->id ?? $party?->position_id,
            'user_id' => $userId ?? $party?->user_id,
            'organizational_unit_id' => $unit?->id,
            'started_at' => $start,
            'budget_minutes' => $budget,
            'due_at' => $this->calendar->addWorkingMinutes($start, $budget),
            'tag' => MemoTag::Green,
        ]);
        $this->refreshMemo($memo);
        app(MemoNotifier::class)->clockStarted($memo, $clock);

        return $clock;
    }

    /**
     * A clock that must finish by a set time, such as a minute whose due date
     * was clamped to the minuting office's own deadline (BR-12).
     */
    public function startUntil(
        Memo $memo,
        MemoClockKind $kind,
        CarbonInterface $due,
        ?Position $position = null,
        ?MemoParty $party = null,
        ?int $userId = null,
        ?int $taskId = null,
    ): MemoClock {
        $start = CarbonImmutable::now();
        $due = CarbonImmutable::instance($due);
        $budget = max(1, $this->calendar->workingMinutesBetween($start, $due));

        $clock = MemoClock::query()->create([
            'memo_id' => $memo->id,
            'party_id' => $party?->id,
            'kind' => $kind,
            'position_id' => $position?->id ?? $party?->position_id,
            'user_id' => $userId ?? $party?->user_id,
            'task_id' => $taskId,
            'started_at' => $start,
            'budget_minutes' => $budget,
            'due_at' => $due->greaterThan($start) ? $due : $this->calendar->addWorkingMinutes($start, $budget),
            'tag' => MemoTag::Green,
        ]);
        $this->refreshMemo($memo);
        app(MemoNotifier::class)->clockStarted($memo, $clock);

        return $clock;
    }

    /**
     * Pause a clock while its office waits on someone else: a query it asked,
     * or external input it is waiting for (bring-up). Paused time is not
     * counted, and the due date moves on by the same working time.
     */
    public function pause(MemoClock $clock, string $reason, ?MemoMessage $message = null, ?MemoBringUp $bringUp = null): bool
    {
        if ($clock->completed_at !== null || $clock->paused_at !== null) {
            return false;
        }

        $clock->forceFill(['paused_at' => now(), 'pause_reason' => $reason])->save();
        MemoClockPause::query()->create([
            'clock_id' => $clock->id,
            'paused_at' => now(),
            'reason' => $reason,
            'message_id' => $message?->id,
            'bring_up_id' => $bringUp?->id,
        ]);

        return true;
    }

    /** Resume a paused clock, adding the paused working time to its budget. */
    public function resume(MemoClock $clock): bool
    {
        if ($clock->paused_at === null) {
            return false;
        }

        $now = CarbonImmutable::now();
        $paused = $this->calendar->workingMinutesBetween(CarbonImmutable::instance($clock->paused_at), $now);
        $total = (int) $clock->paused_minutes + $paused;
        $clock->forceFill([
            'paused_at' => null,
            'pause_reason' => null,
            'paused_minutes' => $total,
            'due_at' => $this->calendar->addWorkingMinutes(CarbonImmutable::instance($clock->started_at), (int) $clock->budget_minutes + $total),
        ])->save();
        MemoClockPause::query()->where('clock_id', $clock->id)->whereNull('resumed_at')->update(['resumed_at' => $now, 'updated_at' => $now]);
        $this->refreshMemo($clock->memo);

        return true;
    }

    /**
     * Resume every clock paused by a trigger (a query message or a bring-up).
     *
     * @return list<MemoClock> the clocks resumed
     */
    public function resumePausedBy(?MemoMessage $message = null, ?MemoBringUp $bringUp = null): array
    {
        $ids = MemoClockPause::query()->whereNull('resumed_at')
            ->when($message !== null, fn ($query) => $query->where('message_id', $message->id))
            ->when($bringUp !== null, fn ($query) => $query->where('bring_up_id', $bringUp->id))
            ->pluck('clock_id');

        $resumed = [];
        foreach (MemoClock::query()->whereKey($ids)->with('memo')->get() as $clock) {
            if ($this->resume($clock)) {
                $resumed[] = $clock;
            }
        }

        return $resumed;
    }

    /**
     * Open clocks the actor is answerable for on this memo: those of offices
     * they hold or addressed to them by name.
     *
     * @param  list<int>  $positionIds
     * @return Collection<int, MemoClock>
     */
    public function openFor(Memo $memo, array $positionIds, ?int $userId = null): Collection
    {
        return MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')
            ->where(fn ($query) => $query->whereIn('position_id', $positionIds === [] ? [0] : $positionIds)
                ->when($userId !== null, fn ($named) => $named->orWhere('user_id', $userId)))
            ->orderBy('due_at')
            ->get();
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
