<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Http\Requests\EMemo\SaveDraftRequest;
use App\Models\EMemo\Memo;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDraftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Save, autosave (FR-1.6), discard, send for review and return drafts (FR-1.4). */
class DraftController extends Controller
{
    public function __construct(private MemoActorResolver $actors, private MemoDraftService $drafts) {}

    public function store(SaveDraftRequest $request): JsonResponse|RedirectResponse
    {
        $this->authorize('create', Memo::class);
        $memo = $this->drafts->save($this->actors->for($request->user(), $request), null, $request->validated());

        return $this->saved($request, $memo, 'Draft saved to your drafts.');
    }

    public function update(SaveDraftRequest $request, Memo $memo): JsonResponse|RedirectResponse
    {
        $this->authorize('update', $memo);
        $memo = $this->drafts->save($this->actors->for($request->user(), $request), $memo, $request->validated(), $request->integer('lock_version', $memo->lock_version));

        return $this->saved($request, $memo, 'Draft saved.');
    }

    public function destroy(Memo $memo): RedirectResponse
    {
        $this->authorize('discard', $memo);
        $this->drafts->discard($memo);

        return redirect()->route('ememo.dashboard')->with('success', 'Draft discarded.');
    }

    public function review(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('sendForReview', $memo);
        $this->drafts->sendForReview($memo, $this->actors->for($request->user(), $request));

        return redirect()->route('ememo.show', $memo)->with('success', "Sent to {$memo->origin_label} for review and signature.");
    }

    public function returnToDrafter(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('returnToDrafter', $memo);
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']], ['note.required' => 'Tell the drafter what to change.']);
        $this->drafts->returnToDrafter($memo, $this->actors->for($request->user(), $request), $data['note']);

        return redirect()->route('ememo.show', $memo)->with('success', 'Returned to the drafter.');
    }

    private function saved(Request $request, Memo $memo, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'uuid' => $memo->uuid,
                'lock_version' => $memo->lock_version,
                'saved_at' => $memo->updated_at->timezone(config('ememo.timezone'))->format('H:i'),
                'edit_url' => route('ememo.drafts.edit', $memo),
                'update_url' => route('ememo.drafts.update', $memo),
            ]);
        }

        return redirect()->route('ememo.drafts.edit', $memo)->with('success', $message);
    }
}
