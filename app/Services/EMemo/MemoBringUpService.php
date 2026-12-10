<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoBringUp;
use App\Models\Position;
use App\Models\User;
use App\Services\ImpersonationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bring-up (FR-5.5). A person sets aside a memo until a date. On that date it
 * returns to their Needs my action folder. "Awaiting external input" also
 * pauses their clock on the memo until the date, or until they cancel.
 */
class MemoBringUpService
{
    public const REASONS = ['follow_up' => 'Follow up', 'external_input' => 'Awaiting external input'];

    public function __construct(
        private ImpersonationService $support,
        private MemoParticipation $participation,
        private MemoClockService $clocks,
        private MemoHistory $history,
    ) {}

    /** @param array{bring_up_on: string, reason: string, note?: ?string} $data */
    public function set(Memo $memo, MemoActor $actor, array $data): MemoBringUp
    {
        return DB::transaction(function () use ($memo, $actor, $data) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $on = CarbonImmutable::parse($data['bring_up_on'], config('ememo.timezone'))->startOfDay();
            if (! $on->greaterThan(CarbonImmutable::now(config('ememo.timezone'))->startOfDay())) {
                throw ValidationException::withMessages(['bring_up_on' => 'Choose a date after today.']);
            }
            if (! array_key_exists($data['reason'], self::REASONS)) {
                throw ValidationException::withMessages(['reason' => 'Choose a reason.']);
            }

            // One bring-up per person per memo: setting a new one replaces the old.
            foreach ($this->active($memo, $actor->user)->get() as $previous) {
                $this->cancelRow($memo, $actor, $previous, record: false);
            }

            $seat = $this->participation->seats($memo, $actor)->first();
            $pauses = $data['reason'] === 'external_input';
            $bringUp = MemoBringUp::query()->create([
                'memo_id' => $memo->id,
                'user_id' => $actor->user->id,
                'position_id' => $seat['position_id'] ?? null,
                'bring_up_on' => $on->toDateString(),
                'reason' => $data['reason'],
                'pauses_clock' => $pauses,
                'note' => isset($data['note']) ? mb_substr(trim((string) $data['note']), 0, 500) : null,
            ]);

            $paused = [];
            if ($pauses) {
                foreach ($this->clocks->openFor($memo, $actor->positionIds(), $actor->user->id) as $clock) {
                    if ($clock->kind !== MemoClockKind::Queried && $this->clocks->pause($clock, 'bring_up', bringUp: $bringUp)) {
                        $paused[] = $clock;
                    }
                }
                if ($paused !== []) {
                    $bringUp->forceFill(['clock_id' => $paused[0]->id])->save();
                    $this->clocks->refreshMemo($memo);
                }
            }

            $position = isset($seat['position_id']) ? Position::query()->find($seat['position_id']) : null;
            $this->history->record($memo, MemoEventType::BringUpSet, $actor->user, array_filter([
                'note' => self::REASONS[$bringUp->reason].' until '.$on->format('j M Y'),
                'reason' => $paused !== [] ? 'Clock paused while awaiting external input' : null,
            ]), $position);

            return $bringUp;
        });
    }

    public function cancel(Memo $memo, MemoActor $actor): void
    {
        DB::transaction(function () use ($memo, $actor) {
            foreach ($this->active($memo, $actor->user)->lockForUpdate()->get() as $bringUp) {
                $this->cancelRow($memo, $actor, $bringUp, record: true);
            }
        });
    }

    /** Fire every due bring-up: on the date, the memo comes back and a paused clock resumes. */
    public function fireDue(?User $user = null): int
    {
        // Looking through Login As changes nothing; the schedule fires it for the officer.
        if ($user !== null && $this->support->active()) {
            return 0;
        }
        $today = CarbonImmutable::now(config('ememo.timezone'))->toDateString();
        $due = MemoBringUp::query()->whereNull('fired_at')->whereNull('cancelled_at')
            ->whereDate('bring_up_on', '<=', $today)
            ->when($user !== null, fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('id')->pluck('id');

        $fired = 0;
        foreach ($due as $id) {
            $fired += DB::transaction(function () use ($id) {
                $bringUp = MemoBringUp::query()->lockForUpdate()->with(['memo', 'user'])->find($id);
                if ($bringUp === null || $bringUp->fired_at !== null || $bringUp->cancelled_at !== null) {
                    return 0;
                }
                $bringUp->forceFill(['fired_at' => now()])->save();
                app(MemoNotifier::class)->bringUpDue($bringUp->memo, (int) $bringUp->user_id, $bringUp->id);
                $resumed = $bringUp->pauses_clock ? $this->clocks->resumePausedBy(bringUp: $bringUp) : [];
                $this->history->record($bringUp->memo, MemoEventType::BringUpFired, $bringUp->user, array_filter([
                    'note' => self::REASONS[$bringUp->reason] ?? null,
                    'reason' => $resumed !== [] ? 'Clock resumed' : null,
                ]));

                return 1;
            });
        }

        return $fired;
    }

    /** @return Builder<MemoBringUp> */
    public function active(Memo $memo, User $user)
    {
        return MemoBringUp::query()->where('memo_id', $memo->id)->where('user_id', $user->id)
            ->whereNull('fired_at')->whereNull('cancelled_at');
    }

    private function cancelRow(Memo $memo, MemoActor $actor, MemoBringUp $bringUp, bool $record): void
    {
        $bringUp->forceFill(['cancelled_at' => now()])->save();
        $resumed = $bringUp->pauses_clock ? $this->clocks->resumePausedBy(bringUp: $bringUp) : [];
        if ($record) {
            $this->history->record($memo, MemoEventType::BringUpCancelled, $actor->user, array_filter([
                'note' => 'Bring-up for '.$bringUp->bring_up_on->format('j M Y').' cancelled',
                'reason' => $resumed !== [] ? 'Clock resumed' : null,
            ]));
        }
    }
}
