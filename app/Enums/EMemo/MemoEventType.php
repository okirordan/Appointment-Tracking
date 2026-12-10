<?php

namespace App\Enums\EMemo;

/** Every event written to the append-only memo history (FR-11.2). */
enum MemoEventType: string
{
    case Created = 'created';
    case DraftEdited = 'draft_edited';
    case SentForReview = 'sent_for_review';
    case ReturnedToDrafter = 'returned_to_drafter';
    case ThruSkipped = 'thru_skipped';
    case Signed = 'signed';
    case Dispatched = 'dispatched';
    case Resubmitted = 'resubmitted';
    case Opened = 'opened';
    case Endorsed = 'endorsed';
    case EnteredGateway = 'entered_gateway';
    case PlacedBeforePrincipal = 'placed_before_principal';
    case AdviceSought = 'advice_sought';
    case AdviceReturned = 'advice_returned';
    case FlaggedUrgent = 'flagged_urgent';
    case Minuted = 'minuted';
    case MessagePosted = 'message_posted';
    case QueryPosted = 'query_posted';
    case QueryAnswered = 'query_answered';
    case ClockPaused = 'clock_paused';
    case ClockResumed = 'clock_resumed';
    case TaskCreated = 'task_created';
    case TaskFeedback = 'task_feedback';
    case BringUpSet = 'bring_up_set';
    case BringUpFired = 'bring_up_fired';
    case BringUpCancelled = 'bring_up_cancelled';
    case AttachmentAdded = 'attachment_added';
    case AttachmentDownloaded = 'attachment_downloaded';
    case Forwarded = 'forwarded';
    case Returned = 'returned';
    case Recalled = 'recalled';
    case TagChanged = 'tag_changed';
    case Escalated = 'escalated';
    case Acknowledged = 'acknowledged';
    case DecisionRecorded = 'decision_recorded';
    case Filed = 'filed';
    case Printed = 'printed';
    case Closed = 'closed';
    case ReturnedToOriginator = 'returned_to_originator';
    case ReceivedByOriginator = 'received_by_originator';
    case ClarificationRequested = 'clarification_requested';
    case ClarificationGiven = 'clarification_given';
    case ClarificationWithdrawn = 'clarification_withdrawn';
    case Reopened = 'reopened';
    case ScannedIn = 'scanned_in';
    case MarkedForDisposal = 'marked_for_disposal';
    case ReleasedFromDisposal = 'released_from_disposal';
    case Disposed = 'disposed';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /**
     * The actions shown in a memo's History: where it came from, who it went
     * to, what was said and how it ended. Everything else (opening, printing,
     * edits, downloads, clocks, filing) is still recorded but not listed.
     *
     * @return list<string>
     */
    public static function keyValues(): array
    {
        return array_map(fn (self $event) => $event->value, [
            self::Created, self::ScannedIn, self::SentForReview, self::ReturnedToDrafter,
            self::Dispatched, self::Resubmitted, self::Recalled,
            self::Endorsed, self::Forwarded, self::Returned, self::ThruSkipped, self::PlacedBeforePrincipal,
            self::Minuted, self::MessagePosted, self::QueryPosted, self::QueryAnswered, self::AdviceSought, self::AdviceReturned,
            self::ClarificationRequested, self::ClarificationGiven, self::ClarificationWithdrawn,
            self::TaskCreated, self::TaskFeedback,
            self::DecisionRecorded, self::Closed, self::ReceivedByOriginator, self::Reopened, self::Disposed,
        ]);
    }

    /** Events that are also written to the system audit log. */
    public function isSecurityRelevant(): bool
    {
        return in_array($this, [
            self::Signed, self::Dispatched, self::Resubmitted, self::AttachmentDownloaded, self::DecisionRecorded,
            self::Printed, self::Recalled, self::Reopened, self::Disposed, self::ThruSkipped,
        ], true);
    }
}
