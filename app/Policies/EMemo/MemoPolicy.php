<?php

namespace App\Policies\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\Task;
use App\Models\User;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoCircularService;
use App\Services\EMemo\MemoClarificationService;
use App\Services\EMemo\MemoDecisionService;
use App\Services\EMemo\MemoGatewayService;
use App\Services\EMemo\MemoLifecycleService;
use App\Services\EMemo\MemoMinuteService;
use App\Services\EMemo\MemoParticipation;
use App\Services\EMemo\MemoSigningService;
use App\Services\EMemo\MemoThreadService;
use App\Services\EMemo\MemoVisibility;
use App\Services\ImpersonationService;

/**
 * Server-side e-Memo rules. Hiding a button is never enough: every route
 * and service action checks these abilities. Delegate sessions are narrowed
 * by the delegation scopes: "draft" to prepare memos and "dispatch_for" to
 * sign and move memos for the principal.
 */
class MemoPolicy
{
    /** What a Super Admin may still do while logged in as an officer: look. */
    private const VIEW_ONLY_ABILITIES = ['viewAny', 'view', 'viewHistory', 'viewCoverage', 'print', 'downloadAttachment', 'viewRegistry', 'viewReports'];

    public function __construct(
        private MemoActorResolver $actors,
        private MemoVisibility $visibility,
        private MemoSigningService $signing,
        private MemoParticipation $participation,
        private MemoMinuteService $minutes,
        private MemoDecisionService $decisions,
        private MemoGatewayService $gateway,
        private MemoCircularService $circulars,
        private MemoLifecycleService $lifecycle,
        private ImpersonationService $support,
        private MemoClarificationService $clarifications,
    ) {}

    /** The whole module is unavailable while the feature switch is off, and view-only during Login As. */
    public function before(User $user, string $ability): ?bool
    {
        if (! config('ememo.enabled')) {
            return false;
        }

        return $this->support->active() && ! in_array($ability, self::VIEW_ONLY_ABILITIES, true) ? false : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->actor($user)->canView();
    }

    public function view(User $user, Memo $memo): bool
    {
        return $this->visibility->allows($memo, $this->actor($user));
    }

    /** Anyone who uses e-Memo writes memos: from an office they hold, or as themselves. Delegates need the draft scope. */
    public function create(User $user): bool
    {
        $actor = $this->actor($user);

        return $actor->canView() && $actor->hasScope('draft');
    }

    /**
     * BR-07: only a holder of an addressed (To) office records the decision on
     * a For-approval memo, once. A delegate acting for the principal and a
     * gateway PA never may. An officer formally appointed to act in the
     * office holds it, so may decide.
     */
    public function decide(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);
        if ($actor->isDelegateSession() || ! $memo->action_required->requiresDecision()) {
            return false;
        }
        if (! $memo->isDispatched() || ! $memo->status->isOpen() || $memo->status === MemoStatus::Clarification || $memo->decisions()->where('decision_for', 'addressee')->exists()) {
            return false;
        }
        if (! $this->view($user, $memo)) {
            return false;
        }

        // The memo must have reached the office: not while it waits at Thru or the gateway.
        return $this->decisions->deciderParty($memo, $actor) !== null;
    }

    /** FR-6.5: the Office of the PS records the Minister's decision on a submission. */
    public function recordMinisterDecision(User $user, Memo $memo): bool
    {
        return $this->view($user, $memo) && $this->decisions->mayRecordForMinister($memo, $this->actor($user));
    }

    /** FR-4.1–4.5: gateway handlers place, seek advice on, return or flag a memo waiting at their gateway. */
    public function handleGateway(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $actor->canView() && $this->view($user, $memo) && $this->gateway->clockFor($memo, $actor) !== null;
    }

    /** FR-6.4: an addressed (or copied) office confirms receipt, once. */
    public function acknowledge(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $this->mayMove($actor) && $this->view($user, $memo) && $this->circulars->asksForAcknowledgement($memo)
            && $memo->isDispatched() && $memo->status->isOpen() && $this->circulars->pendingFor($memo, $actor)->exists();
    }

    /** Acknowledgement coverage is for the sending office and Records. */
    public function viewCoverage(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);
        if (! $this->view($user, $memo) || ! $this->circulars->asksForAcknowledgement($memo) || ! $memo->isDispatched()) {
            return false;
        }

        return $actor->holds($memo->origin_position_id) || $actor->holds($memo->signatory_position_id)
            || $this->participation->isPersonalAuthor($memo, $actor) || $actor->registry;
    }

    /** E11: the holding office closes; the policy does not check blockers, the service explains them. */
    public function close(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $this->mayMove($actor) && $this->view($user, $memo) && $this->lifecycle->closingParty($memo, $actor) !== null;
    }

    /** The originator confirms they received the closed memo, which completes it. */
    public function receive(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->status === MemoStatus::ClosedReturned && $this->mayMove($actor) && $this->isOriginator($actor, $memo);
    }

    /** The officer holding the memo asks one who has already acted on it. */
    public function requestClarification(User $user, Memo $memo): bool
    {
        return $this->returnForCorrection($user, $memo) && $this->clarifications->targets($memo, $this->actor($user))->isNotEmpty();
    }

    public function replyClarification(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->status === MemoStatus::Clarification && $this->mayMove($actor) && $this->view($user, $memo) && $this->clarifications->mayReply($memo, $actor);
    }

    public function withdrawClarification(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->status === MemoStatus::Clarification && $this->mayMove($actor) && $this->clarifications->mayWithdraw($memo, $actor);
    }

    /** BR-10. */
    public function reopen(User $user, Memo $memo): bool
    {
        return $this->view($user, $memo) && $this->lifecycle->mayReopen($memo, $this->actor($user));
    }

    /** Edit a draft: the drafter, or the signatory office while it reviews. */
    public function update(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);
        if (! $actor->canView() || ! $actor->hasScope('draft')) {
            return false;
        }

        return match ($memo->status) {
            MemoStatus::Draft => $this->isDrafter($actor, $memo),
            MemoStatus::UnderReview => $actor->holds($memo->signatory_position_id),
            // A returned memo comes straight back to its originator to revise and resubmit.
            MemoStatus::Returned => $this->isOriginator($actor, $memo),
            default => false,
        };
    }

    public function discard(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->status === MemoStatus::Draft && $actor->canView() && $actor->hasScope('draft') && $this->isDrafter($actor, $memo);
    }

    /** FR-1.4: a drafter who does not hold the signatory office sends it for review. */
    public function sendForReview(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->signatory_position_id !== null && $this->discard($user, $memo) && ! $actor->holds($memo->signatory_position_id);
    }

    public function returnToDrafter(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->status === MemoStatus::UnderReview && $actor->canView() && $actor->hasScope('draft')
            && $actor->holds($memo->signatory_position_id);
    }

    /**
     * Submit: the originator signs and submits their own memo. A returned
     * memo is resubmitted the same way, keeping its reference and date.
     */
    public function dispatch(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);
        if ($memo->status === MemoStatus::Returned) {
            return $this->isOriginator($actor, $memo) && $actor->hasScope('draft') && $this->signing->signatoryFor($actor, $memo) !== null;
        }
        if (! $memo->status->isPreDispatch()) {
            return false;
        }
        if ($memo->status === MemoStatus::Draft && ! $this->isDrafter($actor, $memo) && ! $actor->holds($memo->signatory_position_id)) {
            return false;
        }

        return $this->signing->signatoryFor($actor, $memo) !== null;
    }

    /** FR-3.3: the office at the current Thru stop endorses. */
    public function endorse(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->status === MemoStatus::AtThru && $this->mayMove($actor)
            && $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', MemoPartyState::Current->value)
                ->whereIn('position_id', $actor->positionIds())->exists();
    }

    /** Return for correction: the current Thru office, or an addressed office holding the memo. */
    public function returnForCorrection(User $user, Memo $memo): bool
    {
        return $this->endorse($user, $memo) || $this->holdsAsAddressee($this->actor($user), $memo);
    }

    public function forward(User $user, Memo $memo): bool
    {
        return $this->holdsAsAddressee($this->actor($user), $memo);
    }

    /** FR-3.6: the sending office, while the memo is open. Whether anyone opened it is checked on recall. */
    public function recall(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);
        if (! $memo->isDispatched() || ! $memo->status->isOpen() || ! $this->mayMove($actor)) {
            return false;
        }

        return $actor->holds($memo->origin_position_id) || $actor->holds($memo->signatory_position_id)
            || $this->participation->isPersonalAuthor($memo, $actor) || $memo->signed_by_user_id === $actor->realUser()->id;
    }

    /** A recalled memo is corrected in a new draft (a returned one is revised and resubmitted instead). */
    public function copyToDraft(User $user, Memo $memo): bool
    {
        if ($memo->status !== MemoStatus::Recalled || ! $this->create($user)) {
            return false;
        }
        $actor = $this->actor($user);

        return $this->isDrafter($actor, $memo) || $actor->holds($memo->origin_position_id) || $actor->holds($memo->signatory_position_id);
    }

    public function print(User $user, Memo $memo): bool
    {
        return $this->view($user, $memo);
    }

    /**
     * FR-5.2: offices the memo has reached write in its thread until it is
     * closed. Copied offices only comment, and only when the sender invited
     * comments; the kind is checked again when the message is posted.
     */
    public function postMessage(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);
        if (! $memo->isDispatched() || ! $memo->status->isOpen() || ! $this->mayMove($actor) || ! $this->view($user, $memo)) {
            return false;
        }
        $seats = $this->participation->seats($memo, $actor);

        return $seats->contains(fn (array $seat) => $seat['role'] !== MemoPartyRole::Cc)
            || ($memo->allow_cc_comment && $seats->isNotEmpty());
    }

    /** FR-5.1: the holding office, or an officer or office it was minuted to. */
    public function minute(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $this->mayMove($actor) && $this->view($user, $memo) && $this->minutes->minutingSeat($memo, $actor) !== null;
    }

    /** FR-5.3: whoever may minute may also create a linked ATS assignment, if their account creates assignments. */
    public function createTask(User $user, Memo $memo): bool
    {
        return $this->minute($user, $memo) && $user->can('create', Task::class);
    }

    /**
     * The holder files an open memo on a subject file, which gives it a folio
     * (prototype "Link subject file", FR-8.2). Once it has a folio only Records
     * may move it.
     */
    public function linkSubjectFile(User $user, Memo $memo): bool
    {
        return $memo->folio_number === null && $this->minute($user, $memo);
    }

    /** E8: look at the registry desk, the register, the subject files and retention. Never in a delegate session. */
    public function viewRegistry(User $user): bool
    {
        $actor = $this->actor($user);

        return $actor->registry && $actor->canView();
    }

    /** E12: e-Memo settings. Administrators only, never through a delegate session, never during Login As. */
    public function administer(User $user): bool
    {
        return $this->actor($user)->admin;
    }

    /** §12: reports within the viewer's scope; confidential memos appear as counts only. */
    public function viewReports(User $user): bool
    {
        $actor = $this->actor($user);

        return ! $actor->isDelegateSession() && $actor->usesEMemo && $user->can('ememo.reports');
    }

    /** Excel and PDF exports of a report, audited. Refused during Login As. */
    public function exportReports(User $user): bool
    {
        return $this->viewReports($user) && $user->can('ememo.reports.export');
    }

    /** E8: scan in paper memos and keep the subject files and retention classes. Refused during Login As. */
    public function registry(User $user): bool
    {
        return $this->viewRegistry($user);
    }

    /** FR-8.3: Records files any issued memo it may see, and may move one that is filed. Confidential memos are filed by their holder. */
    public function fileInRegistry(User $user, Memo $memo): bool
    {
        return $this->registry($user) && ! $memo->confidential && $memo->isDispatched() && $memo->status !== MemoStatus::Recalled
            && $memo->disposal_list_id === null && $memo->disposed_at === null;
    }

    /** FR-5.5: anyone the memo has reached may set it aside until a date. */
    public function bringUp(User $user, Memo $memo): bool
    {
        $actor = $this->actor($user);

        return $memo->isDispatched() && $memo->status->isOpen() && $this->mayMove($actor) && $this->view($user, $memo)
            && $this->participation->seats($memo, $actor)->isNotEmpty();
    }

    /** Flags are personal reminders on memos the person can open. */
    public function flag(User $user, Memo $memo): bool
    {
        return $this->view($user, $memo);
    }

    /** Attachments are authorised on every download, through the memo. */
    public function downloadAttachment(User $user, Memo $memo, MemoAttachment $attachment): bool
    {
        if ($attachment->memo_id !== $memo->id || $attachment->deleted_at !== null || ! $this->view($user, $memo)) {
            return false;
        }
        // A file posted with a direct message is only for the people who can read that message.
        if ($attachment->message_id !== null) {
            return app(MemoThreadService::class)->visibleQuery($memo, $this->actor($user))->whereKey($attachment->message_id)->exists();
        }

        return true;
    }

    /** The memo history is visible to anyone who can open the memo. */
    public function viewHistory(User $user, Memo $memo): bool
    {
        return $this->view($user, $memo);
    }

    /** Nobody edits or deletes a memo history entry, administrators included. */
    public function changeHistory(User $user, Memo $memo): bool
    {
        return false;
    }

    private function actor(User $user): MemoActor
    {
        return $this->actors->for($user);
    }

    /** The originator: who wrote it, or a holder of the office it is from. */
    private function isOriginator(MemoActor $actor, Memo $memo): bool
    {
        return $actor->canView() && $this->participation->isOriginator($memo, $actor);
    }

    private function isDrafter(MemoActor $actor, Memo $memo): bool
    {
        return $this->participation->isDrafter($memo, $actor);
    }

    /** Moving a memo for someone else needs the "dispatch for" scope in a delegate session. */
    private function mayMove(MemoActor $actor): bool
    {
        return $actor->canView() && $actor->hasScope('dispatch_for');
    }

    private function holdsAsAddressee(MemoActor $actor, Memo $memo): bool
    {
        if (! in_array($memo->status, [MemoStatus::WithHolder, MemoStatus::Minuted, MemoStatus::ForDecision, MemoStatus::Acknowledging], true) || ! $this->mayMove($actor)) {
            return false;
        }

        return $memo->parties()
            ->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Forwardee->value])
            ->where('state', MemoPartyState::Current->value)
            ->whereIn('position_id', $actor->positionIds())
            ->exists();
    }
}
