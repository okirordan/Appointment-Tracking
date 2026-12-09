<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoEventType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoRead;
use App\Models\SubjectFile;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoBringUpService;
use App\Services\EMemo\MemoFilingService;
use App\Services\EMemo\MemoHistory;
use App\Services\EMemo\MemoMinuteService;
use App\Services\EMemo\MemoTaskLinkService;
use App\Services\EMemo\MemoThreadService;
use App\Services\Tasks\AssignmentTargetService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Work on a dispatched memo: thread, minutes, bring-ups, linked assignments and flags (E5, E10). */
class MemoWorkController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private EMemoSettings $settings,
    ) {}

    public function message(Request $request, Memo $memo, MemoThreadService $thread): RedirectResponse
    {
        $this->authorize('postMessage', $memo);
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_map(fn ($kind) => $kind->value, MemoThreadService::POSTABLE_KINDS))],
            'body' => ['required', 'string', 'max:5000'],
            'audience' => ['nullable', Rule::in(['all', 'direct'])],
            'direct_position_id' => ['nullable', 'integer'],
            'quoted_message_id' => ['nullable', 'integer'],
            'corrects_message_id' => ['nullable', 'integer', 'required_if:kind,correction'],
            'answers_message_id' => ['nullable', 'integer', 'required_if:kind,response'],
            'files' => ['nullable', 'array', 'max:5'],
            'files.*' => ['file', 'max:'.$this->settings->attachmentMaxKb(), 'mimes:'.implode(',', config('ememo.attachment_types'))],
        ], [
            'body.required' => 'Write your message.',
            'files.*.mimes' => 'Attach a PDF, Word, Excel, JPG or PNG file.',
            'corrects_message_id.required_if' => 'Choose the message you are correcting.',
            'answers_message_id.required_if' => 'Choose the query you are answering.',
        ]);

        $message = $thread->post($memo, $this->actor($request), $data, $request->file('files', []));

        return back()->with('success', $message->kind->label().' posted.');
    }

    public function minute(Request $request, Memo $memo, MemoMinuteService $minutes): RedirectResponse
    {
        $this->authorize('minute', $memo);
        $data = $request->validate([
            'targets' => ['required', 'array', 'min:1', 'max:10'],
            'targets.*.type' => ['required', Rule::in(['position', 'user'])],
            'targets.*.id' => ['required', 'integer'],
            'body' => ['required', 'string', 'max:2000'],
            'phrase_id' => ['nullable', 'integer'],
            'action_type' => ['required', Rule::in(array_map(fn (MemoAction $action) => $action->value, MemoMinuteService::ACTIONS))],
            'due_on' => ['nullable', 'date', 'after_or_equal:today'],
            'create_task' => ['boolean'],
        ], [
            'targets.required' => 'Choose at least one office or officer to minute to.',
            'body.required' => 'Write the minute.',
        ]);
        if (! empty($data['create_task'])) {
            $this->authorize('createTask', $memo);
        }

        $minutes->minute($memo, $this->actor($request), $data);

        return back()->with('success', 'Minute sent.');
    }

    /** The BR-12 due date for a minute, so the dialog can explain it before sending. */
    public function minuteDue(Request $request, Memo $memo, MemoMinuteService $minutes): JsonResponse
    {
        $this->authorize('minute', $memo);
        $request->validate(['due_on' => ['nullable', 'date']]);
        $due = $minutes->dueFor($memo, $this->actor($request), $request->query('due_on'));
        $tz = config('ememo.timezone');

        return response()->json([
            'due' => $due['due']->timezone($tz)->format('j M Y, H:i'),
            'due_on' => $due['due']->timezone($tz)->toDateString(),
            'ceiling' => $due['ceiling']?->timezone($tz)->format('j M Y, H:i'),
            'clamped' => $due['clamped'],
        ]);
    }

    public function task(Request $request, Memo $memo, MemoTaskLinkService $links): RedirectResponse
    {
        $this->authorize('createTask', $memo);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:4000'],
            'assigned_to_user_ids' => ['required', 'array', 'min:1', 'max:20'],
            'assigned_to_user_ids.*' => ['required', 'integer', 'distinct'],
            'due_on' => ['nullable', 'date', 'after_or_equal:today'],
        ], ['assigned_to_user_ids.required' => 'Choose at least one officer.']);

        $due = ! empty($data['due_on']) ? CarbonImmutable::parse($data['due_on'], config('ememo.timezone')) : null;
        $task = $links->createTask($memo, $this->actor($request), $data['assigned_to_user_ids'], $data['title'], $data['description'] ?? null, $due);

        return back()->with('success', "ATS assignment {$task->reference} created and linked to this memo.");
    }

    public function bringUp(Request $request, Memo $memo, MemoBringUpService $bringUps): RedirectResponse
    {
        $this->authorize('bringUp', $memo);
        $data = $request->validate([
            'bring_up_on' => ['required', 'date', 'after:today'],
            'reason' => ['required', Rule::in(array_keys(MemoBringUpService::REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['bring_up_on.after' => 'Choose a date after today.']);

        $bringUp = $bringUps->set($memo, $this->actor($request), $data);

        return back()->with('success', 'Bring-up set for '.$bringUp->bring_up_on->format('j M Y').'.');
    }

    /** Link the memo to a subject file. A confidential file takes only a confidential memo. */
    public function linkSubjectFile(Request $request, Memo $memo, MemoHistory $history, MemoFilingService $filing): RedirectResponse
    {
        $this->authorize('linkSubjectFile', $memo);
        $data = $request->validate([
            'subject_file_id' => ['required', 'integer', Rule::exists('subject_files', 'id')->where('status', 'open')
                ->when(! $memo->confidential, fn ($rule) => $rule->where('confidential', 0))],
        ], ['subject_file_id.required' => 'Choose a subject file.', 'subject_file_id.exists' => 'That subject file is closed or not available for this memo.']);

        $file = SubjectFile::query()->findOrFail($data['subject_file_id']);
        $folio = $filing->file($memo, $file);
        $history->record($memo, MemoEventType::Filed, $this->actor($request)->user, ['subject_file' => "{$file->code} · Folio {$folio}"]);

        return back()->with('success', "Filed on {$file->code} as folio {$folio}.");
    }

    public function cancelBringUp(Request $request, Memo $memo, MemoBringUpService $bringUps): RedirectResponse
    {
        $this->authorize('bringUp', $memo);
        $bringUps->cancel($memo, $this->actor($request));

        return back()->with('success', 'Bring-up cancelled.');
    }

    public function flag(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('flag', $memo);
        $read = MemoRead::query()->firstOrNew(['memo_id' => $memo->id, 'user_id' => $request->user()->id]);
        $read->flagged_at = $read->flagged_at === null ? now() : null;
        $read->save();

        return back()->with('success', $read->flagged_at ? 'Memo flagged.' : 'Flag removed.');
    }

    /** Officers for minutes and assignments, by name or title. */
    public function people(Request $request, AssignmentTargetService $targets): JsonResponse
    {
        $this->authorize('viewAny', Memo::class);
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []]);
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($term, 0, 80)).'%';

        $people = $targets->eligibleUsers()
            ->where(fn ($query) => $query->where('full_name', 'like', $like)->orWhere('title', 'like', $like))
            ->orderBy('full_name')->limit(15)->get();

        return response()->json(['data' => $people->map(fn (User $user) => [
            'id' => $user->id,
            'label' => $user->full_name,
            'title' => $user->officialTitle() ?: $user->title,
        ])->values()]);
    }

    private function actor(Request $request): MemoActor
    {
        return $this->actors->for($request->user(), $request);
    }
}
