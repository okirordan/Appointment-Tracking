<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Exceptions\EMemo\MemoConflictException;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoParty;
use App\Models\EMemo\MemoRead;
use App\Models\EMemo\MemoVersion;
use App\Models\Position;
use App\Models\SubjectFile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a memo along its route (E2, E3): sign and dispatch, Thru
 * endorsements, delivery through a gateway or straight to the addressed
 * offices, return for correction, forward and recall. Every step writes the
 * memo history and opens or closes the matching clocks.
 */
class MemoDispatchService
{
    /** Parties whose first opening blocks a recall (FR-3.6). */
    private const RECIPIENT_ROLES = [
        MemoPartyRole::To, MemoPartyRole::Thru, MemoPartyRole::Cc, MemoPartyRole::Forwardee,
        MemoPartyRole::Minutee, MemoPartyRole::Adviser,
    ];

    public function __construct(
        private MemoDraftService $drafts,
        private MemoSigningService $signing,
        private MemoReferenceService $references,
        private MemoRoutingService $routing,
        private MemoClockService $clocks,
        private MemoHistory $history,
        private MemoOfficeDirectory $offices,
        private EMemoSettings $settings,
        private MemoFilingService $filing,
        private MemoSpecimenService $specimens,
        private MemoEndorsementService $endorsements,
        private MemoPersonalOrigin $personal,
    ) {}

    /**
     * Sign and dispatch (FR-2.1–2.3). The one-time code is checked first, with
     * throttling; then, in one transaction, the code is used up, the reference
     * issued, the signature applied, the text locked and the memo routed.
     */
    public function dispatch(Memo $memo, MemoActor $actor, string $credential, ?int $lockVersion = null, ?string $ip = null): Memo
    {
        // Before the code is checked, so a refused session never uses up the officer's attempts.
        $this->specimens->assertMaySign($actor->realUser());
        $useCode = $this->signing->reauthenticate($actor->realUser(), $memo, $credential, $ip);

        return DB::transaction(function () use ($memo, $actor, $lockVersion, $useCode) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            if (! $useCode()) {
                throw ValidationException::withMessages(['credential' => 'That code has already been used. Ask for a new one.']);
            }
            if ($memo->status === MemoStatus::Returned) {
                return $this->resubmit($memo, $actor, $lockVersion);
            }
            if (! $memo->status->isPreDispatch()) {
                throw ValidationException::withMessages(['memo' => 'This memo has already been submitted.']);
            }
            if ($lockVersion !== null && $lockVersion !== $memo->lock_version) {
                throw new MemoConflictException($memo);
            }
            $this->drafts->assertComplete($memo);

            $signer = $this->signing->signatoryFor($actor, $memo);
            if ($signer === null) {
                throw new AuthorizationException('You may not sign for this office.');
            }
            // The originator's specimen signature goes on the FROM line.
            $this->specimens->require($actor->realUser());

            // DATE and REF are issued once, now, on the originator's first submission.
            $reference = $this->references->issue($memo);
            $memo->forceFill([
                ...$this->originator($memo),
                'version' => 1,
                'last_submitted_at' => now(),
                'signed_by_user_id' => $signer['signed_by']->id,
                'signed_for_user_id' => $signer['signed_for']?->id,
                'signature_id' => $signer['signature']?->id,
                'signature_mode' => $signer['mode'],
                'signature_method' => $this->signing->method(),
                'signed_at' => now(),
                'dispatched_at' => now(),
                'lock_version' => $memo->lock_version + 1,
            ])->save();
            $memo->forceFill(['search_text' => $this->searchText($memo)])->save();
            $this->settleRoute($memo);

            $this->clocks->complete($memo, [MemoClockKind::Review], outcome: 'signed');
            $signatory = $memo->signatoryPosition;
            $actingIn = $this->actingIn($actor, $signatory);
            $this->history->record($memo, MemoEventType::Signed, $actor->user, ['mode' => $signer['mode'], 'method' => $this->signing->method()], $signatory, $actingIn);
            $this->history->record($memo, MemoEventType::Dispatched, $actor->user, ['reference' => $reference, 'version' => 1], $signatory, $actingIn);
            $this->saveVersion($memo, $actor);

            // A subject file chosen in the draft gives the memo its folio now, if the file is still open.
            if ($memo->subject_file_id !== null && $memo->folio_number === null) {
                $file = SubjectFile::query()->whereKey($memo->subject_file_id)->where('status', 'open')
                    ->when(! $memo->confidential, fn ($files) => $files->where('confidential', false))->first();
                if ($file !== null) {
                    $this->filing->file($memo, $file, $actor);
                } else {
                    $memo->forceFill(['subject_file_id' => null])->save();
                }
            }

            foreach ($memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', MemoPartyState::Skipped->value)->with('position')->get() as $skipped) {
                $this->history->record($memo, MemoEventType::ThruSkipped, $actor->user, ['office' => $skipped->label_snapshot, 'reason' => $skipped->skip_reason], $skipped->position);
            }

            // Copied offices receive the memo on dispatch.
            $memo->parties()->where('role', MemoPartyRole::Cc->value)->update(['state' => MemoPartyState::Current->value, 'reached_at' => now(), 'current_since' => now()]);

            $this->advance($memo, $actor);

            return $memo->refresh();
        });
    }

    /** FR-8.5: a paper memo Records scanned in continues from here like any other. Call it inside the scan-in transaction. */
    public function receivePaper(Memo $memo, MemoActor $actor): void
    {
        $memo->forceFill(['dispatched_at' => now(), 'last_submitted_at' => now(), 'version' => 1])->save();
        $memo->forceFill(['search_text' => $this->searchText($memo)])->save();
        $this->settleRoute($memo);
        $this->saveVersion($memo, $actor);
        $this->advance($memo, $actor);
    }

    /**
     * Fixed on submission: the Thru officers in climbing order (a draft may be
     * older than the rule, or a post may have changed rank since), and on TO
     * and THRU the officers who hold those offices now, whoever holds them later.
     */
    private function settleRoute(Memo $memo): void
    {
        $thru = $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', '!=', MemoPartyState::Skipped->value)->whereNotNull('position_id')->orderBy('sequence')->get()->keyBy('position_id');
        $to = $memo->parties()->where('role', MemoPartyRole::To->value)->whereNotNull('position_id')->pluck('position_id')->map(fn ($id) => (int) $id)->all();
        foreach ($this->routing->climbingOrder($memo->originPosition, $to, $thru->keys()->map(fn ($id) => (int) $id)->all(), $memo->type) as $index => $id) {
            $thru[$id]->forceFill(['sequence' => $index + 1])->save();
        }

        $parties = $memo->parties()->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Thru->value])->with('position')->get()->whereNotNull('position');
        $officers = $this->offices->officersFor($parties->pluck('position')->unique('id')->values());
        foreach ($parties as $party) {
            $party->forceFill(['officer_snapshot' => mb_substr($officers[$party->position_id], 0, 255)])->save();
        }
    }

    /**
     * FR-3.3, Comment & forward: the current Thru officer minutes, signs and
     * dates the memo, and it moves to the next officer in the chain (or on to
     * the addressee). Only then can the next officer open it.
     */
    public function endorse(Memo $memo, MemoActor $actor, ?string $note = null): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $note) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $party = $this->currentThru($memo);
            if ($memo->status !== MemoStatus::AtThru || $party === null || ! $actor->holds($party->position_id)) {
                throw ValidationException::withMessages(['memo' => 'This memo is not waiting for your endorsement.']);
            }
            $this->specimens->require($actor->realUser());

            $party->forceFill(['state' => MemoPartyState::Done])->save();
            $this->clocks->complete($memo, [MemoClockKind::Thru], $party->position_id, 'endorsed');
            $this->history->record($memo, MemoEventType::Endorsed, $actor->user, array_filter(['note' => $note]), $party->position, $this->actingIn($actor, $party->position));
            $this->advance($memo, $actor);
            $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::Forwarded, $note, $this->holderLabel($memo));

            return $memo->refresh();
        });
    }

    /**
     * Return with a comment: to the officer before the actor in the chain, or
     * straight to the originator to revise and resubmit. The minute trail
     * records the return and its reason.
     *
     * @param  'originator'|'previous'  $to
     */
    public function returnForCorrection(Memo $memo, MemoActor $actor, string $reason, string $to = 'originator'): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $reason, $to) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $party = $this->actionableParty($memo, $actor);
            if ($party === null) {
                throw ValidationException::withMessages(['memo' => 'Only the office currently holding the memo can return it.']);
            }
            $this->specimens->require($actor->realUser());

            $previous = $to === 'previous' ? $this->previousStop($memo, $party) : null;
            if ($to === 'previous' && $previous === null) {
                throw ValidationException::withMessages(['to' => 'There is no officer before you in the chain. Return it to the originator instead.']);
            }
            if ($previous !== null) {
                return $this->returnToPrevious($memo, $actor, $party, $previous, $reason);
            }

            // Coming down, the memo goes straight to the originator, not back through each officer below.
            $memo->parties()->where('state', MemoPartyState::Returned->value)->where('id', '!=', $party->id)
                ->update(['state' => MemoPartyState::Done->value]);
            $party->forceFill(['state' => MemoPartyState::Returned])->save();
            $memo->forceFill(['status' => MemoStatus::Returned, 'lock_version' => $memo->lock_version + 1])->save();
            $this->clocks->complete($memo, outcome: 'returned');
            $this->history->record($memo, MemoEventType::Returned, $actor->user, ['reason' => $reason, 'version' => (int) $memo->version], $party->position, $this->actingIn($actor, $party->position));
            $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::Returned, $reason, $this->originLabel($memo));

            return $memo;
        });
    }

    /**
     * The officer before this one in the chain, who held the memo last: the
     * previous Thru officer, or for the addressee the last Thru officer.
     * Null when the memo came straight from the originator.
     */
    public function previousStop(Memo $memo, MemoParty $party): ?MemoParty
    {
        // reorder: the relation sorts first to last, and the last one is wanted.
        $thru = $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', MemoPartyState::Done->value)
            ->whereNotNull('reached_at')->with('position')->reorder('sequence', 'desc');

        return match ($party->role) {
            MemoPartyRole::Thru => $thru->where('sequence', '<', $party->sequence)->first(),
            MemoPartyRole::To => $thru->first(),
            default => null,
        };
    }

    /**
     * Where the actor may send the memo back to, for the Return dialog.
     *
     * @return array{previous: ?string, originator: string}|null
     */
    public function returnTargets(Memo $memo, MemoActor $actor): ?array
    {
        $party = $this->actionableParty($memo, $actor);
        if ($party === null) {
            return null;
        }

        return [
            'previous' => $this->previousStop($memo, $party)?->label_snapshot,
            'originator' => $this->originLabel($memo),
        ];
    }

    private function returnToPrevious(Memo $memo, MemoActor $actor, MemoParty $party, MemoParty $previous, string $reason): Memo
    {
        if ($party->role === MemoPartyRole::To) {
            // Every addressed office gives the memo back; it reaches them again once it is forwarded.
            $memo->parties()->where('role', MemoPartyRole::To->value)->where('state', MemoPartyState::Current->value)
                ->update(['state' => MemoPartyState::Pending->value]);
        } else {
            $party->forceFill(['state' => MemoPartyState::Pending])->save();
        }
        $this->clocks->complete($memo, outcome: 'returned');

        $previous->forceFill(['state' => MemoPartyState::Current])->save();
        $memo->forceFill(['status' => MemoStatus::AtThru, 'lock_version' => $memo->lock_version + 1])->save();
        $this->clocks->start($memo, MemoClockKind::Thru, party: $previous);
        $this->history->record($memo, MemoEventType::Returned, $actor->user, ['reason' => $reason, 'to' => $previous->label_snapshot, 'version' => (int) $memo->version], $party->position, $this->actingIn($actor, $party->position));
        $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::Returned, $reason, $previous->label_snapshot);

        return $memo->refresh();
    }

    /**
     * The originator resubmits a returned memo after revising it. DATE and
     * REF stay as first issued; the version goes up and its text is kept.
     * By default it resumes at the officer who returned it (a setting turns
     * this off, to start again from the first Thru officer).
     */
    private function resubmit(Memo $memo, MemoActor $actor, ?int $lockVersion): Memo
    {
        if ($lockVersion !== null && $lockVersion !== $memo->lock_version) {
            throw new MemoConflictException($memo);
        }
        $this->drafts->assertComplete($memo);
        $this->specimens->require($actor->realUser());

        $returner = $memo->parties()->where('state', MemoPartyState::Returned->value)
            ->whereIn('role', [MemoPartyRole::Thru->value, MemoPartyRole::To->value, MemoPartyRole::Forwardee->value])
            ->reorder('updated_at', 'desc')->orderByDesc('id')->with('position')->first();
        $resume = $this->settings->resumeAtReturner();
        $version = (int) $memo->version + 1;

        $memo->forceFill(['version' => $version, 'last_submitted_at' => now(), 'lock_version' => $memo->lock_version + 1])->save();
        $this->saveVersion($memo, $actor);

        $thru = $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', '!=', MemoPartyState::Skipped->value)->orderBy('sequence')->get();
        foreach ($thru as $stop) {
            $keepDone = $resume && ($returner === null || $returner->role !== MemoPartyRole::Thru || $stop->sequence < $returner->sequence);
            $stop->forceFill(['state' => $keepDone ? MemoPartyState::Done : MemoPartyState::Pending])->save();
        }

        $origin = $memo->originPosition;
        $resumesAt = match (true) {
            ! $resume => $thru->first()?->label_snapshot ?? 'the addressee',
            $returner === null => 'the gateway',
            default => $returner->label_snapshot,
        };
        $this->history->record($memo, MemoEventType::Resubmitted, $actor->user, ['version' => $version, 'resumes_at' => $resumesAt], $origin, $this->actingIn($actor, $origin));
        $this->endorsements->record($memo, $actor, null, MemoEndorsementAction::Resubmitted, "Revised and resubmitted as version {$version}.", $resumesAt, $origin);

        if ($resume && $returner?->role === MemoPartyRole::Forwardee) {
            $returner->forceFill(['state' => MemoPartyState::Current])->save();
            $memo->forceFill(['status' => MemoStatus::WithHolder])->save();
            $this->clocks->start($memo, MemoClockKind::Holder, party: $returner);

            return $memo->refresh();
        }

        $memo->parties()->where('role', MemoPartyRole::To->value)->update(['state' => MemoPartyState::Pending->value]);
        if ($resume && $returner?->role === MemoPartyRole::To) {
            // It had passed every Thru officer (and any gateway): straight back to the addressee.
            $this->deliver($memo);
        } else {
            $this->advance($memo, $actor);
        }

        return $memo->refresh();
    }

    /** Keep the text of the version just submitted (append-only). */
    private function saveVersion(Memo $memo, MemoActor $actor): void
    {
        MemoVersion::query()->create([
            'memo_id' => $memo->id,
            'version' => (int) $memo->version,
            'subject' => $memo->subject,
            'body_html' => $memo->body_html,
            'attachment_names' => $memo->attachments()->whereNull('message_id')->pluck('original_name')->all(),
            'submitted_by_user_id' => $actor->realUser()->id,
            'submitted_by_name' => $actor->realUser()->full_name,
            'submitted_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * FROM on the address block: who wrote the memo (the principal, when a
     * delegate drafted it), their rank and their office, as at submission.
     *
     * @return array{originator_name: ?string, originator_rank: ?string, originator_abbreviation: ?string, originator_office: ?string}
     */
    private function originator(Memo $memo): array
    {
        $author = User::query()->find($memo->authorId());
        $line = $this->personal->line($memo, $author);

        return [
            'originator_name' => $author?->full_name,
            'originator_rank' => $line['rank'],
            'originator_abbreviation' => MemoShortTitle::for($line['rank'], $memo->origin_label),
            'originator_office' => $line['office'],
        ];
    }

    /** Send the memo on to another office, which gets its own clock. Attachments go with it. */
    public function forward(Memo $memo, MemoActor $actor, Position $to, ?string $note = null): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $to, $note) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            $party = $this->actionableParty($memo, $actor);
            if ($party === null || $party->role === MemoPartyRole::Thru) {
                throw ValidationException::withMessages(['memo' => 'Only an addressed office holding the memo can forward it.']);
            }
            if (! $to->active) {
                throw ValidationException::withMessages(['position_id' => 'That office is no longer active.']);
            }
            $this->specimens->require($actor->realUser());
            $already = $memo->parties()->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Forwardee->value])
                ->where('position_id', $to->id)->whereIn('state', [MemoPartyState::Current->value, MemoPartyState::Pending->value])->exists();
            if ($already) {
                throw ValidationException::withMessages(['position_id' => 'That office already holds this memo.']);
            }

            $forwardee = MemoParty::query()->create([
                'memo_id' => $memo->id,
                'role' => MemoPartyRole::Forwardee,
                'sequence' => (int) $memo->parties()->where('role', MemoPartyRole::Forwardee->value)->max('sequence') + 1,
                'position_id' => $to->id,
                'state' => MemoPartyState::Current,
                'label_snapshot' => $this->offices->label($to),
                'unit_snapshot' => $to->organizationalUnit?->name,
            ]);
            $this->clocks->start($memo, MemoClockKind::Holder, party: $forwardee);
            $this->history->record($memo, MemoEventType::Forwarded, $actor->user, array_filter(['to' => $forwardee->label_snapshot, 'note' => $note]), $party->position, $this->actingIn($actor, $party->position));
            $this->endorsements->record($memo, $actor, $party, MemoEndorsementAction::Forwarded, $note, $forwardee->label_snapshot);

            return $memo->refresh();
        });
    }

    /** FR-3.6: the sender may recall a dispatched memo until any recipient opens it. */
    public function recall(Memo $memo, MemoActor $actor, string $reason): Memo
    {
        return DB::transaction(function () use ($memo, $actor, $reason) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            if (! $memo->isDispatched() || ! $memo->status->isOpen()) {
                throw ValidationException::withMessages(['memo' => 'Only an open, dispatched memo can be recalled.']);
            }

            $opened = $memo->parties()
                ->whereIn('role', array_map(fn (MemoPartyRole $role) => $role->value, self::RECIPIENT_ROLES))
                ->whereNotNull('first_opened_at')
                ->orderBy('first_opened_at')
                ->first();
            if ($opened !== null) {
                $when = $opened->first_opened_at->timezone(config('ememo.timezone'))->format('j M Y, H:i');
                throw ValidationException::withMessages(['memo' => "Recall is no longer possible: {$opened->label_snapshot} opened the memo on {$when}."]);
            }

            $memo->forceFill(['status' => MemoStatus::Recalled, 'lock_version' => $memo->lock_version + 1])->save();
            $memo->parties()->whereIn('state', [MemoPartyState::Current->value, MemoPartyState::Pending->value])
                ->where('role', '!=', MemoPartyRole::From->value)
                ->update(['state' => MemoPartyState::Returned->value]);
            $memo->clarifications()->whereNull('ended_at')->update(['ended_at' => now(), 'outcome' => 'recalled']);
            $this->clocks->complete($memo, outcome: 'recalled');
            $origin = $memo->originPosition;
            $this->history->record($memo, MemoEventType::Recalled, $actor->user, ['reason' => $reason], $origin, $this->actingIn($actor, $origin));

            return $memo;
        });
    }

    /**
     * Record that the actor opened the memo: a read receipt for the person and
     * an "opened" entry the first time each recipient office opens it.
     */
    public function markOpened(Memo $memo, MemoActor $actor): void
    {
        if (! $memo->isDispatched()) {
            return;
        }

        $reader = $actor->user;
        $read = MemoRead::query()->firstOrNew(['memo_id' => $memo->id, 'user_id' => $reader->id]);
        $read->first_read_at ??= now();
        $read->last_read_at = now();
        $read->save();

        $parties = $memo->parties()
            ->whereIn('role', array_map(fn (MemoPartyRole $role) => $role->value, self::RECIPIENT_ROLES))
            ->whereIn('state', [MemoPartyState::Current->value, MemoPartyState::Done->value])
            ->whereNull('first_opened_at')
            ->where(fn ($query) => $query->whereIn('position_id', $actor->positionIds())->orWhere('user_id', $reader->id))
            ->with('position')
            ->get();

        foreach ($parties as $party) {
            $updated = MemoParty::query()->whereKey($party->id)->whereNull('first_opened_at')
                ->update(['first_opened_at' => now(), 'first_opened_by_user_id' => $actor->realUser()->id]);
            if ($updated === 1) {
                $this->history->record($memo, MemoEventType::Opened, $reader, ['office' => $party->label_snapshot], $party->position, $this->actingIn($actor, $party->position));
            }
        }
    }

    /**
     * Move to the next stop: the next pending Thru office, else the gateway,
     * else the addressed offices.
     */
    private function advance(Memo $memo, MemoActor $actor): void
    {
        $next = $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', MemoPartyState::Pending->value)
            ->orderBy('sequence')->with('position')->first();
        if ($next !== null) {
            $next->forceFill(['state' => MemoPartyState::Current])->save();
            $memo->forceFill(['status' => MemoStatus::AtThru])->save();
            $this->clocks->start($memo, MemoClockKind::Thru, party: $next);

            return;
        }

        $toIds = $memo->parties()->where('role', MemoPartyRole::To->value)->orderBy('sequence')->pluck('position_id')->filter()->map(fn ($id) => (int) $id)->all();
        $gateway = $this->routing->gatewayFor($toIds, $memo->confidential);
        if ($gateway !== null) {
            $memo->forceFill(['status' => MemoStatus::AtGateway])->save();
            $this->clocks->start($memo, MemoClockKind::Gateway, unit: $gateway->gatewayUnit);
            $this->history->record($memo, MemoEventType::EnteredGateway, $actor->user, ['gateway' => $gateway->gatewayUnit->name]);

            return;
        }

        $this->deliver($memo);
    }

    /** The addressed offices receive the memo, each with its own clock. */
    public function deliver(Memo $memo): void
    {
        $status = match (true) {
            $memo->type === MemoType::Circular => MemoStatus::Acknowledging,
            $memo->action_required === MemoAction::ForApproval => MemoStatus::ForDecision,
            default => MemoStatus::WithHolder,
        };
        $memo->forceFill(['status' => $status])->save();

        $clocked = $memo->type !== MemoType::Circular || $memo->action_required === MemoAction::ForAction;
        // The sender's due date, if still ahead, replaces the priority's turnaround for the addressee.
        $requestedDue = null;
        if ($memo->requested_due_on !== null) {
            [, $end] = $this->settings->officeHours();
            $requestedDue = CarbonImmutable::parse($memo->requested_due_on->format('Y-m-d'), config('ememo.timezone'))->startOfDay()->addMinutes($end)->setTimezone(config('app.timezone'));
            $requestedDue = $requestedDue->isFuture() ? $requestedDue : null;
        }
        foreach ($memo->parties()->where('role', MemoPartyRole::To->value)->orderBy('sequence')->get() as $party) {
            $party->forceFill(['state' => MemoPartyState::Current])->save();
            if ($clocked) {
                $requestedDue !== null
                    ? $this->clocks->startUntil($memo, MemoClockKind::Holder, $requestedDue, party: $party)
                    : $this->clocks->start($memo, MemoClockKind::Holder, party: $party);
            }
        }
    }

    /** Who holds the memo now, in words: the next Thru officer, the gateway or the addressee. */
    private function holderLabel(Memo $memo): string
    {
        return match ($memo->status) {
            MemoStatus::AtThru => (string) $this->currentThru($memo)?->label_snapshot,
            MemoStatus::AtGateway => 'the gateway',
            default => $memo->parties()->where('role', MemoPartyRole::To->value)->orderBy('sequence')->pluck('label_snapshot')->implode(', ') ?: 'the addressee',
        };
    }

    private function originLabel(Memo $memo): string
    {
        return $memo->originLabel();
    }

    private function currentThru(Memo $memo): ?MemoParty
    {
        return $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', MemoPartyState::Current->value)
            ->orderBy('sequence')->with('position')->first();
    }

    /** The party through which the actor currently holds the memo (Thru office, addressee or forwardee). */
    public function actionableParty(Memo $memo, MemoActor $actor): ?MemoParty
    {
        if ($memo->status === MemoStatus::AtThru) {
            $party = $this->currentThru($memo);

            return $party !== null && $actor->holds($party->position_id) ? $party : null;
        }
        if (! in_array($memo->status, [MemoStatus::WithHolder, MemoStatus::Minuted, MemoStatus::ForDecision, MemoStatus::Acknowledging], true)) {
            return null;
        }

        return $memo->parties()
            ->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Forwardee->value])
            ->where('state', MemoPartyState::Current->value)
            ->whereIn('position_id', $actor->positionIds())
            ->orderBy('role')->orderBy('sequence')->with('position')->first();
    }

    private function searchText(Memo $memo): string
    {
        $labels = $memo->parties()->pluck('label_snapshot')->implode(' ');

        return mb_substr(implode("\n", array_filter([$memo->reference, $memo->subject, $memo->origin_label, $labels, $memo->body_text])), 0, 60000);
    }

    private function actingIn(MemoActor $actor, ?Position $position): ?Position
    {
        return $position !== null && $actor->isActingIn($position->id) ? $position : null;
    }
}
