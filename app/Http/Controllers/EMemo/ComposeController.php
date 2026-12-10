<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\EMemoController;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoLetterhead;
use App\Models\EMemo\MemoParty;
use App\Models\EMemo\MemoTemplate;
use App\Models\Position;
use App\Models\SubjectFile;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDraftService;
use App\Services\EMemo\MemoOfficeDirectory;
use App\Services\EMemo\MemoPersonalOrigin;
use App\Services\EMemo\MemoPresenter;
use App\Services\EMemo\MemoShortTitle;
use App\Services\EMemo\MemoSpecimenService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The compose page (E1–E3): new memos and editing drafts. */
class ComposeController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private MemoDraftService $drafts,
        private MemoOfficeDirectory $offices,
        private EMemoSettings $settings,
        private MemoPresenter $presenter,
        private MemoSpecimenService $specimens,
    ) {}

    public function create(Request $request): Response
    {
        if (! config('ememo.enabled')) {
            return app(EMemoController::class)->create();
        }
        $this->authorize('create', Memo::class);

        return Inertia::render('ememo/compose', $this->props($request, null));
    }

    public function edit(Request $request, Memo $memo): Response
    {
        $this->authorize('update', $memo);

        return Inertia::render('ememo/compose', $this->props($request, $memo));
    }

    /** @return array<string, mixed> */
    private function props(Request $request, ?Memo $memo): array
    {
        $actor = $this->actors->for($request->user(), $request);
        $fromIds = $this->drafts->fromOfficeIds($actor);
        // Only the writer's own offices: their substantive post first, then any office they act in.
        $from = Position::query()->whereIn('id', $fromIds)->where('active', true)->get()
            ->sortBy(fn (Position $position) => array_search($position->id, $fromIds, true))->values();
        $labels = $this->offices->labelsFor($from);
        $held = $actor->positionIds();
        $holders = UserPosition::query()->current()->whereIn('position_id', $fromIds)
            ->whereHas('user', fn ($user) => $user->where('active', true))
            ->with('user')->orderBy('is_acting')->get()
            ->groupBy('position_id')->map(fn ($rows) => $rows->first()->user?->full_name);

        return [
            'author' => $this->author($request->user()),
            // The originator's specimen goes on the FROM line when they submit; it can be added from the sign dialog.
            'specimen' => $this->specimens->summary($actor->realUser(), $request->getPathInfo()),
            'draft' => $memo === null ? null : $this->draft($memo),
            'detail' => $memo === null ? null : $this->presenter->detail($memo, $request->user()),
            'options' => [
                'types' => array_map(fn (MemoType $type) => ['value' => $type->value, 'label' => $type->label()], MemoType::cases()),
                'priorities' => array_map(fn (MemoPriority $priority) => [
                    'value' => $priority->value,
                    'label' => $priority->label(),
                    'days' => $this->settings->tatDays($priority),
                ], MemoPriority::cases()),
                'actions' => array_map(fn (MemoAction $action) => ['value' => $action->value, 'label' => $action->label()], MemoAction::cases()),
                'categories' => MemoCategory::query()->where('active', true)->orderBy('sort_order')->orderBy('name')->get()
                    ->map(fn (MemoCategory $category) => ['value' => $category->id, 'label' => $category->name, 'default_action' => $category->default_action])->all(),
                'letterheads' => MemoLetterhead::query()->where('active', true)->orderBy('line_1')->get()
                    ->map(fn (MemoLetterhead $letterhead) => ['value' => $letterhead->id, 'label' => trim($letterhead->line_1.' · '.$letterhead->line_2, ' ·')])->all(),
                'templates' => MemoTemplate::query()->where('active', true)
                    ->where(fn ($query) => $query->whereNull('owner_position_id')->orWhereIn('owner_position_id', $held))
                    ->orderBy('name')->get()
                    ->map(fn (MemoTemplate $template) => [
                        'value' => $template->id,
                        'label' => $template->name,
                        'type' => $template->type,
                        'category_id' => $template->category_id,
                        'body_html' => $template->body_html,
                    ])->all(),
                'subject_files' => SubjectFile::query()->where('status', 'open')->where('confidential', false)->orderBy('code')->limit(500)->get(['id', 'code', 'title'])
                    ->map(fn (SubjectFile $file) => ['value' => $file->id, 'label' => "{$file->code} · {$file->title}"])->all(),
                'from' => $from->map(fn (Position $position) => [
                    'value' => $position->id,
                    'label' => $labels[$position->id],
                    'holder' => in_array($position->id, $held, true) ? $actor->user->full_name : ($holders[$position->id] ?? null),
                    'mine' => in_array($position->id, $held, true),
                ])->values()->all(),
            ],
            'limits' => [
                'subject' => 250,
                'attachment_kb' => $this->settings->attachmentMaxKb(),
                'attachment_types' => config('ememo.attachment_types'),
            ],
        ];
    }

    /**
     * The person writing the memo and their short role title, for the From line.
     *
     * @return array{name: string, role: ?string}
     */
    private function author(User $user): array
    {
        $post = UserPosition::query()->current()->where('user_id', $user->id)
            ->whereHas('position', fn ($position) => $position->where('active', true))
            ->with('position')->orderByDesc('is_primary')->orderBy('is_acting')->first()?->position;

        if ($post === null) {
            return ['name' => $user->full_name, 'role' => MemoShortTitle::for(app(MemoPersonalOrigin::class)->for($user)['title'])];
        }

        return ['name' => $user->full_name, 'role' => MemoShortTitle::for($post->title, $this->offices->label($post))];
    }

    /** @return array<string, mixed> */
    private function draft(Memo $memo): array
    {
        $memo->loadMissing('parties.position');
        $offices = $this->offices->describe($memo->parties->pluck('position')->filter()->unique('id')->values());
        $office = fn (MemoParty $party) => [...($offices[$party->position_id] ?? []), 'id' => $party->position_id, 'label' => $party->label_snapshot];
        $ofRole = fn (MemoPartyRole $role) => $memo->parties->where('role', $role)->where('state', '!=', MemoPartyState::Skipped)
            ->sortBy('sequence')->map($office)->values()->all();

        return [
            'uuid' => $memo->uuid,
            'status' => $memo->status->value,
            'lock_version' => $memo->lock_version,
            'type' => $memo->type->value,
            'custom_type' => $memo->custom_type,
            'category_id' => $memo->category_id,
            'letterhead_id' => $memo->letterhead_id,
            'template_id' => $memo->template_id,
            'from_position_id' => $memo->origin_position_id,
            'priority' => $memo->priority->value,
            'action_required' => $memo->action_required->value,
            'confidential' => $memo->confidential,
            'allow_cc_comment' => $memo->allow_cc_comment,
            'require_acknowledgement' => $memo->require_acknowledgement,
            'requested_due_on' => $memo->requested_due_on?->format('Y-m-d'),
            'subject_file_id' => $memo->subject_file_id,
            'subject' => $memo->subject,
            'body_html' => $memo->body_html ?? '',
            'to' => $ofRole(MemoPartyRole::To),
            'thru' => $ofRole(MemoPartyRole::Thru),
            'cc' => $ofRole(MemoPartyRole::Cc),
            'thru_skips' => $memo->parties->where('role', MemoPartyRole::Thru)->where('state', MemoPartyState::Skipped)
                ->map(fn (MemoParty $party) => ['position_id' => $party->position_id, 'label' => $party->label_snapshot, 'reason' => (string) $party->skip_reason])
                ->values()->all(),
            'saved_at' => $memo->updated_at?->timezone(config('ememo.timezone'))->format('H:i'),
        ];
    }
}
