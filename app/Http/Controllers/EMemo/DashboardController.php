<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoTag;
use App\Http\Controllers\Controller;
use App\Http\Controllers\EMemoController;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoBringUp;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoBringUpService;
use App\Services\EMemo\MemoFolders;
use App\Services\EMemo\MemoVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * e-Memo home (FR-10.1): deadline cards, Needs my action, and memos waiting
 * on other offices. With ?q= it searches the memos the user can see: subject,
 * reference, sender, body, open messages and attachment names (MemoSearchIndexer).
 */
class DashboardController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private MemoFolders $folders,
        private MemoBringUpService $bringUps,
        private MemoVisibility $visibility,
    ) {}

    public function dashboard(Request $request): Response
    {
        if (! config('ememo.enabled')) {
            return app(EMemoController::class)->dashboard($request);
        }

        $this->authorize('viewAny', Memo::class);
        $actor = $this->actors->for($request->user(), $request);
        $this->bringUps->fireDue($request->user());
        $query = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        $pending = fn () => $this->folders->query('pending', $actor);
        $tz = config('ememo.timezone');

        return Inertia::render('ememo/dashboard', [
            'greeting' => [
                'salutation' => match (true) {
                    ($hour = CarbonImmutable::now($tz)->hour) < 12 => 'Good morning',
                    $hour < 17 => 'Good afternoon',
                    default => 'Good evening',
                },
                'name' => $actor->realUser()->full_name,
                'today' => CarbonImmutable::now($tz)->format('l j F Y'),
            ],
            'canCompose' => $request->user()->can('create', Memo::class),
            'query' => $query !== '' ? $query : null,
            'results' => $query !== '' ? $this->rows($this->search($actor, $query), 'search') : null,
            'cards' => [
                'overdue' => $pending()->where('memos.current_tag', MemoTag::Red->value)->count(),
                'due_soon' => $pending()->where('memos.current_tag', MemoTag::Orange->value)->count(),
                'on_track' => $pending()->where('memos.current_tag', MemoTag::Green->value)->count(),
                'bring_ups_today' => MemoBringUp::query()->where('user_id', $request->user()->id)->whereNull('cancelled_at')
                    ->whereDate('bring_up_on', CarbonImmutable::now($tz)->toDateString())->count(),
            ],
            'needsAction' => $this->rows($this->folders->page('pending', $actor, [], 1)->getCollection()->take(10), 'pending'),
            'waiting' => $this->rows($this->waiting($actor), 'sent'),
        ]);
    }

    /**
     * Memos the user's offices sent or minuted that are still running on
     * someone else's clock.
     *
     * @return Collection<int, Memo>
     */
    private function waiting(MemoActor $actor)
    {
        $positions = $actor->positionIds() ?: [0];
        $userId = $actor->user->id;
        $ids = $this->folders->query('sent', $actor)->whereIn('memos.status', MemoStatus::openValues())->pluck('memos.id')
            ->merge($this->folders->query('minuted', $actor)->pluck('memos.id'))
            ->unique()->all();

        return Memo::query()->whereKey($ids)
            ->whereExists(fn (QueryBuilder $clocks) => $clocks->selectRaw('1')->from('memo_clocks')
                ->whereColumn('memo_clocks.memo_id', 'memos.id')
                ->whereNull('memo_clocks.completed_at')
                ->where(fn (QueryBuilder $others) => $others->whereNull('memo_clocks.position_id')->orWhereNotIn('memo_clocks.position_id', $positions))
                ->where(fn (QueryBuilder $others) => $others->whereNull('memo_clocks.user_id')->orWhere('memo_clocks.user_id', '!=', $userId)))
            ->withCount('attachments')
            ->with(['clocks' => fn ($clocks) => $clocks->whereNull('completed_at')->with(['party', 'organizationalUnit'])])
            ->orderBy('due_at')->limit(10)->get();
    }

    /** @return Collection<int, Memo> */
    private function search(MemoActor $actor, string $term)
    {
        return $this->folders->filter($this->visibility->apply(Memo::query(), $actor), ['q' => $term])
            ->where(fn (Builder $dispatched) => $dispatched->whereNotNull('memos.dispatched_at')
                ->orWhere('memos.created_by_user_id', $actor->realUser()->id))
            ->withCount('attachments')
            ->with(['clocks' => fn ($clocks) => $clocks->whereNull('completed_at')->with(['party', 'organizationalUnit'])])
            ->latest('memos.updated_at')->limit(25)->get();
    }

    /** @return list<array<string, mixed>> */
    private function rows($memos, string $folder): array
    {
        return collect($memos)->map(fn (Memo $memo) => $this->folders->row($memo, $folder))->values()->all();
    }
}
