<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPriority;
use App\Enums\TaskStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoMinute;
use App\Models\EMemo\MemoTaskLink;
use App\Models\Task;
use App\Models\TaskHistory;
use App\Models\User;
use App\Services\Tasks\TaskService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The two-way link between a memo and an ATS assignment (FR-5.3). The task
 * points back at the memo, and progress on the task is posted to the memo
 * thread as Feedback. Completing the task stops the linked minute clocks.
 */
class MemoTaskLinkService
{
    /** Task history entries that are worth telling the memo about. */
    private const SYNCED_ACTIONS = ['Progress Updated', 'Completed', 'Submitted for Review', 'Reassigned'];

    public function __construct(
        private TaskService $tasks,
        private MemoHistory $history,
        private MemoClockService $clocks,
    ) {}

    /**
     * @param  list<int>  $userIds
     */
    public function createTask(
        Memo $memo,
        MemoActor $actor,
        array $userIds,
        string $title,
        ?string $description,
        ?CarbonInterface $due,
        ?MemoMinute $minute = null,
        string $field = 'assigned_to_user_ids',
    ): Task {
        if (! Gate::forUser($actor->user)->allows('create', Task::class)) {
            throw ValidationException::withMessages([$field => 'Your account cannot create ATS assignments.']);
        }
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            throw ValidationException::withMessages([$field => 'Nobody currently holds the office minuted, so no assignment can be created. Minute a named officer instead.']);
        }

        $reference = $memo->reference ?? 'e-Memo';
        $task = $this->tasks->createWithLink($actor->user, [
            'title' => mb_substr($title, 0, 255),
            'description' => mb_substr(trim(($description ?? '')."\n\nSource: {$reference} ({$memo->subject})"), 0, 5000),
            'target_type' => count($userIds) > 1 ? 'multiple' : 'individual',
            'assigned_to_user_ids' => $userIds,
            'priority' => match ($memo->priority) {
                MemoPriority::VeryUrgent => 'urgent',
                MemoPriority::Urgent => 'high',
                default => 'medium',
            },
            'due_date' => $due?->timezone(config('ememo.timezone'))->toDateString(),
        ], function (Task $task) use ($memo, $minute, $actor) {
            MemoTaskLink::query()->create([
                'memo_id' => $memo->id,
                'task_id' => $task->id,
                'minute_id' => $minute?->id,
                'created_by_user_id' => $actor->realUser()->id,
                'last_synced_history_id' => TaskHistory::query()->where('task_id', $task->id)->max('id'),
            ]);
        });

        $this->history->record($memo, MemoEventType::TaskCreated, $actor->user, ['reference' => $task->reference, 'office' => $task->assigned_to_name_snapshot]);

        return $task;
    }

    /** Called when a task history entry is written; syncs after the task change commits. */
    public function historyWritten(TaskHistory $entry): void
    {
        if (! in_array($entry->action_type, self::SYNCED_ACTIONS, true) && ! str_starts_with((string) $entry->action_type, 'Review ')) {
            return;
        }

        DB::afterCommit(function () use ($entry) {
            $link = MemoTaskLink::query()->where('task_id', $entry->task_id)->first();
            if ($link === null) {
                return;
            }
            try {
                $this->sync($link);
            } catch (Throwable $exception) {
                // The task change has already been saved; never undo it because the memo could not be told.
                report($exception);
            }
        });
    }

    /** Post every unsynced task history entry to the memo thread as Feedback. */
    public function sync(MemoTaskLink $link): int
    {
        return DB::transaction(function () use ($link) {
            $link = MemoTaskLink::query()->lockForUpdate()->with(['memo', 'task'])->findOrFail($link->id);
            $memo = $link->memo;
            $task = $link->task;
            $entries = TaskHistory::query()->where('task_id', $task->id)
                ->when($link->last_synced_history_id !== null, fn ($query) => $query->where('id', '>', $link->last_synced_history_id))
                ->orderBy('id')->get();

            $posted = 0;
            foreach ($entries as $entry) {
                $link->last_synced_history_id = $entry->id;
                if (! in_array($entry->action_type, self::SYNCED_ACTIONS, true) && ! str_starts_with((string) $entry->action_type, 'Review ')) {
                    continue;
                }

                $status = $entry->status ? (TaskStatus::tryFrom($entry->status)?->label() ?? $entry->status) : null;
                $summary = implode(' · ', array_filter([
                    "{$entry->action_type} on {$task->reference}",
                    $status,
                    $entry->progress_percent !== null ? "{$entry->progress_percent}%" : null,
                ]));
                MemoMessage::query()->create([
                    'memo_id' => $memo->id,
                    'kind' => MemoMessageKind::Feedback,
                    'audience' => 'all',
                    'author_user_id' => $entry->performed_by_user_id,
                    'author_name_snapshot' => $entry->performed_by_name_snapshot ?? 'ATS',
                    'on_behalf_of_user_id' => $entry->on_behalf_of_user_id,
                    'author_label_snapshot' => "ATS assignment {$task->reference}",
                    'body' => trim($summary."\n".trim((string) $entry->note)),
                    'created_at' => now(),
                ]);
                $this->history->record($memo, MemoEventType::TaskFeedback, $entry->performed_by_user_id ? User::withTrashed()->find($entry->performed_by_user_id) : null, ['reference' => $task->reference, 'note' => $status ?? $entry->action_type]);
                $posted++;

                if ($entry->action_type === 'Completed') {
                    MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')
                        ->where('kind', MemoClockKind::Assignee->value)->where('task_id', $task->id)
                        ->get()
                        ->each(fn (MemoClock $clock) => $clock->forceFill(['completed_at' => now(), 'outcome' => 'task_completed'])->save());
                    $this->clocks->refreshMemo($memo);
                }
            }
            $link->save();

            return $posted;
        });
    }
}
