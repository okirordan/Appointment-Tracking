<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoParty;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acknowledgements (FR-6.4). Each office a circular is addressed to, and
 * each recipient of a memo that asks for acknowledgement, confirms receipt
 * once for the office. The sender sees coverage: who has and who has not.
 */
class MemoCircularService
{
    public function __construct(private MemoHistory $history) {}

    public function asksForAcknowledgement(Memo $memo): bool
    {
        return $memo->type === MemoType::Circular || $memo->require_acknowledgement;
    }

    /** Offices the actor may still acknowledge for. */
    public function pendingFor(Memo $memo, MemoActor $actor)
    {
        return $memo->parties()
            ->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Cc->value])
            ->whereIn('state', [MemoPartyState::Current->value, MemoPartyState::Done->value])
            ->whereNull('acknowledged_at')
            ->whereIn('position_id', $actor->positionIds() ?: [0])
            ->orderBy('role')->orderBy('sequence')->with('position');
    }

    public function acknowledge(Memo $memo, MemoActor $actor): int
    {
        return DB::transaction(function () use ($memo, $actor) {
            $memo = Memo::query()->lockForUpdate()->findOrFail($memo->id);
            if (! $this->asksForAcknowledgement($memo) || ! $memo->isDispatched() || ! $memo->status->isOpen()) {
                throw ValidationException::withMessages(['memo' => 'This memo does not ask for acknowledgement.']);
            }
            $parties = $this->pendingFor($memo, $actor)->get();
            if ($parties->isEmpty()) {
                throw ValidationException::withMessages(['memo' => 'Your office has already acknowledged this memo, or it was not addressed to your office.']);
            }

            foreach ($parties as $party) {
                $updated = MemoParty::query()->whereKey($party->id)->whereNull('acknowledged_at')->update([
                    'acknowledged_at' => now(),
                    'acknowledged_by_user_id' => $actor->realUser()->id,
                    'acknowledged_on_behalf_of_user_id' => $actor->isDelegateSession() ? $actor->user->id : null,
                    // Information-only circulars need nothing more from the office.
                    'state' => $memo->type === MemoType::Circular && $memo->action_required !== MemoAction::ForAction
                        ? MemoPartyState::Done->value : $party->state->value,
                ]);
                if ($updated === 1) {
                    $position = $party->position;
                    $this->history->record($memo, MemoEventType::Acknowledged, $actor->user, ['office' => $party->label_snapshot], $position,
                        $position !== null && $actor->isActingIn($position->id) ? $position : null);
                }
            }

            return $parties->count();
        });
    }

    /**
     * Coverage for the sender's report.
     *
     * @return array{addressed: int, acknowledged: int, pending: int, percent: int, offices: list<array{office: string, role: string, acknowledged: bool, by: ?string, when: ?string}>}
     */
    public function coverage(Memo $memo): array
    {
        $parties = $memo->parties()->whereIn('role', [MemoPartyRole::To->value, MemoPartyRole::Cc->value])
            ->where('state', '!=', MemoPartyState::Skipped->value)
            ->with('acknowledgedBy')->orderBy('role', 'desc')->orderBy('sequence')->get();
        $done = $parties->whereNotNull('acknowledged_at')->count();
        $tz = config('ememo.timezone');

        return [
            'addressed' => $parties->count(),
            'acknowledged' => $done,
            'pending' => $parties->count() - $done,
            'percent' => $parties->isEmpty() ? 0 : (int) floor($done * 100 / $parties->count()),
            'offices' => $parties->map(fn (MemoParty $party) => [
                'office' => $party->label_snapshot,
                'role' => $party->role === MemoPartyRole::Cc ? 'Cc' : 'To',
                'acknowledged' => $party->acknowledged_at !== null,
                'by' => $party->acknowledgedBy?->full_name,
                'when' => $party->acknowledged_at?->timezone($tz)->format('j M Y, H:i'),
            ])->values()->all(),
        ];
    }
}
