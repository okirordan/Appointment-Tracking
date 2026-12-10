<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoClarificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Request clarification from an officer who has already acted on the memo, and their reply. */
class ClarificationController extends Controller
{
    public function __construct(private MemoActorResolver $actors, private MemoClarificationService $clarifications) {}

    public function store(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('requestClarification', $memo);
        $data = $request->validate([
            'target' => ['required', 'string', 'max:20'],
            'question' => ['required', 'string', 'max:1000'],
        ], [
            'target.required' => 'Choose the officer to ask.',
            'question.required' => 'Write your question.',
        ]);
        $clarification = $this->clarifications->request($memo, $this->actors->for($request->user(), $request), $data['target'], trim($data['question']));

        return redirect()->route('ememo.show', $memo)->with('success', "Sent to {$clarification->asked_label}. The memo comes back to you when they reply.");
    }

    public function reply(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('replyClarification', $memo);
        $data = $request->validate(['reply' => ['required', 'string', 'max:1000']], ['reply.required' => 'Write your reply.']);
        $clarification = $this->clarifications->reply($memo, $this->actors->for($request->user(), $request), trim($data['reply']));

        return redirect()->route('ememo.show', $memo)->with('success', "Replied. The memo is back with {$clarification->asker_label}.");
    }

    public function withdraw(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('withdrawClarification', $memo);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $reason = trim((string) ($data['reason'] ?? ''));
        $this->clarifications->withdraw($memo, $this->actors->for($request->user(), $request), $reason === '' ? null : $reason);

        return redirect()->route('ememo.show', $memo)->with('success', 'Request withdrawn. The memo is back with you.');
    }
}
