<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoPartyRole;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoEndorsement;
use App\Models\EMemo\MemoParty;
use App\Models\Position;
use Illuminate\Support\Facades\DB;

/**
 * Minutes on the memo itself, the way officers minute, sign and date a
 * paper memo before passing it on. Each Thru or To officer's action adds
 * one entry with their name and post, their comment, their specimen
 * signature, the action and the time. Entries are append-only.
 */
class MemoEndorsementService
{
    public function __construct(private MemoSpecimenService $specimens, private MemoOfficeDirectory $offices) {}

    /**
     * Write the minute. Call inside the action's transaction, after the
     * specimen check (MemoSpecimenService::require) has passed.
     */
    public function record(
        Memo $memo,
        MemoActor $actor,
        ?MemoParty $party,
        MemoEndorsementAction $action,
        ?string $comment,
        ?string $target = null,
        ?Position $position = null,
    ): MemoEndorsement {
        $officer = $actor->realUser();
        $position ??= $party?->position;
        $title = $party?->label_snapshot ?? ($position !== null ? $this->offices->label($position) : (string) $memo->origin_label);
        if ($position !== null && $actor->isActingIn($position->id)) {
            $title = "Ag. {$title}";
        }

        // One writer per memo at a time: the action already holds the memo row lock.
        $sequence = (int) DB::table('memo_endorsements')->where('memo_id', $memo->id)->max('sequence') + 1;

        return MemoEndorsement::query()->create([
            'memo_id' => $memo->id,
            'sequence' => $sequence,
            'party_id' => $party?->id,
            'role' => $party?->role ?? MemoPartyRole::From,
            'position_id' => $position?->id,
            'officer_user_id' => $officer->id,
            'on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
            'officer_name' => mb_substr((string) $officer->full_name, 0, 255),
            'officer_title' => mb_substr($title, 0, 255),
            'action' => $action,
            'comment' => $comment !== null && trim($comment) !== '' ? trim($comment) : null,
            'target_label' => $target !== null ? mb_substr($target, 0, 255) : null,
            'signature_id' => $this->specimens->active($officer)?->id,
            'memo_version' => max(1, (int) $memo->version),
            'created_at' => now(),
        ]);
    }
}
