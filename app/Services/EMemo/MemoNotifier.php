<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClarification;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoGateway;
use App\Models\EMemo\MemoParty;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\SecretaryOfficeAttachment;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\DelegatedRecordingService;
use App\Services\NotificationService;
use App\Services\PositionDirectory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Memo alerts (FR-10.5, plan §6 "Notifications"). Every alert goes through
 * NotificationService, which drops anyone who cannot open the memo, so a
 * confidential memo never reaches the gateway, Cc offices or admins.
 *
 * Emails carry the subject, the sender, the priority and a link, never
 * the body or attachments. For a confidential memo the email says only
 * that a secure notification is waiting.
 *
 * Alerts are sent after the surrounding transaction commits, so a rolled
 * back action never notifies anyone. People who chose the daily digest get
 * routine alerts in the app and in the morning email; urgent and very
 * urgent memos, overdue alerts and escalations are always emailed at once.
 */
class MemoNotifier
{
    public const TYPE_PREFIX = 'memo_';

    private const CLOCK_HEADLINES = [
        'review' => 'Draft memo to review and sign',
        'thru' => 'Memo for your endorsement',
        'gateway' => 'Memo at the gateway',
        'holder' => 'New memo',
        'assignee' => 'Memo minuted to you',
        'queried' => 'Query awaiting your response',
        'adviser' => 'Advice sought on a memo',
    ];

    public function __construct(
        private NotificationService $notifications,
        private DelegatedRecordingService $delegation,
    ) {}

    /** Someone now has to act on the memo: tell the office (or the named officer) that holds the new clock. */
    public function clockStarted(Memo $memo, MemoClock $clock): void
    {
        // Says who asked, so it has its own alert (clarificationRequested).
        if ($clock->kind === MemoClockKind::Clarification) {
            return;
        }
        $users = match (true) {
            $clock->user_id !== null => User::query()->whereKey($clock->user_id)->get(),
            $clock->kind === MemoClockKind::Gateway => $this->gatewayStaff((int) $clock->organizational_unit_id),
            default => $this->holdersOf([(int) $clock->position_id]),
        };
        $kind = $clock->kind instanceof MemoClockKind ? $clock->kind->value : (string) $clock->kind;
        $this->send($memo, $users, 'received', self::CLOCK_HEADLINES[$kind] ?? 'Memo for your action', "clock:{$clock->id}");
    }

    /** Alerts that do not start a clock, read from the history entry just written. */
    public function onEvent(Memo $memo, MemoEventType $event, ?int $positionId = null): void
    {
        match ($event) {
            MemoEventType::Dispatched => $this->dispatched($memo),
            // Returned to an earlier officer in the chain: their new clock already tells them.
            MemoEventType::Returned => $memo->status === MemoStatus::Returned
                ? $this->send($memo, $this->originPeople($memo), 'returned', 'Memo returned to you', null)
                : null,
            MemoEventType::ReturnedToDrafter => $this->send($memo, $this->drafter($memo), 'returned', 'Draft returned to you', null),
            MemoEventType::ThruSkipped => $this->send($memo, $this->holdersOf([(int) $positionId]), 'skipped', 'Your office was removed from a memo’s route', null),
            default => null,
        };
    }

    /** A decision that does not end the memo (deferred, or the Minister's, which the Office of the PS then closes). */
    public function decisionRecorded(Memo $memo): void
    {
        $this->send($memo, $this->originPeople($memo), 'decision', 'Decision recorded on your memo', null);
    }

    /**
     * The final recipient closed the memo: it is back with the originator,
     * and every Thru officer it passed through gets the outcome to read.
     */
    public function closed(Memo $memo, MemoParty $closer): void
    {
        $decision = $memo->decisions()->latest('id')->first()?->outcome->label();
        $outcome = $decision === null || $memo->confidential ? '' : " Decision: {$decision}.";
        $originators = $this->originPeople($memo);
        $this->send($memo, $originators, 'closed', 'Your memo', null,
            message: $this->sentence($memo, 'Your memo ', " has been closed by {$closer->label_snapshot}.{$outcome}"));

        $thru = $memo->parties()->where('role', MemoPartyRole::Thru->value)->whereNotNull('reached_at')
            ->where('state', '!=', MemoPartyState::Skipped->value)->pluck('position_id')->diff([$closer->position_id])->all();
        $this->send($memo, $this->holdersOf($thru)->whereNotIn('id', $originators->pluck('id')), 'outcome', 'For information', null,
            message: $this->sentence($memo, 'For information: memo ', " has been closed by {$closer->label_snapshot}.{$outcome}"));
    }

    public function clarificationRequested(Memo $memo, MemoClarification $clarification): void
    {
        $this->send($memo, $this->clarifiers($memo, $clarification), 'clarification', 'Clarification requested', "clarification:{$clarification->id}",
            message: $this->sentence($memo, "{$clarification->asker_label} asks you for clarification on memo ", '.'));
    }

    public function clarificationGiven(Memo $memo, MemoClarification $clarification): void
    {
        $askers = $this->holdersOf([(int) $clarification->asker_position_id]);
        $this->send($memo, $askers, 'response', 'Clarification given', "clarification:{$clarification->id}:given",
            message: $this->sentence($memo, "{$clarification->asked_label} replied to your request for clarification. Memo ", ' is back with you.'));
    }

    public function clarificationReminder(Memo $memo, MemoClarification $clarification): void
    {
        $this->send($memo, $this->clarifiers($memo, $clarification), 'reminder', 'Reminder', "clarification:{$clarification->id}:remind:{$clarification->reminders}", urgent: true,
            message: $this->sentence($memo, "Reminder: {$clarification->asker_label} is waiting for your clarification on memo ", '.'));
    }

    /** @return Collection<int, User> */
    private function clarifiers(Memo $memo, MemoClarification $clarification): Collection
    {
        return $clarification->asked_originator ? $this->originPeople($memo) : $this->holdersOf([(int) $clarification->asked_position_id]);
    }

    /** "… MoES/LEIT/MEMO/2026/0004 – Subject …": a long subject is shortened, never the rest. Confidential subjects are left out. */
    private function sentence(Memo $memo, string $before, string $after): string
    {
        $head = $before.($memo->confidential ? "{$memo->reference} (confidential)" : "{$memo->reference} – ");
        if ($memo->confidential) {
            return mb_substr($head.$after, 0, 250);
        }

        return $head.mb_strimwidth((string) $memo->subject, 0, max(20, 250 - mb_strlen($head.$after)), '…').$after;
    }

    /** The asker learns their query was answered; their paused clock has resumed. */
    public function queryAnswered(Memo $memo, ?int $askerUserId, ?int $askerPositionId): void
    {
        $users = $askerUserId !== null ? User::query()->whereKey($askerUserId)->get() : $this->holdersOf([(int) $askerPositionId]);
        $this->send($memo, $users, 'response', 'Your query was answered', null);
    }

    /** Clock colour changes from ememo:tick: due soon (orange) and overdue (red). */
    public function tagChanged(Memo $memo, MemoClock $clock, string $tag): void
    {
        $headline = $tag === 'red' ? 'Memo overdue' : 'Memo due soon';
        $this->send($memo, $this->clockPeople($clock), $tag === 'red' ? 'overdue' : 'due_soon', $headline, "clock:{$clock->id}:{$tag}", urgent: $tag === 'red');
    }

    public function reminded(Memo $memo, MemoClock $clock, string $stamp): void
    {
        $this->send($memo, $this->clockPeople($clock), 'reminder', 'Reminder: memo still overdue', "clock:{$clock->id}:remind:{$stamp}", urgent: true);
    }

    /** BR-14: a red clock is escalated once to the holder's supervisor. */
    public function escalated(Memo $memo, MemoClock $clock, int $toPositionId, string $office): void
    {
        $this->send($memo, $this->holdersOf([$toPositionId]), 'escalation', "Overdue at {$office}: escalated to you", "clock:{$clock->id}:escalated:{$toPositionId}", urgent: true);
    }

    public function bringUpDue(Memo $memo, int $userId, int $bringUpId): void
    {
        $this->send($memo, User::query()->whereKey($userId)->get(), 'bring_up', 'Bring-up due today', "bring-up:{$bringUpId}");
    }

    /**
     * Remind offices that still owe an acknowledgement (FR-6.4).
     *
     * @param  list<int>  $positionIds
     */
    public function acknowledgementDue(Memo $memo, array $positionIds, string $stamp): int
    {
        return $this->send($memo, $this->holdersOf($positionIds), 'acknowledge', 'Please acknowledge this circular', "ack:{$stamp}");
    }

    /**
     * Current holders of these offices, acting holders included, who can sign in.
     *
     * @param  list<int>  $positionIds
     * @return Collection<int, User>
     */
    public function holdersOf(array $positionIds): Collection
    {
        $positionIds = app(PositionDirectory::class)->surviving(array_values(array_filter($positionIds)));
        if ($positionIds === []) {
            return collect();
        }

        return User::query()->where('active', true)->where('locked', false)
            ->whereIn('id', UserPosition::query()->current()->whereIn('position_id', $positionIds)->select('user_id'))
            ->get();
    }

    /** @return Collection<int, User> */
    public function gatewayStaff(int $unitId): Collection
    {
        if ($unitId === 0 || ! MemoGateway::query()->where('active', true)->where('gateway_unit_id', $unitId)->exists()) {
            return collect();
        }

        return User::query()->where('active', true)->where('locked', false)->where('role', Role::Secretary->value)
            ->whereIn('id', SecretaryOfficeAttachment::query()->current()->where('organizational_unit_id', $unitId)->select('secretary_user_id'))
            ->get();
    }

    private function dispatched(Memo $memo): void
    {
        $parties = $memo->parties()->whereIn('role', [MemoPartyRole::Cc->value, MemoPartyRole::To->value])
            ->where('state', '!=', MemoPartyState::Skipped->value)->get(['id', 'role', 'position_id']);
        $withClock = MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')->pluck('position_id')->filter()->all();

        $cc = $parties->where('role', MemoPartyRole::Cc)->pluck('position_id')->all();
        $this->send($memo, $this->holdersOf($cc), 'copied', 'Memo copied to you', 'copied');

        // Information circulars start no clock; their addressees are asked to acknowledge.
        if ($memo->require_acknowledgement || $memo->type?->value === 'circular') {
            $toAcknowledge = $parties->where('role', MemoPartyRole::To)->pluck('position_id')->diff($withClock)->values()->all();
            $this->send($memo, $this->holdersOf($toAcknowledge), 'acknowledge', 'Circular to acknowledge', 'acknowledge');
        }
    }

    /** @return Collection<int, User> */
    private function originPeople(Memo $memo): Collection
    {
        return $this->holdersOf([(int) $memo->origin_position_id])->merge($this->drafter($memo))->unique('id')->values();
    }

    /** @return Collection<int, User> */
    private function drafter(Memo $memo): Collection
    {
        // The writer and, when a delegate wrote it, the principal it is from.
        return User::query()->whereKey(array_filter([$memo->created_by_user_id, $memo->created_on_behalf_of_user_id]))->get();
    }

    /** @return Collection<int, User> */
    private function clockPeople(MemoClock $clock): Collection
    {
        return match (true) {
            $clock->user_id !== null => User::query()->whereKey($clock->user_id)->get(),
            $clock->kind === MemoClockKind::Gateway => $this->gatewayStaff((int) $clock->organizational_unit_id),
            default => $this->holdersOf([(int) $clock->position_id]),
        };
    }

    /**
     * @param  Collection<int, User>  $users
     * @return int how many were queued (sending happens after commit)
     */
    private function send(Memo $memo, Collection $users, string $type, string $headline, ?string $key, bool $urgent = false, ?string $message = null): int
    {
        $request = request();
        $actorIds = array_filter([
            $request?->user()?->id,
            $request?->hasSession() ? $this->delegation->delegate($request)?->id : null,
        ]);
        $users = $users->reject(fn (User $user) => in_array($user->id, $actorIds, true))->unique('id')->values();
        if ($key !== null && $users->isNotEmpty()) {
            // An alert with a key is sent once per person.
            $already = Notification::query()->whereIn('user_id', $users->pluck('id'))->where('event_key', "memo:{$memo->id}:{$key}")->pluck('user_id')->all();
            $users = $users->reject(fn (User $user) => in_array($user->id, $already, true))->values();
        }
        if ($users->isEmpty()) {
            return 0;
        }

        $urgent = $urgent || in_array($memo->priority, [MemoPriority::Urgent, MemoPriority::VeryUrgent], true);
        $subject = $memo->confidential ? 'a confidential memo' : $memo->subject;
        $message = mb_substr($message ?? "{$headline}: {$subject}", 0, 250);
        $detail = implode(' · ', array_filter([
            $memo->reference,
            $memo->origin_label ? "From {$memo->origin_label}" : null,
            $memo->priority?->label(),
        ]));

        DB::afterCommit(function () use ($memo, $users, $type, $message, $detail, $key, $urgent) {
            foreach ($users as $user) {
                $digest = ! $urgent && (bool) NotificationPreference::query()->where('user_id', $user->id)->value('memo_digest');
                $this->notifications->notify(
                    $user,
                    self::TYPE_PREFIX.$type,
                    $message,
                    $detail,
                    eventKey: $key === null ? null : "memo:{$memo->id}:{$key}",
                    preferenceCategory: 'memo_updates',
                    sensitive: (bool) $memo->confidential,
                    memo: $memo,
                    email: ! $digest,
                );
            }
        });

        return $users->count();
    }

    /**
     * Memo alerts from the last day that were held back for the digest.
     *
     * @return Collection<int, Notification>
     */
    public function digestFor(User $user): Collection
    {
        return Notification::query()->where('user_id', $user->id)
            ->where('category', 'memo_updates')
            ->where('created_at', '>=', now()->subDay())
            ->whereDoesntHave('deliveries', fn ($delivery) => $delivery->where('channel', 'email'))
            ->orderBy('created_at')
            ->get(['id', 'message', 'detail', 'sensitive', 'created_at']);
    }
}
