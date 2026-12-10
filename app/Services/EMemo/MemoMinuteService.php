<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoMinute;
use App\Models\EMemo\MemoMinutePhrase;
use App\Models\EMemo\MemoMinuteTarget;
use App\Models\EMemo\MemoParty;
use App\Models\Position;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Minutes (FR-5.1). The holder minutes the memo to offices or named officers
 * with an instruction. For action or comment, each gets a clock whose due
 * date is the one asked for, but never later than the holder's own deadline
 * (BR-12): a minute inherits the remaining time unless asked to be quicker.
 */
class MemoMinuteService
{
    /** Minute action types. Approval stays with the addressee, so it is not offered. */
    public const ACTIONS = [MemoAction::ForAction, MemoAction::ForInformation, MemoAction::ForComment];

    public function __construct(
        private MemoParticipation $participation,
        private MemoClockService $clocks,
        private MemoHistory $history,
        private MemoOfficeDirectory $offices,
        private MemoTaskLinkService $taskLinks,
        private WorkingCalendar $calendar,
        private EMemoSettings $settings,
        private MemoSpecimenService $specimens,
    ) {}

    /**
     * The minute's due date under BR-12.
     *
     * @return array{due: CarbonImmutable, ceiling: ?CarbonImmutable, requested: ?CarbonImmutable, clamped: bool}
     */
    public function dueFor(Memo $memo, MemoActor $actor, ?string $requestedDate): array
    {
        $seat = $this->minutingSeat($memo, $actor);
        $ceiling = $seat === null ? null : $this->clocks
            ->openFor($memo, $seat['position_id'] !== null ? [$seat['position_id']] : [], $seat['position_id'] === null ? $actor->user->id : null)
            ->reject(fn (MemoClock $clock) => $clock->kind === MemoClockKind::Queried)
            ->min('due_at');
        $ceiling = $ceiling === null ? null : CarbonImmutable::instance($ceiling);

        $requested = null;
        if ($requestedDate !== null && $requestedDate !== '') {
            [, $end] = $this->settings->officeHours();
            $requested = CarbonImmutable::parse($requestedDate, config('ememo.timezone'))->startOfDay()->addMinutes($end)->setTimezone(config('app.timezone'));
        }

        $due = match (true) {
            $requested !== null && $ceiling !== null => $requested->min($ceiling),
            $requested !== null => $requested,
            $ceiling !== null => $ceiling,
            default => $this->calendar->addWorkingMinutes(CarbonImmutable::now(), $this->settings->tatDays($memo->priority) * $this->calendar->minutesPerDay()),
        };

        return ['due' => $due, 'ceiling' => $ceiling, 'requested' => $requested, 'clamped' => $requested !== null && $ceiling !== null && $requested->greaterThan($ceiling)];
    }

    /**
     * @param  array{targets: list<array{type: string, id: int}>, body: string, action_type: string, phrase_id?: ?int, due_on?: ?string, create_task?: bool}  $data
     */
    public function minute(Memo $memo, MemoActor $actor, array $data): MemoMinute
    {
        $this->specimens->assertMaySign($actor->realUser());

        return DB::transaction(function () use ($memo, $actor, $data) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $seat = $this->minutingSeat($memo, $actor);
            if ($seat === null) {
                throw ValidationException::withMessages(['targets' => 'Only the office holding the memo, or an officer it was minuted to, can minute it.']);
            }

            $action = MemoAction::from($data['action_type']);
            if (! in_array($action, self::ACTIONS, true)) {
                throw ValidationException::withMessages(['action_type' => 'Choose for action, for information or for comment.']);
            }
            $targets = $this->targets($data['targets'] ?? [], $seat, $actor);
            $clocked = $action !== MemoAction::ForInformation;
            $due = $clocked ? $this->dueFor($memo, $actor, $data['due_on'] ?? null) : null;
            $phrase = ! empty($data['phrase_id']) ? MemoMinutePhrase::query()->where('active', true)->find($data['phrase_id']) : null;
            $labels = array_column($targets, 'label');
            $position = $seat['position_id'] !== null ? Position::query()->find($seat['position_id']) : null;
            $actingIn = $position !== null && $actor->isActingIn($position->id) ? $position : null;

            $message = MemoMessage::query()->create([
                'memo_id' => $memo->id,
                'kind' => MemoMessageKind::Minute,
                'audience' => 'all',
                'author_user_id' => $actor->realUser()->id,
                'author_name_snapshot' => $actor->realUser()->full_name,
                'on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
                'author_position_id' => $seat['position_id'],
                'author_label_snapshot' => $seat['label'],
                'acting_label' => $actingIn !== null ? "Acting {$seat['label']}" : null,
                'body' => trim($data['body']),
                'created_at' => now(),
            ]);
            $minute = MemoMinute::query()->create([
                'message_id' => $message->id,
                'memo_id' => $memo->id,
                'phrase_id' => $phrase?->id,
                'action_type' => $action->value,
                'requested_due_at' => $due['requested'] ?? null,
                'due_at' => $due['due'] ?? null,
                'create_task' => $clocked && ! empty($data['create_task']),
                'created_at' => now(),
            ]);

            $sequence = (int) $memo->parties()->where('role', MemoPartyRole::Minutee->value)->max('sequence');
            $rows = [];
            foreach ($targets as $target) {
                $party = MemoParty::query()->firstOrNew([
                    'memo_id' => $memo->id,
                    'role' => MemoPartyRole::Minutee->value,
                    'position_id' => $target['position']?->id,
                    'user_id' => $target['user']?->id,
                ]);
                if (! $party->exists) {
                    $party->sequence = ++$sequence;
                    $party->label_snapshot = $target['label'];
                    $party->unit_snapshot = $target['position']?->organizationalUnit?->name;
                }
                $party->state = MemoPartyState::Current;
                $party->save();

                $clock = $clocked ? $this->clocks->startUntil($memo, MemoClockKind::Assignee, $due['due'], party: $party) : null;
                $rows[] = MemoMinuteTarget::query()->create([
                    'minute_id' => $minute->id,
                    'position_id' => $target['position']?->id,
                    'user_id' => $target['user']?->id,
                    'clock_id' => $clock?->id,
                ]);
            }

            if ($memo->status === MemoStatus::WithHolder) {
                $memo->forceFill(['status' => MemoStatus::Minuted])->save();
            }
            $this->history->record($memo, MemoEventType::Minuted, $actor->user, array_filter([
                'to' => implode('; ', $labels),
                'note' => $action->label().($due !== null ? ', due '.$due['due']->timezone(config('ememo.timezone'))->format('j M Y').($due['clamped'] ? ' (limited to the holder’s deadline)' : '') : ''),
            ]), $position, $actingIn);

            if ($minute->create_task) {
                $userIds = [];
                foreach ($targets as $target) {
                    array_push($userIds, ...($target['user'] !== null ? [$target['user']->id] : $this->offices->holderIds($target['position'])));
                }
                $task = $this->taskLinks->createTask($memo, $actor, $userIds, ($memo->reference ? "{$memo->reference}: " : '').$memo->subject, $minute->message->body, $due['due'], $minute, 'create_task');
                foreach ($rows as $row) {
                    $row->forceFill(['task_id' => $task->id])->save();
                    if ($row->clock_id !== null) {
                        MemoClock::query()->whereKey($row->clock_id)->update(['task_id' => $task->id]);
                    }
                }
            }

            return $minute;
        });
    }

    /**
     * The seat through which the actor holds the memo: an addressed or
     * forwarded office, or an officer or office it was minuted to.
     *
     * @return array{position_id: ?int, user_id: ?int, label: string, role: MemoPartyRole, party_id: ?int}|null
     */
    public function minutingSeat(Memo $memo, MemoActor $actor): ?array
    {
        if (! in_array($memo->status, [MemoStatus::WithHolder, MemoStatus::Minuted, MemoStatus::ForDecision, MemoStatus::Acknowledging], true)) {
            return null;
        }

        return $this->participation->seats($memo, $actor)
            ->first(fn (array $seat) => in_array($seat['role'], [MemoPartyRole::To, MemoPartyRole::Forwardee, MemoPartyRole::Minutee], true));
    }

    /**
     * @param  list<array{type: string, id: int|string}>  $input
     * @return list<array{position: ?Position, user: ?User, label: string}>
     */
    private function targets(array $input, array $seat, MemoActor $actor): array
    {
        $targets = [];
        foreach ($input as $item) {
            $id = (int) ($item['id'] ?? 0);
            if (($item['type'] ?? '') === 'user') {
                $user = User::query()->whereKey($id)->first();
                if ($user === null || ! $user->mayAuthenticate()) {
                    throw ValidationException::withMessages(['targets' => 'One of the officers chosen can no longer receive memos.']);
                }
                if ($user->id === $actor->user->id || $user->id === $actor->realUser()->id) {
                    throw ValidationException::withMessages(['targets' => 'You cannot minute a memo to yourself.']);
                }
                $targets['u'.$user->id] = ['position' => null, 'user' => $user, 'label' => $user->full_name];
            } else {
                $position = Position::query()->where('active', true)->with('organizationalUnit')->find($id);
                if ($position === null) {
                    throw ValidationException::withMessages(['targets' => 'One of the offices chosen is no longer active.']);
                }
                if ($position->id === $seat['position_id']) {
                    throw ValidationException::withMessages(['targets' => 'You cannot minute a memo to your own office.']);
                }
                $targets['p'.$position->id] = ['position' => $position, 'user' => null, 'label' => $this->offices->label($position)];
            }
        }

        if ($targets === []) {
            throw ValidationException::withMessages(['targets' => 'Choose at least one office or officer to minute to.']);
        }

        return array_values($targets);
    }
}
