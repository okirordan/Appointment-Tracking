<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoDisposalList;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDisposalService;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Disposal lists (FR-8.6, BR-18): prepared by one Records officer, approved by another, then recorded as carried out. */
class DisposalController extends Controller
{
    public function __construct(private MemoActorResolver $actors, private MemoDisposalService $disposal) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', MemoDisposalList::class);
        $user = $request->user();
        $due = $this->disposal->due()->with('subjectFile.retentionClass')->orderBy('closed_at')->orderBy('id')->paginate(100, pageName: 'due');
        $lists = MemoDisposalList::query()->with(['creator', 'approver', 'carriedOutBy', 'items.memo.subjectFile'])->orderByDesc('id')->paginate(10);

        return Inertia::render('ememo/registry/disposal', [
            'due' => collect($due->items())->map(fn (Memo $memo) => [
                ...$this->row($memo),
                'id' => $memo->id,
                'closed' => $this->date($memo->closed_at),
                'rule' => $memo->subjectFile?->retentionClass?->summary(),
            ])->all(),
            'duePages' => ['total' => $due->total(), 'page' => $due->currentPage(), 'last_page' => $due->lastPage()],
            'dueConfidential' => $this->disposal->due(true)->count(),
            'lists' => collect($lists->items())->map(fn (MemoDisposalList $list) => [
                'id' => $list->id,
                'title' => $list->title,
                'status' => ['value' => $list->status, 'label' => MemoDisposalList::STATUSES[$list->status] ?? $list->status],
                'prepared' => "{$list->creator?->full_name}, {$this->date($list->created_at)}",
                'approved' => $list->approved_at === null ? null : "{$list->approver?->full_name}, {$this->date($list->approved_at)}",
                'authority' => $list->authority_reference,
                'carried_out' => $list->carried_out_at === null ? null : "{$list->carriedOutBy?->full_name}, {$this->date($list->carried_out_at)}",
                'cancel_reason' => $list->cancel_reason,
                'memos' => $list->items->pluck('memo')->filter(fn (?Memo $memo) => $memo !== null && ! $memo->confidential)
                    ->map(fn (Memo $memo) => $this->row($memo))->values()->all(),
                'can' => [
                    'approve' => $user->can('approve', $list),
                    'carry_out' => $user->can('carryOut', $list),
                    'cancel' => $user->can('cancel', $list),
                ],
            ])->all(),
            'pagination' => ['total' => $lists->total(), 'page' => $lists->currentPage(), 'last_page' => $lists->lastPage()],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', MemoDisposalList::class);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'memos' => ['required', 'array', 'min:1', 'max:500'],
            'memos.*' => ['integer', 'distinct'],
        ], ['title.required' => 'Give the list a title.', 'memos.required' => 'Choose at least one memo.']);
        $this->disposal->create($this->actor($request), trim($data['title']), array_map('intval', $data['memos']));

        return back()->with('success', 'Disposal list prepared. Another Records officer must approve it.');
    }

    public function approve(Request $request, MemoDisposalList $list): RedirectResponse
    {
        $this->authorize('approve', $list);
        $data = $request->validate(['authority' => ['required', 'string', 'max:150']], ['authority.required' => 'Enter the reference of the approval.']);
        $this->disposal->approve($list, $this->actor($request), trim($data['authority']));

        return back()->with('success', 'Disposal list approved.');
    }

    public function carryOut(Request $request, MemoDisposalList $list): RedirectResponse
    {
        $this->authorize('carryOut', $list);
        $count = $this->disposal->carryOut($list, $this->actor($request));

        return back()->with('success', "Disposal recorded for {$count} ".($count === 1 ? 'memo' : 'memos').'.');
    }

    public function cancel(Request $request, MemoDisposalList $list): RedirectResponse
    {
        $this->authorize('cancel', $list);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Give the reason.']);
        $this->disposal->cancel($list, $this->actor($request), trim($data['reason']));

        return back()->with('success', 'Disposal list cancelled.');
    }

    /** @return array{uuid: string, reference: ?string, subject: string, file: string, url: string} */
    private function row(Memo $memo): array
    {
        return [
            'uuid' => $memo->uuid,
            'reference' => $memo->reference,
            'subject' => $memo->subject,
            'file' => "{$memo->subjectFile?->code} · Folio {$memo->folio_number}",
            'url' => route('ememo.show', $memo),
        ];
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->timezone(config('ememo.timezone'))->format('j M Y');
    }

    private function actor(Request $request): MemoActor
    {
        return $this->actors->for($request->user(), $request);
    }
}
