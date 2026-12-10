<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoDecisionOutcome;
use App\Enums\EMemo\MemoStatus;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Services\AuditLogger;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoCircularService;
use App\Services\EMemo\MemoDailyService;
use App\Services\EMemo\MemoDecisionService;
use App\Services\EMemo\MemoLifecycleService;
use App\Services\EMemo\MemoNotifier;
use App\Services\ImpersonationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Decisions, acknowledgements, closing and reopening (E6, E11). */
class DecisionController extends Controller
{
    public function __construct(private MemoActorResolver $actors, private AuditLogger $audit) {}

    public function decide(Request $request, Memo $memo, MemoDecisionService $decisions, MemoLifecycleService $lifecycle): RedirectResponse
    {
        $this->authorize('decide', $memo);
        $data = $request->validate([
            'outcome' => ['required', Rule::enum(MemoDecisionOutcome::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['outcome.required' => 'Choose a decision.']);

        $decision = $decisions->decide($memo, $this->actors->for($request->user(), $request), MemoDecisionOutcome::from($data['outcome']), $this->clean($data['note'] ?? null));

        $memo->refresh();

        return back()->with('success', 'Decision recorded: '.$decision->outcome->label().'. '.match (true) {
            $memo->status === MemoStatus::ClosedReturned => "The memo is closed and has gone back to {$memo->originLabel()}.",
            $memo->status->isOpen() && $lifecycle->blockers($memo) !== [] => 'The memo goes back to the originator when you close it, once its linked ATS assignment is complete.',
            default => 'It cannot be changed.',
        });
    }

    public function ministerDecision(Request $request, Memo $memo, MemoDecisionService $decisions, EMemoSettings $settings): RedirectResponse
    {
        $this->authorize('recordMinisterDecision', $memo);
        $data = $request->validate([
            'outcome' => ['required', Rule::enum(MemoDecisionOutcome::class)],
            'note' => ['nullable', 'string', 'max:2000'],
            'decided_by' => ['required', 'string', 'max:255'],
            'file' => ['nullable', 'file', 'max:'.$settings->attachmentMaxKb(), 'mimes:'.implode(',', config('ememo.attachment_types'))],
        ], ['decided_by.required' => 'Name who took the decision, for example “Hon. Minister of Education and Sports”.']);

        $decisions->recordMinisterDecision($memo, $this->actors->for($request->user(), $request), MemoDecisionOutcome::from($data['outcome']),
            $this->clean($data['note'] ?? null), $data['decided_by'], $request->file('file'));

        return back()->with('success', 'The Minister’s decision is recorded. It cannot be changed.');
    }

    public function acknowledge(Request $request, Memo $memo, MemoCircularService $circulars): RedirectResponse
    {
        $this->authorize('acknowledge', $memo);
        $count = $circulars->acknowledge($memo, $this->actors->for($request->user(), $request));

        return back()->with('success', $count > 1 ? "Acknowledged for {$count} of your offices." : 'Acknowledged for your office.');
    }

    public function coverage(Request $request, Memo $memo, MemoCircularService $circulars, ImpersonationService $support): Response
    {
        $this->authorize('viewCoverage', $memo);

        return Inertia::render('ememo/circular-coverage', [
            'memo' => [
                'uuid' => $memo->uuid,
                'reference' => $memo->reference,
                'subject' => $memo->subject,
                'type' => $memo->type->label(),
                'url' => route('ememo.show', $memo),
            ],
            'coverage' => $circulars->coverage($memo),
            'canAcknowledge' => $request->user()->can('acknowledge', $memo),
            'canRemind' => $memo->dispatched_at !== null && $memo->status->isOpen() && ! $support->active($request),
        ]);
    }

    /** "Remind pending": tell the offices that have not acknowledged. Once an hour at most. */
    public function remind(Request $request, Memo $memo, MemoDailyService $daily, MemoNotifier $notifier): RedirectResponse
    {
        $this->authorize('viewCoverage', $memo);
        abort_unless($memo->dispatched_at !== null && $memo->status->isOpen(), 422, 'This memo is closed.');

        $count = $notifier->acknowledgementDue($memo, $daily->pendingOffices($memo), 'manual:'.now()->format('YmdH'));
        $this->audit->log('ememo', 'Reminded pending offices: memo '.($memo->reference ?? "#{$memo->id}"), $request->user(), 'Memo', $memo->id, ['officers' => $count]);

        return back()->with('success', $count === 0 ? 'Every office has acknowledged, or has already been reminded this hour.' : "Reminded {$count} officer".($count === 1 ? '' : 's').'.');
    }

    public function close(Request $request, Memo $memo, MemoLifecycleService $lifecycle): RedirectResponse
    {
        $this->authorize('close', $memo);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $memo = $lifecycle->close($memo, $this->actors->for($request->user(), $request), $this->clean($data['note'] ?? null));

        return back()->with('success', $memo->status === MemoStatus::ClosedReturned
            ? "Memo closed and returned to {$memo->originLabel()}."
            : 'Memo closed. Its thread is now read-only.');
    }

    /** The originator marks a closed memo that came back to them as received. */
    public function receive(Request $request, Memo $memo, MemoLifecycleService $lifecycle): RedirectResponse
    {
        $this->authorize('receive', $memo);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);
        $lifecycle->receive($memo, $this->actors->for($request->user(), $request), $this->clean($data['note'] ?? null));

        return back()->with('success', 'Marked as received. The memo is complete.');
    }

    public function reopen(Request $request, Memo $memo, MemoLifecycleService $lifecycle): RedirectResponse
    {
        $this->authorize('reopen', $memo);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']], ['reason.required' => 'Give the reason for reopening.']);
        $lifecycle->reopen($memo, $this->actors->for($request->user(), $request), trim($data['reason']));

        return back()->with('success', 'Memo reopened.');
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
