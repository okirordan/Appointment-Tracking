<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoCircularService;
use App\Services\EMemo\MemoVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Circulars and memos asking for acknowledgement that the person can see, with their coverage (FR-6.4). */
class CircularController extends Controller
{
    public function index(Request $request, MemoActorResolver $actors, MemoVisibility $visibility, MemoCircularService $circulars): Response
    {
        $this->authorize('viewAny', Memo::class);
        $actor = $actors->for($request->user(), $request);
        $addressed = fn ($parties) => $parties->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Cc->value])
            ->where('state', '!=', MemoPartyState::Skipped->value);

        $page = $visibility->apply(Memo::query(), $actor)
            ->whereNotNull('memos.dispatched_at')
            ->where(fn (Builder $kind) => $kind->where('memos.type', MemoType::Circular->value)->orWhere('memos.require_acknowledgement', true))
            ->withCount([
                'parties as addressed_count' => $addressed,
                'parties as acknowledged_count' => fn ($parties) => $addressed($parties)->whereNotNull('acknowledged_at'),
            ])
            ->orderByDesc('memos.dispatched_at')
            ->paginate(25)->withQueryString();

        return Inertia::render('ememo/circulars', [
            'rows' => collect($page->items())->map(fn (Memo $memo) => [
                'uuid' => $memo->uuid,
                'reference' => $memo->reference,
                'subject' => $memo->subject,
                'from' => $memo->origin_label,
                'date' => $memo->dispatched_at?->timezone(config('ememo.timezone'))->format('j M Y'),
                'addressed' => (int) $memo->addressed_count,
                'acknowledged' => (int) $memo->acknowledged_count,
                'percent' => $memo->addressed_count > 0 ? (int) round(100 * $memo->acknowledged_count / $memo->addressed_count) : 0,
                'mine_pending' => $circulars->pendingFor($memo, $actor)->exists(),
                'url' => route('ememo.show', $memo),
                'coverage_url' => $request->user()->can('viewCoverage', $memo) ? route('ememo.circulars.coverage', $memo) : null,
            ])->all(),
            'pagination' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }
}
