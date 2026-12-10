<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\Position;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDispatchService;
use App\Services\EMemo\MemoDraftService;
use App\Services\EMemo\MemoSpecimenService;
use App\Services\EMemo\Signing\MemoSigningCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Sign and dispatch, and the routing actions on a dispatched memo (E2, E3). */
class MemoActionController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private MemoDispatchService $service,
        private MemoDraftService $drafts,
        private MemoSpecimenService $specimens,
        private MemoSigningCodes $codes,
    ) {}

    /** Send the signer a one-time code for this memo, once it is ready to go, to the contact they chose. */
    public function code(Request $request, Memo $memo): JsonResponse
    {
        $this->authorize('dispatch', $memo);
        $signer = $this->actor($request)->realUser();
        $this->specimens->assertMaySign($signer);
        if ($memo->status->isPreDispatch()) {
            $this->drafts->assertComplete($memo);
        }

        $to = $request->validate(['to' => ['nullable', 'string', 'max:20']])['to'] ?? null;

        return response()->json($this->codes->send($signer, $memo, $to));
    }

    public function dispatch(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('dispatch', $memo);
        $data = $request->validate([
            'credential' => ['required', 'string', 'max:20'],
            'confirm' => ['accepted'],
            'lock_version' => ['nullable', 'integer', 'min:0'],
        ], [
            'credential.required' => 'Enter your 6-digit code to sign.',
            'confirm.accepted' => 'Confirm that you are authorised to sign for this office.',
        ]);

        $memo = $this->service->dispatch($memo, $this->actor($request), $data['credential'], $data['lock_version'] ?? null, $request->ip());

        return redirect()->route('ememo.show', $memo)->with('success', "Dispatched · {$memo->reference}");
    }

    public function endorse(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('endorse', $memo);
        // Comment & forward: the minute is written, signed and dated on the memo.
        $data = $request->validate(['note' => ['required', 'string', 'max:1000']], ['note.required' => 'Write your minute before forwarding the memo.']);
        $this->service->endorse($memo, $this->actor($request), trim($data['note']));

        return redirect()->route('ememo.show', $memo)->with('success', 'Minuted, signed and forwarded to the next officer.');
    }

    public function returnForCorrection(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('returnForCorrection', $memo);
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'to' => ['nullable', Rule::in(['originator', 'previous'])],
        ], ['reason.required' => 'Give the reason for returning it, for example what to revise or what information is missing.']);
        $to = $data['to'] ?? 'originator';
        $this->service->returnForCorrection($memo, $this->actor($request), trim($data['reason']), $to);

        return redirect()->route('ememo.show', $memo)->with('success', $to === 'previous' ? 'Returned to the previous officer with your comment.' : 'Returned to the originator for revision.');
    }

    public function forward(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('forward', $memo);
        $data = $request->validate([
            'position_id' => ['required', 'integer', Rule::exists('positions', 'id')->where('active', true)],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['position_id.required' => 'Choose the office to forward to.']);
        $this->service->forward($memo, $this->actor($request), Position::query()->findOrFail($data['position_id']), $data['note'] ?? null);

        return redirect()->route('ememo.show', $memo)->with('success', 'Forwarded.');
    }

    public function recall(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('recall', $memo);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Give a reason for the recall.']);
        $this->service->recall($memo, $this->actor($request), $data['reason']);

        return redirect()->route('ememo.show', $memo)->with('success', 'Memo recalled. You can copy it to a new draft to correct it.');
    }

    public function copy(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('copyToDraft', $memo);
        $copy = $this->drafts->copyToNewDraft($memo, $this->actor($request));

        return redirect()->route('ememo.drafts.edit', $copy)->with('success', 'Copied to a new draft. The original stays unchanged.');
    }

    private function actor(Request $request)
    {
        return $this->actors->for($request->user(), $request);
    }
}
