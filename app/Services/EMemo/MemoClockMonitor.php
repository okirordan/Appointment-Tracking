<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoTag;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\Position;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The work behind `ememo:tick` (plan §4, E9):
 *  - recolour open, unpaused clocks: green, orange from the threshold, red once overdue;
 *  - on a colour change, write a history entry and alert whoever holds the clock;
 *  - on red, escalate once to the holder's supervisor (BR-14), and once more
 *    after a further working day when second-level escalation is on;
 *  - while red, remind on the priority's cadence.
 * Each step is stamped on the clock, so running the tick twice never repeats it.
 */
class MemoClockMonitor
{
    public function __construct(
        private WorkingCalendar $calendar,
        private EMemoSettings $settings,
        private MemoClockService $clocks,
        private MemoHistory $history,
        private MemoNotifier $notifier,
        private MemoReportingLine $line,
        private MemoOfficeDirectory $offices,
    ) {}

    /** @return array{recoloured: int, escalated: int, reminded: int} */
    public function tick(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $totals = ['recoloured' => 0, 'escalated' => 0, 'reminded' => 0];

        MemoClock::query()->whereNull('completed_at')->whereNull('paused_at')
            ->orderBy('due_at')
            ->chunkById(200, function ($clocks) use ($now, &$totals) {
                foreach ($clocks as $clock) {
                    $done = DB::transaction(fn () => $this->check($clock->id, $now));
                    foreach ($done as $key => $count) {
                        $totals[$key] += $count;
                    }
                }
            });

        return $totals;
    }

    /** The colour a clock should show now. */
    public function tagFor(MemoClock $clock, CarbonImmutable $now): MemoTag
    {
        $due = CarbonImmutable::instance($clock->due_at);
        if ($now->greaterThanOrEqualTo($due)) {
            return MemoTag::Red;
        }
        $remaining = $this->calendar->workingMinutesBetween($now, $due);
        $budget = max(1, (int) $clock->budget_minutes);
        $usedPercent = 100 - ($remaining / $budget * 100);

        return $usedPercent >= $this->settings->orangeThresholdPercent() ? MemoTag::Orange : MemoTag::Green;
    }

    /** @return array{recoloured: int, escalated: int, reminded: int} */
    private function check(int $clockId, CarbonImmutable $now): array
    {
        $done = ['recoloured' => 0, 'escalated' => 0, 'reminded' => 0];
        $clock = MemoClock::query()->lockForUpdate()->find($clockId);
        if ($clock === null || $clock->completed_at !== null || $clock->paused_at !== null) {
            return $done;
        }
        $memo = Memo::query()->find($clock->memo_id);
        if ($memo === null) {
            return $done;
        }
        $position = $clock->position_id === null ? null : Position::query()->find($clock->position_id);
        $office = $position === null ? 'the gateway' : $this->offices->label($position);

        $tag = $this->tagFor($clock, $now);
        $was = $clock->tag;
        // Clocks only get worse; a due date moved by a pause is handled by the pause itself.
        if ($tag !== $was && MemoTag::worst([$tag, $was]) === $tag) {
            $clock->forceFill([
                'tag' => $tag,
                'orange_at' => $tag === MemoTag::Orange ? $now : $clock->orange_at,
                'red_at' => $tag === MemoTag::Red ? $now : $clock->red_at,
            ])->save();
            $this->history->record($memo, MemoEventType::TagChanged, null, ['from' => $was->value, 'to' => $tag->value, 'office' => $office], $position);
            $this->notifier->tagChanged($memo, $clock, $tag->value);
            $this->clocks->refreshMemo($memo);
            $done['recoloured']++;
        }

        // A clarification has its own reminders, and never goes to a supervisor who may be further along the chain.
        if ($clock->tag !== MemoTag::Red || $clock->kind === MemoClockKind::Clarification) {
            return $done;
        }

        // BR-14: escalate once, to the supervisor of the office holding the clock.
        if ($clock->escalated_at === null && $position !== null) {
            $supervisor = $this->line->supervisorOf($position);
            $clock->forceFill(['escalated_at' => $now, 'escalated_to_position_id' => $supervisor?->id])->save();
            if ($supervisor !== null) {
                $this->history->record($memo, MemoEventType::Escalated, null, ['office' => $office, 'to' => $this->offices->label($supervisor), 'level' => 1], $supervisor);
                $this->notifier->escalated($memo, $clock, $supervisor->id, $office);
                $done['escalated']++;
            }
        } elseif ($clock->escalated_at !== null && $clock->second_escalated_at === null && $clock->escalated_to_position_id !== null
            && $this->settings->secondLevelEscalation()
            && $this->calendar->workingMinutesBetween(CarbonImmutable::instance($clock->escalated_at), $now) >= $this->calendar->minutesPerDay()) {
            $first = Position::query()->find($clock->escalated_to_position_id);
            $next = $first === null ? null : $this->line->supervisorOf($first);
            $clock->forceFill(['second_escalated_at' => $now])->save();
            if ($next !== null) {
                $this->history->record($memo, MemoEventType::Escalated, null, ['office' => $office, 'to' => $this->offices->label($next), 'level' => 2], $next);
                $this->notifier->escalated($memo, $clock, $next->id, $office);
                $done['escalated']++;
            }
        }

        // Reminders while red, on the priority's cadence.
        $last = CarbonImmutable::instance($clock->last_reminded_at ?? $clock->red_at ?? $now);
        $every = max(15, $this->settings->redReminderMinutes($memo->priority));
        if ($this->calendar->workingMinutesBetween($last, $now) >= $every) {
            $clock->forceFill(['last_reminded_at' => $now])->save();
            $this->notifier->reminded($memo, $clock, $now->format('YmdHi'));
            $done['reminded']++;
        }

        return $done;
    }
}
