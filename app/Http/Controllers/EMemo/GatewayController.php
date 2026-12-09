<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\Position;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoGatewayService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Gateway triage (E4): place before the principal, seek advice, return, flag urgent. */
class GatewayController extends Controller
{
    public function __construct(private MemoActorResolver $actors, private MemoGatewayService $gateway) {}

    public function place(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('handleGateway', $memo);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $memo = $this->gateway->place($memo, $this->actors->for($request->user(), $request), $data['note'] ?? null);

        return redirect()->route('ememo.folders.show', 'gateway')->with('success', ($memo->reference ?? 'The memo').' placed before the principal.');
    }

    public function advice(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('handleGateway', $memo);
        $data = $request->validate([
            'position_id' => ['required', 'integer'],
            'question' => ['required', 'string', 'max:2000'],
        ], ['position_id.required' => 'Choose the office to ask.', 'question.required' => 'Write what you need advice on.']);
        $adviser = Position::query()->with('organizationalUnit')->find($data['position_id']);
        if ($adviser === null) {
            return back()->withErrors(['position_id' => 'Choose an active office.']);
        }

        $party = $this->gateway->seekAdvice($memo, $this->actors->for($request->user(), $request), $adviser, trim($data['question']));

        return back()->with('success', "Advice sought from {$party->label_snapshot}.");
    }

    public function returnToSender(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('handleGateway', $memo);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Say what the sender needs to correct.']);
        $this->gateway->returnToSender($memo, $this->actors->for($request->user(), $request), trim($data['reason']));

        return redirect()->route('ememo.folders.show', 'gateway')->with('success', 'Memo returned to the sender.');
    }

    public function flagUrgent(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('handleGateway', $memo);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $this->gateway->flagUrgent($memo, $this->actors->for($request->user(), $request), $data['note'] ?? null);

        return back()->with('success', 'Memo flagged urgent for the principal.');
    }
}
