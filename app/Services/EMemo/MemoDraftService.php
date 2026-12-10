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
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\EMemo\MemoParty;
use App\Models\Position;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Drafting (E1): create and autosave drafts, keep the address block and
 * the originator's chosen Thru chain in order, attachments, and revising a
 * returned memo before it is resubmitted.
 */
class MemoDraftService
{
    /** How long one officer's run of edits counts as a single "edited" history entry. */
    private const EDIT_EVENT_WINDOW_MINUTES = 15;

    public function __construct(
        private MemoSanitizer $sanitizer,
        private MemoRoutingService $routing,
        private MemoReportingLine $line,
        private MemoOfficeDirectory $offices,
        private MemoHistory $history,
        private MemoClockService $clocks,
        private EMemoSettings $settings,
        private MemoSigningService $signing,
        private MemoPersonalOrigin $personal,
    ) {}

    /**
     * Offices the actor may write a memo from: only offices they hold. The
     * originator is the author and signs their own memo on submission; it
     * then moves up the chain of Thru officers they choose (no officer
     * reviews or signs it on their behalf). Their substantive post comes
     * first, then any office they are formally acting in. Someone who holds
     * none writes as themselves (MemoPersonalOrigin).
     *
     * @return list<int>
     */
    public function fromOfficeIds(MemoActor $actor): array
    {
        $ordered = [...$actor->substantivePositionIds, ...$actor->actingPositionIds];
        if ($ordered === []) {
            return [];
        }
        $active = Position::query()->whereIn('id', $ordered)->where('active', true)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter($ordered, fn ($id) => in_array((int) $id, $active, true))));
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
                if (! $memo->status->isPreDispatch() && $memo->status !== MemoStatus::Returned) {
                    throw ValidationException::withMessages(['memo' => 'This memo has been submitted and can no longer be edited.']);
                }
                if ($lockVersion !== null && $lockVersion !== $memo->lock_version) {
                    throw new MemoConflictException($memo);
                }
                if ($memo->status === MemoStatus::Returned) {
                    return $this->revise($memo, $actor, $data);
                }
            }

            $from = isset($data['from_position_id']) ? Position::query()->where('active', true)->find($data['from_position_id']) : null;
            if ($from === null && $creating) {
                $from = Position::query()->whereIn('id', $actor->positionIds())->where('active', true)->orderBy('hierarchy_level')->first();
            }
            $author = $creating ? $actor->user : User::query()->find($memo->authorId());
            $personal = $from === null && $author?->id === $actor->user->id && $this->fromOfficeIds($actor) === [];
            if ($from !== null && ! in_array($from->id, $this->fromOfficeIds($actor), true)) {
                throw ValidationException::withMessages(['from_position_id' => 'You can only write a memo from an office you hold.']);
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
                'custom_type' => $type === MemoType::Custom ? (mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($data['custom_type'] ?? ''))), 0, 60) ?: null) : null,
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
                $attributes += $this->officeAttributes($from);
            } elseif ($personal) {
                $attributes += $this->personal->attributes($author);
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
                $memo->unsetRelations();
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
     * A returned memo is revised by its originator before resubmission. Only
     * the text changes: the route, addressees, type and confidentiality stay
     * as submitted, so the memo can resume where it was returned. Its
     * reference and date stay too; resubmission records a new version.
     *
     * @param  array<string, mixed>  $data
     */
    private function revise(Memo $memo, MemoActor $actor, array $data): Memo
    {
        $body = $this->sanitizer->clean($data['body_html'] ?? $memo->body_html);
        $memo->fill([
            'subject' => mb_substr(trim((string) ($data['subject'] ?? $memo->subject)), 0, 250),
            'requested_due_on' => array_key_exists('requested_due_on', $data) ? $data['requested_due_on'] : $memo->requested_due_on,
            'body_html' => $body,
            'body_text' => $this->sanitizer->text($body),
        ]);
        $memo->lock_version++;
        $memo->save();
        if (! $this->recentlyEditedBy($memo, $actor)) {
            $this->history->record($memo, MemoEventType::DraftEdited, $actor->user, ['revising' => true, 'version' => (int) $memo->version]);
        }

        return $memo->refresh();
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

        // No office is fine for someone who holds none: the memo is from them personally.
        if ($memo->origin_position_id === null && $memo->origin_label === null) {
            $errors['from_position_id'] = 'Choose the office this memo is from.';
        }
        if ($memo->type === MemoType::Custom && blank($memo->custom_type)) {
            $errors['custom_type'] = 'Enter the memo type.';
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
        $required = $this->routing->required($from, $to, $memo->category, $memo->type);
        // Thru 1 is the writer's immediate senior. The route of a returned memo is settled, and is not checked again.
        $first = $memo->status->isPreDispatch() && array_diff($active, array_keys($required)) !== [] ? $this->routing->firstThru($from, $to) : null;
        if ($first !== null && Position::query()->whereIn('id', $active)->get()->doesntContain(fn (Position $thru) => $this->routing->canBeFirst($thru, $first))) {
            $errors['thru'] = 'Thru 1 must be your immediate senior, '.$this->offices->officersFor(collect([$first['position']]))[$first['position']->id].'. Add them to the Thru officers.';
        }
        foreach ($required as $id => $source) {
            if (! in_array($id, $active, true)) {
                $errors['thru'] = $source === 'submission'
                    ? 'A submission must go through PS/ES (FR-6.5).'
                    : 'This category requires its Thru offices; they cannot be removed.';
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
            // The copy is from whoever makes it: an office they hold, or themselves if they hold none.
            $offices = $this->fromOfficeIds($actor);
            $from = Position::query()->find(in_array($source->origin_position_id, $offices, true) ? $source->origin_position_id : ($offices[0] ?? null));
            $memo = new Memo([
                ...$source->only([
                    'type', 'custom_type', 'category_id', 'letterhead_id', 'template_id', 'priority', 'action_required', 'confidential',
                    'allow_cc_comment', 'require_acknowledgement', 'subject', 'body_html', 'body_text', 'subject_file_id',
                ]),
                ...($from === null ? $this->personal->attributes($actor->user) : $this->officeAttributes($from)),
                'status' => MemoStatus::Draft,
                'parent_memo_id' => $source->id,
                'created_by_user_id' => $actor->realUser()->id,
                'created_on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
            ]);
            $memo->save();

            $this->addFrom($memo, $from);
            foreach ($source->parties->whereIn('role', [MemoPartyRole::To, MemoPartyRole::Thru, MemoPartyRole::Cc]) as $party) {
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
        if (! $memo->status->isPreDispatch() && $memo->status !== MemoStatus::Returned) {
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
        $thru = $this->routing->climbingOrder($from, $to, array_values(array_diff($thru, [...$exclude, ...$to])), $memo->type);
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

        $this->addFrom($memo, $from);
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

    /** @return array<string, int|string|null> */
    private function officeAttributes(Position $from): array
    {
        return [
            'origin_position_id' => $from->id,
            'signatory_position_id' => $from->id,
            'origin_unit_id' => $from->organizational_unit_id,
            'origin_department_id' => $from->organizationalUnit?->department_id,
            'origin_label' => $this->offices->label($from),
        ];
    }

    /** FROM on the address block: the office, or the person when they hold none. */
    private function addFrom(Memo $memo, ?Position $from): void
    {
        if ($from === null && ($memo->origin_label === null || $memo->authorId() === null)) {
            return;
        }
        MemoParty::query()->create([
            'memo_id' => $memo->id,
            'role' => MemoPartyRole::From,
            'sequence' => 1,
            'position_id' => $from?->id,
            'user_id' => $from === null ? $memo->authorId() : null,
            'state' => MemoPartyState::Done,
            'label_snapshot' => $from === null ? $memo->origin_label : $this->offices->label($from),
            'unit_snapshot' => $from === null ? $memo->originUnit?->name : $from->organizationalUnit?->name,
        ]);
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
