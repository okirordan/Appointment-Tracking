<?php

namespace App\Services;

use App\Enums\CorrespondenceStatus;
use App\Enums\TaskStatus;
use App\Models\MailRecord;
use App\Models\User;
use App\Services\Mail\MailAccessScope;
use App\Services\Mail\MailboxScope;
use App\Services\Tasks\TaskScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Figures for the Basic-mode home page. Everything is
 * permission-scoped exactly like the registers and task list, so a card
 * never counts records the person cannot open.
 */
class BasicHomeSummary
{
    /** Outgoing items still being prepared, i.e. not yet sent out. */
    private const OUTGOING_QUEUE = [
        CorrespondenceStatus::Draft,
        CorrespondenceStatus::AwaitingReview,
        CorrespondenceStatus::Approved,
    ];

    private const CLOSED_TASKS = [TaskStatus::Completed, TaskStatus::Archived];

    public function __construct(
        private TaskScope $tasks,
        private MailAccessScope $mailAccess,
        private MailboxScope $mailboxes,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $key = "ats:home:basic-summary:{$user->id}:".SearchCache::version().':'.SearchCache::scopeFingerprint($user).':'.today()->toDateString();

        return Cache::store(config('ats.performance.stats_cache_store', 'database'))
            ->remember($key, 60, fn () => $this->build($user));
    }

    /** @return array<string, mixed> */
    private function build(User $user): array
    {
        return [
            'mail' => $user->can('viewAny', MailRecord::class) ? $this->mail($user) : null,
            'assignments' => $this->assignments($user),
            // TODO(eMemo): the eMemo module has no memo records yet (its pages
            // are placeholders), so there is nothing to count. The home page
            // shows "—" / "Available soon" while this is null.
            'memos' => null,
        ];
    }

    /** @return array{incoming_today: int, assigned_to_you: int, outgoing_queue: int, awaiting_assignment: int} */
    private function mail(User $user): array
    {
        $incoming = $this->incoming($user);

        return [
            'incoming_today' => (clone $incoming)
                ->where(fn (Builder $query) => $query->whereDate('mail_records.received_date', today())
                    ->orWhere(fn (Builder $query) => $query->whereNull('mail_records.received_date')->whereDate('mail_records.created_at', today())))
                ->count(),
            'awaiting_assignment' => (clone $incoming)->whereNull('mail_records.task_id')->count(),
            'assigned_to_you' => $this->openTasksFor($user)->count(),
            'outgoing_queue' => $this->outgoing($user)
                ->whereIn('mail_records.status', array_map(fn ($status) => $status->value, self::OUTGOING_QUEUE))
                ->count(),
        ];
    }

    /**
     * Open assignments sitting with this person, for the home summary tiles.
     * "This week" runs Monday to Sunday. new_this_week counts open
     * assignments created since Monday; next_due is the nearest due date from
     * today on (Y-m-d); oldest_overdue_days is how late the oldest overdue
     * one is. The last two are null when there is no such assignment.
     *
     * @return array{active: int, overdue: int, due_this_week: int, new_this_week: int, next_due: ?string, oldest_overdue_days: ?int}
     */
    private function assignments(User $user): array
    {
        $open = $this->openTasksFor($user);
        $today = today();
        $dated = (clone $open)->whereNotNull('tasks.due_date');
        $nextDue = (clone $dated)->whereDate('tasks.due_date', '>=', $today)->min('tasks.due_date');
        $oldestOverdue = (clone $dated)->whereDate('tasks.due_date', '<', $today)->min('tasks.due_date');

        return [
            'active' => (clone $open)->count(),
            'overdue' => (clone $dated)->whereDate('tasks.due_date', '<', $today)->count(),
            'due_this_week' => (clone $dated)
                ->whereBetween('tasks.due_date', [$today->toDateString(), $today->copy()->endOfWeek()->toDateString()])
                ->count(),
            'new_this_week' => (clone $open)->where('tasks.created_at', '>=', $today->copy()->startOfWeek())->count(),
            'next_due' => $nextDue === null ? null : Carbon::parse($nextDue)->toDateString(),
            'oldest_overdue_days' => $oldestOverdue === null ? null : (int) Carbon::parse($oldestOverdue)->startOfDay()->diffInDays($today),
        ];
    }

    private function incoming(User $user): Builder
    {
        return $this->mailAccess->apply($this->mailboxes->incoming(MailRecord::query(), $user), $user);
    }

    private function outgoing(User $user): Builder
    {
        return $this->mailAccess->apply($this->mailboxes->outgoing(MailRecord::query(), $user), $user);
    }

    /** Open assignments currently sitting with this person. */
    private function openTasksFor(User $user): Builder
    {
        return $this->tasks->query($user)
            ->where(fn (Builder $query) => $query->where('tasks.current_assignee_user_id', $user->id)
                ->orWhere(fn (Builder $query) => $query->whereNull('tasks.current_assignee_user_id')->where('tasks.assigned_to_user_id', $user->id)))
            ->whereNotIn('tasks.workflow_status', array_map(fn ($status) => $status->value, self::CLOSED_TASKS));
    }
}
