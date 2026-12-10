<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The work behind `ememo:daily` (plan §4), at 06:30 Kampala time:
 *  - coverage gaps (FR-7.4): the supervisor of an office that memos are
 *    waiting on, with nobody holding it, is told once a day (counts only);
 *  - circular acknowledgements (FR-6.4): offices that still owe one, a
 *    working day or more after dispatch, are reminded once a day;
 *  - the daily digest (FR-10.5): one email listing the memo alerts held
 *    back for people who chose it. Subjects, senders and priorities only.
 */
class MemoDailyService
{
    public function __construct(
        private CoverageGapDetector $gaps,
        private MemoNotifier $notifier,
        private NotificationService $notifications,
        private EmailNotificationService $email,
        private WorkingCalendar $calendar,
    ) {}

    /** @return array{gaps: int, acknowledgements: int, digests: int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return [
            'gaps' => $this->coverageGaps($now),
            'acknowledgements' => $this->acknowledgements($now),
            'digests' => $this->digests($now),
        ];
    }

    public function coverageGaps(CarbonImmutable $now): int
    {
        $sent = 0;
        foreach ($this->gaps->gaps() as $gap) {
            if ($gap['supervisor_position_id'] === null) {
                continue;
            }
            $key = "ememo:gap:{$gap['position_id']}:{$now->toDateString()}";
            $told = Notification::query()->where('event_key', $key)->pluck('user_id')->all();
            foreach ($this->notifier->holdersOf([$gap['supervisor_position_id']])->whereNotIn('id', $told) as $user) {
                $done = $this->notifications->notify(
                    $user,
                    MemoNotifier::TYPE_PREFIX.'coverage_gap',
                    mb_substr("Coverage gap: {$gap['office']} has {$gap['open']} open memo".($gap['open'] === 1 ? '' : 's').' and no holder', 0, 250),
                    'Appoint an acting officer so the memos keep moving.',
                    eventKey: $key,
                    preferenceCategory: 'memo_updates',
                    actionUrl: route('ememo.acting.index'),
                );
                $sent += $done === null ? 0 : 1;
            }
        }

        return $sent;
    }

    public function acknowledgements(CarbonImmutable $now): int
    {
        $sent = 0;
        $memos = Memo::query()
            ->whereNotNull('dispatched_at')
            ->whereNotIn('status', [...MemoStatus::closedValues(), MemoStatus::Recalled->value])
            ->where(fn (Builder $kind) => $kind->where('type', MemoType::Circular->value)->orWhere('require_acknowledgement', true))
            ->where('dispatched_at', '>=', $now->subDays(60))
            ->get();

        foreach ($memos as $memo) {
            if ($this->calendar->workingMinutesBetween(CarbonImmutable::instance($memo->dispatched_at), $now) < $this->calendar->minutesPerDay()) {
                continue;
            }
            $sent += $this->notifier->acknowledgementDue($memo, $this->pendingOffices($memo), $now->toDateString());
        }

        return $sent;
    }

    /**
     * Offices addressed or copied that have not acknowledged.
     *
     * @return list<int>
     */
    public function pendingOffices(Memo $memo): array
    {
        return $memo->parties()
            ->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Cc->value])
            ->where('state', '!=', MemoPartyState::Skipped->value)
            ->whereNull('acknowledged_at')
            ->pluck('position_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function digests(CarbonImmutable $now): int
    {
        $sent = 0;
        $users = User::query()->where('active', true)->where('locked', false)
            ->whereIn('id', NotificationPreference::query()->where('memo_digest', true)->where('email_enabled', true)->select('user_id'))
            ->get();

        foreach ($users as $user) {
            $items = $this->notifier->digestFor($user);
            if ($items->isEmpty()) {
                continue;
            }
            $lines = $items->map(fn ($item) => $item->sensitive
                ? '• A secure e-Memo notification (sign in to view)'
                : '• '.$item->message.($item->detail ? " ({$item->detail})" : ''))->take(50)->implode("\n");
            $count = $items->count();
            $heading = "Your e-Memo digest: {$count} update".($count === 1 ? '' : 's');
            if ($this->email->sendSummary($user, $heading, $lines, route('ememo.dashboard'), 'Open e-Memo')) {
                $sent++;
            }
        }

        return $sent;
    }
}
