<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Exceptions\EMemo\MemoConflictException;
use App\Models\Department;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\EMemo\MemoParty;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\SecretaryOfficeAttachment;
use App\Models\User;
use App\Models\UserPosition;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Drafting (E1): create and autosave drafts, keep the address block, apply
 * Thru removals with reasons (BR-02), attachments, review by the signatory
 * (FR-1.4) and correction copies of returned or recalled memos.
 */
class MemoDraftService
{
    /** How long one officer's run of edits counts as a single "edited" history entry. */
    private const EDIT_EVENT_WINDOW_MINUTES = 15;

    /** How many signing offices above the drafter's own are offered as From. */
    private const SIGNING_OFFICES_ABOVE = 3;

    /** How far up the reporting line to look for them. */
    private const LINE_SEARCH_DEPTH = 8;

    public function __construct(
        private MemoSanitizer $sanitizer,
        private MemoRoutingService $routing,
        private MemoReportingLine $line,
        private MemoOfficeDirectory $offices,
        private MemoHistory $history,
        private MemoClockService $clocks,
        private EMemoSettings $settings,
        private MemoSigningService $signing,
    ) {}

    /**
     * Offices the actor may send a memo from. Only offices that may sign are
     * offered, so whatever is chosen can be signed by its holder:
     * - offices they hold that may sign, which they sign themselves;
     * - the nearest signing offices above them on the reporting line (an
     *   officer drafting for the Commissioner, who reviews and signs);
     * - for a PA, the officer they are attached to;
     * - for a person with no office yet, the head of their unit or department.
     *
     * @return list<int>
     */
    public function fromOfficeIds(MemoActor $actor): array
    {
        $held = Position::query()->whereIn('id', $actor->positionIds())->where('active', true)->get();
        $starts = $held->all();

        // Not in a delegate session: there the delegate already drafts as the principal.
        if (! $actor->isDelegateSession()) {
            $supervisors = SecretaryOfficeAttachment::query()->current()
                ->where('secretary_user_id', $actor->realUser()->id)
                ->pluck('supervisor_user_id');
            if ($supervisors->isNotEmpty()) {
                $starts = [...$starts, ...Position::query()->where('active', true)
                    ->whereIn('id', UserPosition::query()->current()->whereIn('user_id', $supervisors)->select('position_id'))->get()->all()];
            }
            if ($starts === []) {
                $starts = $this->headOffices($actor->realUser());
            }
        }

        $ids = [];
        foreach ($starts as $position) {
            $found = 0;
            $current = $position;
            for ($depth = 0; $current !== null && $depth < self::LINE_SEARCH_DEPTH && $found < self::SIGNING_OFFICES_ABOVE; $depth++) {
                if ($this->signing->officeMaySign($current)) {
                    $ids[] = $current->id;
                    // An office the actor holds is their own; above it, count the offices offered.
                    $found += $held->contains('id', $current->id) ? 0 : 1;
                }
                $current = $this->line->supervisorOf($current);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The head office of a person's unit, or else of their department: the
     * unit head's current offices, or the unit's top active position.
     *
     * @return list<Position>
     */
    private function headOffices(User $user): array
    {
        $units = array_values(array_filter([
            $user->organizational_unit_id,
            $user->department_id ? Department::query()->whereKey($user->department_id)->value('organizational_unit_id') : null,
        ]));
        foreach ($units as $unitId) {
            $unit = OrganizationalUnit::query()->find($unitId);
            if ($unit === null) {
                continue;
            }
            $headUser = $unit->head_user_id ?? ($unit->department_id ? Department::query()->whereKey($unit->department_id)->value('head_user_id') : null);
            if ($headUser !== null && $headUser !== $user->id) {
                $positions = Position::query()->where('active', true)
                    ->whereIn('id', UserPosition::query()->current()->where('user_id', $headUser)->select('position_id'))->get()->all();
                if ($positions !== []) {
                    return $positions;
                }
            }
            $top = Position::query()->where('organizational_unit_id', $unitId)->where('active', true)->orderBy('hierarchy_level')->first();
            if ($top !== null) {
                return [$top];
            }
        }

        return [];
    }

    /**
     * Create or update a draft. Partial drafts are allowed; completeness is
     * checked when the draft is sent for review or dispatched.
     *
     * @param  array<string, mixed>  $data  validated input
     */
    public function save(MemoActor $actor, ?Memo $memo, array $data, ?int $lockVersion = null): Memo
    {
        return DB::transaction(function () use ($actor, $memo, $data, $lockVersion) {
            $creating = $memo === null;
            if (! $creating) {
                $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
                if (! $memo->status->isPreDispatch()) {
                    throw ValidationException::withMessages(['memo' => 'This memo has been dispatched and can no longer be edited.']);
                }
                if ($lockVersion !== null && $lockVersion !== $memo->lock_version) {
                    throw new MemoConflictException($memo);
                }
            }

            $from = isset($data['from_position_id']) ? Position::query()->where('active', true)->find($data['from_position_id']) : null;
            if ($from === null && $creating) {
                $from = Position::query()->whereIn('id', $actor->positionIds())->where('active', true)->orderBy('hierarchy_level')->first();
            }
            if ($from !== null && ! in_array($from->id, $this->fromOfficeIds($actor), true)) {
                throw ValidationException::withMessages(['from_position_id' => 'Choose one of your offices, or an office on your reporting line.']);
            }

            $confidential = (bool) ($data['confidential'] ?? $memo?->confidential ?? false);
            $cc = $this->ids($data['cc'] ?? []);
            if ($confidential && $cc !== []) {
                throw ValidationException::withMessages(['cc' => 'A confidential memo cannot be copied to other offices (BR-15).']);
            }

            $body = $this->sanitizer->clean($data['body_html'] ?? $memo?->body_html);
            $type = MemoType::from($data['type'] ?? $memo?->type->value ?? MemoType::InternalMemo->value);

            $attributes = [
                'type' => $type,
                'category_id' => $data['category_id'] ?? null,
                'letterhead_id' => $data['letterhead_id'] ?? null,
                'template_id' => $data['template_id'] ?? null,
                'priority' => MemoPriority::from($data['priority'] ?? MemoPriority::Normal->value),
                'action_required' => MemoAction::from($data['action_required'] ?? MemoAction::ForInformation->value),
                'confidential' => $confidential,
                'allow_cc_comment' => ! $confidential && (bool) ($data['allow_cc_comment'] ?? false),
                'require_acknowledgement' => $type === MemoType::Circular && (bool) ($data['require_acknowledgement'] ?? true),
                'subject' => mb_substr(trim((string) ($data['subject'] ?? '')), 0, 250),
                'requested_due_on' => $data['requested_due_on'] ?? null,
                'subject_file_id' => $data['subject_file_id'] ?? null,
                'body_html' => $body,
                'body_text' => $this->sanitizer->text($body),
            ];
            if ($from !== null) {
                $attributes += [
                    'origin_position_id' => $from->id,
                    'signatory_position_id' => $from->id,
                    'origin_unit_id' => $from->organizational_unit_id,
                    'origin_department_id' => $from->organizationalUnit?->department_id,
                    'origin_label' => $this->offices->label($from),
                ];
            }

            if ($creating) {
                $memo = new Memo([
                    ...$attributes,
                    'status' => MemoStatus::Draft,
                    'created_by_user_id' => $actor->realUser()->id,
                    'created_on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
                ]);
                $memo->save();
            } else {
                $memo->fill($attributes);
                $memo->lock_version++;
                $memo->save();
            }

            $this->syncParties($memo, $from, $this->ids($data['to'] ?? []), $this->ids($data['thru'] ?? []), $cc, $data['thru_skips'] ?? []);

            if ($creating) {
                $this->history->record($memo, MemoEventType::Created, $actor->user, ['type' => $type->value]);
            } elseif (! $this->recentlyEditedBy($memo, $actor)) {
                $this->history->record($memo, MemoEventType::DraftEdited, $actor->user);
            }

            return $memo->refresh();
        });
    }

    /**
     * Everything a memo needs before it can be reviewed or dispatched.
     *
     * @throws ValidationException
     */
    public function assertComplete(Memo $memo): void
    {
        $memo->loadMissing('parties', 'category');
        $errors = [];
        $to = $memo->parties->where('role', MemoPartyRole::To)->pluck('position_id')->filter()->values()->all();
        $thru = $memo->parties->where('role', MemoPartyRole::Thru);

        if ($memo->origin_position_id === null) {
            $errors['from_position_id'] = 'Choose the office this memo is from.';
        }
        if (trim($memo->subject) === '') {
            $errors['subject'] = 'Enter a subject.';
        }
        if (trim((string) $memo->body_text) === '') {
            $errors['body_html'] = 'Write the body of the memo.';
        }
        if ($to === []) {
            $errors['to'] = 'Address the memo to at least one office.';
        }
        if ($memo->confidential && $memo->parties->where('role', MemoPartyRole::Cc)->isNotEmpty()) {
            $errors['cc'] = 'A confidential memo cannot be copied to other offices (BR-15).';
        }

        $from = $memo->originPosition;
        $active = $thru->where('state', '!=', MemoPartyState::Skipped)->pluck('position_id')->all();
        $skipped = $thru->where('state', MemoPartyState::Skipped)->keyBy('position_id');
        foreach ($this->routing->required($from, $to, $memo->category, $memo->type) as $id => $source) {
            if (! in_array($id, $active, true)) {
                $errors['thru'] = $source === 'submission'
                    ? 'A submission must go through PS/ES (FR-6.5).'
                    : 'This category requires its Thru offices; they cannot be removed.';
            }
        }
        foreach ($this->routing->suggestThru($from, $to, $memo->category, $memo->type) as $stop) {
            if (! in_array($stop['id'], $active, true) && trim((string) $skipped->get($stop['id'])?->skip_reason) === '') {
                $errors['thru_skips'] = "Give a reason for removing {$stop['label']} from the Thru chain (BR-02).";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** FR-1.4: a drafter sends the draft to the signatory office for review. */
    public function sendForReview(Memo $memo, MemoActor $actor): Memo
    {
        return DB::transaction(function () use ($memo, $actor) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $this->assertStatus($memo, MemoStatus::Draft);
            $this->assertComplete($memo);

            $memo->forceFill(['status' => MemoStatus::UnderReview, 'lock_version' => $memo->lock_version + 1])->save();
            $this->clocks->start($memo, MemoClockKind::Review, $memo->signatoryPosition);
            $this->history->record($memo, MemoEventType::SentForReview, $actor->user, [], $memo->signatoryPosition);

            return $memo;
        });
    }

    public function returnToDrafter(Memo $memo, MemoActor $actor, string $note): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $note) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $this->assertStatus($memo, MemoStatus::UnderReview);

            $memo->forceFill(['status' => MemoStatus::Draft, 'lock_version' => $memo->lock_version + 1])->save();
            $this->clocks->complete($memo, [MemoClockKind::Review], outcome: 'returned');
            $position = $memo->signatoryPosition;
            $this->history->record($memo, MemoEventType::ReturnedToDrafter, $actor->user, ['note' => $note], $position, $this->actingIn($actor, $position));

            return $memo;
        });
    }

    /** Discarding is only for drafts that were never dispatched (BR-18). */
    public function discard(Memo $memo): void
    {
        $this->assertStatus($memo, MemoStatus::Draft);
        $memo->delete();
    }

    /** A returned or recalled memo is corrected in a new draft that links back to it. */
    public function copyToNewDraft(Memo $source, MemoActor $actor): Memo
    {
        return DB::transaction(function () use ($source, $actor) {
            $source->loadMissing('parties', 'attachments');
            $memo = new Memo([
                ...$source->only([
                    'type', 'category_id', 'letterhead_id', 'template_id', 'priority', 'action_required', 'confidential',
                    'allow_cc_comment', 'require_acknowledgement', 'subject', 'body_html', 'body_text', 'origin_position_id', 'subject_file_id',
                    'origin_unit_id', 'origin_department_id', 'origin_label', 'signatory_position_id',
                ]),
                'status' => MemoStatus::Draft,
                'parent_memo_id' => $source->id,
                'created_by_user_id' => $actor->realUser()->id,
                'created_on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
            ]);
            $memo->save();

            foreach ($source->parties->whereIn('role', [MemoPartyRole::From, MemoPartyRole::To, MemoPartyRole::Thru, MemoPartyRole::Cc]) as $party) {
                MemoParty::query()->create([
                    ...$party->only(['role', 'sequence', 'position_id', 'user_id', 'label_snapshot', 'unit_snapshot', 'skip_reason', 'skipped_by_user_id']),
                    'memo_id' => $memo->id,
                    'state' => $party->state === MemoPartyState::Skipped ? MemoPartyState::Skipped : MemoPartyState::Pending,
                ]);
            }
            // Files are never removed once dispatched, so the copy can point at them.
            foreach ($source->attachments as $attachment) {
                MemoAttachment::query()->create([
                    ...$attachment->only(['kind', 'original_name', 'disk', 'path', 'mime', 'size_bytes', 'sha256']),
                    'memo_id' => $memo->id,
                    'uploaded_by_user_id' => $actor->realUser()->id,
                    'on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
                    'forwarded_from_attachment_id' => $attachment->id,
                    'created_at' => now(),
                ]);
            }

            $this->history->record($memo, MemoEventType::Created, $actor->user, ['correction_of' => $source->reference ?? $source->uuid]);

            return $memo;
        });
    }

    public function addAttachment(Memo $memo, MemoActor $actor, UploadedFile $file): MemoAttachment
    {
        if (! $memo->status->isPreDispatch()) {
            throw ValidationException::withMessages(['file' => 'Attachments can only be added to a draft.']);
        }

        return $this->storeFile($memo, $actor, $file);
    }

    /**
     * Store an uploaded file on the private disk and record it. Used for draft
     * attachments and for files posted with a thread message.
     */
    public function storeFile(Memo $memo, MemoActor $actor, UploadedFile $file, ?int $messageId = null, string $field = 'file'): MemoAttachment
    {
        $disk = (string) config('ememo.disk', 'local');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $path = $file->storeAs("ememo/{$memo->uuid}", Str::uuid()->toString().'.'.$extension, $disk);
        if ($path === false) {
            throw ValidationException::withMessages([$field => 'The file could not be stored. Please try again.']);
        }

        $attachment = MemoAttachment::query()->create([
            'memo_id' => $memo->id,
            'message_id' => $messageId,
            'uploaded_by_user_id' => $actor->realUser()->id,
            'on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
            'kind' => 'attachment',
            'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255),
            'disk' => $disk,
            'path' => $path,
            'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'size_bytes' => (int) $file->getSize(),
            'sha256' => hash_file('sha256', Storage::disk($disk)->path($path)) ?: hash('sha256', (string) $file->get()),
            'created_at' => now(),
        ]);
        $this->history->record($memo, MemoEventType::AttachmentAdded, $actor->user, ['attachment' => $attachment->original_name]);

        return $attachment;
    }

    public function removeAttachment(MemoAttachment $attachment): void
    {
        if (! $attachment->memo->status->isPreDispatch()) {
            throw ValidationException::withMessages(['file' => 'Attachments cannot be removed once the memo is dispatched.']);
        }
        $attachment->delete();
    }

    /**
     * @param  list<int>  $to
     * @param  list<int>  $thru
     * @param  list<int>  $cc
     * @param  array<int, array{position_id?: mixed, reason?: mixed}>  $skips
     */
    private function syncParties(Memo $memo, ?Position $from, array $to, array $thru, array $cc, array $skips): void
    {
        $from ??= $memo->originPosition;
        $exclude = array_filter([$from?->id]);
        $to = array_values(array_diff($to, $exclude));
        $thru = array_values(array_diff($thru, [...$exclude, ...$to]));
        $cc = array_values(array_diff($cc, [...$exclude, ...$to, ...$thru]));

        $reasons = [];
        foreach ($skips as $skip) {
            $id = (int) ($skip['position_id'] ?? 0);
            $reason = trim((string) ($skip['reason'] ?? ''));
            if ($id > 0 && ! in_array($id, [...$thru, ...$to, ...$exclude], true)) {
                $reasons[$id] = mb_substr($reason, 0, 1000);
            }
        }

        $ids = array_values(array_unique([...array_filter([$from?->id]), ...$to, ...$thru, ...$cc, ...array_keys($reasons)]));
        $positions = Position::query()->whereIn('id', $ids)->where('active', true)->with('organizationalUnit')->get()->keyBy('id');
        $missing = array_diff($ids, $positions->keys()->all());
        if ($missing !== []) {
            throw ValidationException::withMessages(['to' => 'One of the chosen offices no longer exists. Remove it and choose again.']);
        }
        $labels = $this->offices->labelsFor($positions->values());

        MemoParty::query()->where('memo_id', $memo->id)->delete();
        $rows = [];
        $add = function (MemoPartyRole $role, int $id, int $sequence, MemoPartyState $state, ?string $reason = null) use (&$rows, $positions, $labels) {
            $rows[] = [
                'role' => $role,
                'sequence' => $sequence,
                'position_id' => $id,
                'state' => $state,
                'label_snapshot' => $labels[$id],
                'unit_snapshot' => $positions[$id]->organizationalUnit?->name,
                'skip_reason' => $reason,
            ];
        };

        if ($from !== null) {
            $add(MemoPartyRole::From, $from->id, 1, MemoPartyState::Done);
        }
        foreach ($to as $i => $id) {
            $add(MemoPartyRole::To, $id, $i + 1, MemoPartyState::Pending);
        }
        foreach ($thru as $i => $id) {
            $add(MemoPartyRole::Thru, $id, $i + 1, MemoPartyState::Pending);
        }
        $sequence = count($thru);
        foreach ($reasons as $id => $reason) {
            $add(MemoPartyRole::Thru, $id, ++$sequence, MemoPartyState::Skipped, $reason);
        }
        foreach ($cc as $i => $id) {
            $add(MemoPartyRole::Cc, $id, $i + 1, MemoPartyState::Pending);
        }

        foreach ($rows as $row) {
            MemoParty::query()->create(['memo_id' => $memo->id, ...$row]);
        }
    }

    /** @return list<int> */
    private function ids(mixed $values): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) $values), fn (int $id) => $id > 0)));
    }

    private function recentlyEditedBy(Memo $memo, MemoActor $actor): bool
    {
        $last = MemoHistoryEntry::query()->where('memo_id', $memo->id)->orderByDesc('sequence')->first();

        return $last !== null
            && in_array($last->event, [MemoEventType::DraftEdited, MemoEventType::Created], true)
            && $last->actor_user_id === $actor->realUser()->id
            && $last->created_at->greaterThan(now()->subMinutes(self::EDIT_EVENT_WINDOW_MINUTES));
    }

    private function assertStatus(Memo $memo, MemoStatus $status): void
    {
        if ($memo->status !== $status) {
            throw ValidationException::withMessages(['memo' => "This memo is {$memo->status->label()}; the action is no longer available."]);
        }
    }

    private function actingIn(MemoActor $actor, ?Position $position): ?Position
    {
        return $position !== null && $actor->isActingIn($position->id) ? $position : null;
    }

    public function category(?int $id): ?MemoCategory
    {
        return $id === null ? null : MemoCategory::query()->where('active', true)->find($id);
    }
}
