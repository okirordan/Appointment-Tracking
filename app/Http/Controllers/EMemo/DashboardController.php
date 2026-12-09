<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\EMemoController;
use App\Models\EMemo\Memo;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * e-Memo home. Phase 2 shows drafts, memos needing the user's action and
 * recent memos; phase 3 replaces the lists with full folders and search.
 */
class DashboardController extends Controller
{
    public function __construct(private MemoActorResolver $actors, private MemoVisibility $visibility) {}

    public function dashboard(Request $request): Response
    {
        if (! config('ememo.enabled')) {
            return app(EMemoController::class)->dashboard($request);
        }

        return $this->render($request);
    }

    public function inbox(Request $request): Response
    {
        if (! config('ememo.enabled')) {
            return app(EMemoController::class)->inbox();
        }

        return $this->render($request);
    }

    private function render(Request $request): Response
    {
        $this->authorize('viewAny', Memo::class);
        $actor = $this->actors->for($request->user(), $request);
        $visible = fn () => $this->visibility->apply(Memo::query(), $actor);
        $positions = $actor->positionIds();

        $drafts = $visible()->whereIn('status', [MemoStatus::Draft->value, MemoStatus::UnderReview->value])->latest('updated_at')->limit(20)->get();
        $action = $visible()->whereNotNull('dispatched_at')
            ->whereIn('status', MemoStatus::openValues())
            ->whereHas('parties', fn (Builder $party) => $party
                ->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Thru->value, MemoPartyRole::Forwardee->value])
                ->where('state', MemoPartyState::Current->value)
                ->whereIn('position_id', $positions))
            ->orderBy('due_at')->limit(20)->get();
        $recent = $visible()->whereNotNull('dispatched_at')->latest('dispatched_at')->limit(20)->get();

        return Inertia::render('ememo/dashboard', [
            'query' => mb_substr(trim((string) $request->query('q', '')), 0, 200) ?: null,
            'canCompose' => $request->user()->can('create', Memo::class),
            'drafts' => $drafts->map(fn (Memo $memo) => $this->row($memo, $actor, true))->all(),
            'needsAction' => $action->map(fn (Memo $memo) => $this->row($memo, $actor))->all(),
            'recent' => $recent->map(fn (Memo $memo) => $this->row($memo, $actor))->all(),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(Memo $memo, MemoActor $actor, bool $draft = false): array
    {
        return [
            'uuid' => $memo->uuid,
            'url' => $draft && $memo->status === MemoStatus::Draft ? route('ememo.drafts.edit', $memo) : route('ememo.show', $memo),
            'reference' => $memo->reference,
            'subject' => $memo->subject !== '' ? $memo->subject : '(No subject yet)',
            'from' => $memo->origin_label,
            'type' => $memo->type->label(),
            'status' => ['value' => $memo->status->value, 'label' => $memo->status->label()],
            'tag' => ['value' => $memo->current_tag->value, 'label' => $memo->current_tag->label()],
            'priority' => ['value' => $memo->priority->value, 'label' => $memo->priority->label()],
            'confidential' => $memo->confidential,
            'date' => ($memo->dispatched_at ?? $memo->updated_at)?->timezone(config('ememo.timezone'))->format('j M Y'),
            'due' => $memo->due_at?->timezone(config('ememo.timezone'))->format('j M Y'),
        ];
    }
}
