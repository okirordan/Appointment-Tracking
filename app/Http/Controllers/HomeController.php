<?php

namespace App\Http\Controllers;

use App\Enums\TaskStatus;
use App\Http\Controllers\Mail\MailRecordController;
use App\Models\MailRecord;
use App\Models\Task;
use App\Services\Mail\MailAccessScope;
use App\Services\Mail\MailboxScope;
use App\Services\Mail\MailViewContext;
use App\Services\SearchCache;
use App\Services\SearchService;
use App\Services\Tasks\TaskPresenter;
use App\Services\Tasks\TaskScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

use function Illuminate\Support\defer;

class HomeController extends Controller
{
    public function __construct(
        private SearchService $search,
        private TaskScope $scope,
        private TaskPresenter $presenter,
        private MailAccessScope $mailAccess,
        private MailboxScope $mailboxes,
    ) {}

    /**
     * Home / Global Search (PRD §12.2): scoped search from ?q=, recent
     * searches, and the user's most recently updated tasks.
     */
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $term = trim((string) $request->query('q', ''));
        $type = (string) $request->query('type', 'all');
        abort_unless(in_array($type, ['all', 'mail', 'tasks', 'workstreams', 'departments', 'divisions', 'staff'], true), 422);
        $minChars = (int) config('ats.search.min_chars');
        $page = max(1, $request->integer('page', 1));
        $cursor = $request->query('cursor');

        // Every expensive prop is a closure so Inertia partial reloads (the
        // search form requests only q/type/results) skip the mail stats,
        // recent-task and recent-search queries entirely — a search visit
        // runs nothing but the search itself.
        $basic = MailViewContext::mode($request) === 'basic';
        $results = function () use ($user, $term, $type, $page, $cursor, $minChars, $basic) {
            if (mb_strlen($term) < $minChars) {
                return null;
            }

            $found = $this->search->search(
                $user,
                $term,
                $type,
                true,
                $page,
                (int) config('ats.search.results_per_page', 20),
                $basic,
                is_string($cursor) ? $cursor : null,
            );
            if ($page === 1) {
                // Search history is not required to render the response.
                defer(fn () => $this->search->remember($user, $term));
            }

            return $found;
        };

        // Card figures load after the first paint.
        $summary = Inertia::defer(fn () => app(\App\Services\BasicHomeSummary::class)->for($user), 'home-summary');

        if ($basic && (in_array($type, ['all', 'mail'], true) || $request->query('mode') === 'basic')
            && $user->can('viewAny', MailRecord::class)) {
            return app(MailRecordController::class)->incoming($request)
                ->with(['q' => $term, 'type' => $type, 'results' => $results, 'homeSummary' => $summary]);
        }

        // Without mail access the same Basic home is shown, offering only the
        // search, assignments and eMemo features this person can use.
        if ($basic && ! $user->can('viewAny', MailRecord::class)) {
            return Inertia::render('basic-home', ['q' => $term, 'type' => $type, 'results' => $results, 'homeSummary' => $summary]);
        }

        $mailStats = function () use ($user) {
            if (! $user->can('viewAny', MailRecord::class)) {
                return null;
            }

            $key = "ats:home:mail-stats:{$user->id}:".SearchCache::version().':'.SearchCache::scopeFingerprint($user);

            return Cache::store(config('ats.performance.stats_cache_store', 'database'))
                ->remember($key, 60, function () use ($user) {
                    $incomingBase = $this->mailboxes->incoming(MailRecord::query(), $user);
                    $outgoingBase = $this->mailboxes->outgoing(MailRecord::query(), $user);

                    $this->mailAccess->apply($incomingBase, $user);
                    $this->mailAccess->apply($outgoingBase, $user);

                    $incoming = (clone $incomingBase)->selectRaw(
                        'COUNT(*) AS total, COUNT(CASE WHEN mail_records.task_id IS NULL THEN 1 END) AS awaiting, COUNT(CASE WHEN mail_records.task_id IS NOT NULL THEN 1 END) AS assigned',
                    )->first();

                    return [
                        'incoming_total' => (int) $incoming->total,
                        'awaiting_assignment' => (int) $incoming->awaiting,
                        'assigned_total' => (int) $incoming->assigned,
                        'active_assignments' => (clone $incomingBase)
                            ->whereNotNull('task_id')
                            ->whereHas('task', fn ($task) => $task->whereNotIn('workflow_status', [TaskStatus::Completed->value, TaskStatus::Archived->value]))
                            ->count(),
                        'outgoing_total' => $outgoingBase->count(),
                    ];
                });
        };

        return Inertia::render('home', [
            'q' => $term,
            'type' => $type,
            'results' => $results,
            'mailStats' => Inertia::defer($mailStats, 'home-summary'),
            'recentSearches' => Inertia::optional(fn () => $this->search->recent($user)),
            'recentTasks' => Inertia::optional(fn () => $this->scope->query($user)
                ->with('department')
                ->orderByDesc('updated_at')
                ->limit(5)
                ->get()
                ->map(fn (Task $task) => $this->presenter->row($task))
                ->all()),
        ]);
    }
}
