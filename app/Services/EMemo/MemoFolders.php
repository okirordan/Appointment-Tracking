<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoTag;
use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Memo folders (FR-10.1). Every folder is a query over memos the actor may
 * see (MemoVisibility), so confidential memos never appear to anyone who is
 * not a party. Rows are built from eager-loaded data: the number of queries
 * does not grow with the number of memos listed.
 */
class MemoFolders
{
    /** key => [label, hint, primary] */
    public const FOLDERS = [
        'gateway' => ['Gateway queue', 'Memos waiting at your gateway to be placed before the principal, sent for advice or returned.', true],
        'decision' => ['For my decision', 'For-approval memos waiting for your office’s decision.', true],
        'inbox' => ['Inbox', 'Memos addressed, forwarded or minuted to your offices, and your own memos that came back to you. They stay here after you read, answer or close them.', true],
        'pending' => ['Needs my action', 'Memos with a clock running for your office, oldest deadline first.', true],
        'thru' => ['To endorse (Thru)', 'Memos waiting for your office to endorse them and send them on.', true],
        'sent' => ['Sent', 'Memos your offices have dispatched.', true],
        'drafts' => ['Drafts', 'Your drafts and drafts waiting for your review.', true],
        'copied' => ['Copied to me', 'Memos copied to your offices for information, and the outcome of memos that passed through them.', false],
        'minuted' => ['Minuted out', 'Open memos you have minuted to others.', false],
        'bu' => ['Bring-up', 'Items return to Needs my action on the date you set.', false],
        'acting' => ['Acting for', 'Open memos for the offices you are acting in.', false],
        'flagged' => ['Flagged', 'Memos you flagged to keep an eye on.', false],
        'closed' => ['Closed', 'Closed memos for your offices.', false],
    ];

    /** Folders that show a count in the folder rail. */
    private const COUNTED = ['gateway', 'decision', 'inbox', 'pending', 'thru', 'drafts'];

    /** Folders whose rail count turns red when a memo in them is overdue. */
    private const URGENT = ['inbox', 'pending', 'decision', 'gateway'];

    public const PER_PAGE = 25;

    /** Folders where a memo that came back to the actor counts as new. */
    private const NEWS = ['inbox', 'copied', 'pending'];

    /** Folders that list memos as they arrived in the actor's offices. */
    private const RECEIVED = ['inbox', 'thru', 'pending', 'copied', 'decision', 'gateway', 'acting'];

    public function __construct(private MemoVisibility $visibility, private MemoOfficeDirectory $offices) {}

    public static function exists(string $folder): bool
    {
        return array_key_exists($folder, self::FOLDERS);
    }

    /**
     * Memos in a folder, before filters and ordering.
     *
     * @return Builder<Memo>
     */
    public function query(string $folder, MemoActor $actor): Builder
    {
        $query = $this->visibility->apply(Memo::query(), $actor);
        $positions = $actor->positionIds() ?: [0];
        $userIds = array_values(array_unique([$actor->user->id, $actor->realUser()->id]));
        $userId = $actor->user->id;
        $today = CarbonImmutable::now(config('ememo.timezone'))->toDateString();

        $partyIn = fn (array $roles, array $states) => fn (QueryBuilder $parties) => $parties->selectRaw('1')->from('memo_parties')
            ->whereColumn('memo_parties.memo_id', 'memos.id')
            ->whereIn('memo_parties.role', array_map(fn (MemoPartyRole $role) => $role->value, $roles))
            ->whereIn('memo_parties.state', array_map(fn (MemoPartyState $state) => $state->value, $states))
            ->where(fn (QueryBuilder $who) => $who->whereIn('memo_parties.position_id', $positions)->orWhere('memo_parties.user_id', $userId));
        $reached = [MemoPartyState::Current, MemoPartyState::Done];
        $mine = fn (Builder $origin) => $origin->whereIn('memos.origin_position_id', $positions)
            ->orWhereIn('memos.created_by_user_id', $userIds)
            ->orWhere('memos.created_on_behalf_of_user_id', $userId);

        return match ($folder) {
            'gateway' => $actor->gatewayUnitIds === [] ? $query->whereRaw('1 = 0') : $query->where(fn (Builder $queue) => $queue
                ->where(fn (Builder $waiting) => $waiting
                    ->where('memos.status', MemoStatus::AtGateway->value)
                    ->whereExists(fn (QueryBuilder $clocks) => $clocks->selectRaw('1')->from('memo_clocks')
                        ->whereColumn('memo_clocks.memo_id', 'memos.id')
                        ->where('memo_clocks.kind', MemoClockKind::Gateway->value)
                        ->whereNull('memo_clocks.completed_at')
                        ->whereIn('memo_clocks.organizational_unit_id', $actor->gatewayUnitIds)))
                // Submissions through the principal waiting for the Minister's decision to be recorded (FR-6.5).
                ->orWhere(fn (Builder $submissions) => $submissions
                    ->where('memos.type', MemoType::Submission->value)
                    ->whereIn('memos.status', [MemoStatus::WithHolder->value, MemoStatus::Minuted->value, MemoStatus::ForDecision->value])
                    ->whereExists(fn (QueryBuilder $thru) => $this->visibility->throughGatewayPrincipal($thru, $actor))
                    ->whereNotExists(fn (QueryBuilder $decisions) => $decisions->selectRaw('1')->from('memo_decisions')
                        ->whereColumn('memo_decisions.memo_id', 'memos.id')
                        ->where('memo_decisions.decision_for', 'minister')))),
            // BR-07: never offered in a delegate session.
            'decision' => $actor->isDelegateSession() ? $query->whereRaw('1 = 0') : $query
                ->where('memos.action_required', MemoAction::ForApproval->value)
                ->whereIn('memos.status', [MemoStatus::WithHolder->value, MemoStatus::Minuted->value, MemoStatus::ForDecision->value])
                ->whereExists($partyIn([MemoPartyRole::To], $reached))
                ->whereNotExists(fn (QueryBuilder $decisions) => $decisions->selectRaw('1')->from('memo_decisions')
                    ->whereColumn('memo_decisions.memo_id', 'memos.id')
                    ->where('memo_decisions.decision_for', 'addressee')),
            // Only the offices held in an acting capacity (FR-7.2).
            'acting' => $actor->actingPositionIds === [] ? $query->whereRaw('1 = 0') : $query->whereNotNull('memos.dispatched_at')
                ->whereNotIn('memos.status', [MemoStatus::Recalled->value, MemoStatus::Closed->value])
                // Closed but not yet received: only the office it came back to still has something to do.
                ->where(fn (Builder $returned) => $returned->where('memos.status', '!=', MemoStatus::ClosedReturned->value)
                    ->orWhereIn('memos.origin_position_id', $actor->actingPositionIds))
                ->whereExists(fn (QueryBuilder $parties) => $parties->selectRaw('1')->from('memo_parties')
                    ->whereColumn('memo_parties.memo_id', 'memos.id')
                    ->whereIn('memo_parties.state', [MemoPartyState::Current->value, MemoPartyState::Done->value])
                    ->whereIn('memo_parties.position_id', $actor->actingPositionIds)),
            // Once a memo has come to the inbox it stays, whatever is done with it. Only a recall takes it away.
            'inbox' => $query->whereNotNull('memos.dispatched_at')
                ->where('memos.status', '!=', MemoStatus::Recalled->value)
                ->where(fn (Builder $inbox) => $inbox
                    ->whereExists(fn (QueryBuilder $parties) => $partyIn([MemoPartyRole::To, MemoPartyRole::Forwardee, MemoPartyRole::Minutee], [...$reached, MemoPartyState::Returned, MemoPartyState::Pending])($parties)
                        ->whereNotNull('memo_parties.reached_at'))
                    // Came back to the originator at some point: closed, or returned for revision.
                    ->orWhere(fn (Builder $back) => $back->where($mine)
                        ->where(fn (Builder $came) => $came->whereNotNull('memos.returned_to_originator_at')
                            ->orWhere('memos.status', MemoStatus::Returned->value)
                            ->orWhereRaw("({$this->cameBackSql()}) is not null")))
                    // Asked for clarification, answered or not.
                    ->orWhereRaw('('.$this->askedSql($actor, false).') is not null')),
            'pending' => $query->whereIn('memos.status', [...MemoStatus::openValues(), MemoStatus::UnderReview->value])
                ->where(fn (Builder $due) => $due
                    ->whereExists(fn (QueryBuilder $clocks) => $clocks->selectRaw('1')->from('memo_clocks')
                        ->whereColumn('memo_clocks.memo_id', 'memos.id')
                        ->whereNull('memo_clocks.completed_at')
                        ->whereNull('memo_clocks.paused_at')
                        ->where(fn (QueryBuilder $who) => $who->whereIn('memo_clocks.position_id', $positions)->orWhere('memo_clocks.user_id', $userId)))
                    // A fired bring-up keeps the memo here until the person opens it again.
                    ->orWhereExists(fn (QueryBuilder $bringUps) => $bringUps->selectRaw('1')->from('memo_bring_ups')
                        ->whereColumn('memo_bring_ups.memo_id', 'memos.id')
                        ->where('memo_bring_ups.user_id', $userId)
                        ->whereNotNull('memo_bring_ups.fired_at')
                        ->whereNotExists(fn (QueryBuilder $reads) => $reads->selectRaw('1')->from('memo_reads')
                            ->whereColumn('memo_reads.memo_id', 'memos.id')
                            ->where('memo_reads.user_id', $userId)
                            ->whereColumn('memo_reads.last_read_at', '>=', 'memo_bring_ups.fired_at'))))
                // Set aside until a later date.
                ->whereNotExists(fn (QueryBuilder $bringUps) => $bringUps->selectRaw('1')->from('memo_bring_ups')
                    ->whereColumn('memo_bring_ups.memo_id', 'memos.id')
                    ->where('memo_bring_ups.user_id', $userId)
                    ->whereNull('memo_bring_ups.fired_at')
                    ->whereNull('memo_bring_ups.cancelled_at')
                    ->whereDate('memo_bring_ups.bring_up_on', '>', $today)),
            'thru' => $query->where('memos.status', MemoStatus::AtThru->value)
                ->whereExists($partyIn([MemoPartyRole::Thru], [MemoPartyState::Current])),
            'copied' => $query->whereNotNull('memos.dispatched_at')->where(fn (Builder $copied) => $copied
                ->whereExists($partyIn([MemoPartyRole::Cc], $reached))
                // Thru officers get the outcome of a memo that passed through them, to read only.
                ->orWhere(fn (Builder $outcome) => $outcome
                    ->whereIn('memos.status', MemoStatus::closedValues())
                    ->whereExists($partyIn([MemoPartyRole::Thru], $reached)))),
            'sent' => $query->whereNotNull('memos.dispatched_at')
                ->where(fn (Builder $mine) => $mine->whereIn('memos.origin_position_id', $positions)
                    ->orWhereIn('memos.created_by_user_id', $userIds)
                    ->orWhere('memos.created_on_behalf_of_user_id', $userId)
                    ->orWhereIn('memos.signed_by_user_id', $userIds)),
            'drafts' => $query->where(fn (Builder $drafts) => $drafts
                ->where(fn (Builder $own) => $own->whereIn('memos.status', [MemoStatus::Draft->value, MemoStatus::UnderReview->value])
                    ->where(fn (Builder $who) => $who->whereIn('memos.created_by_user_id', $userIds)->orWhere('memos.created_on_behalf_of_user_id', $userId)))
                ->orWhere(fn (Builder $review) => $review->where('memos.status', MemoStatus::UnderReview->value)
                    ->whereIn('memos.signatory_position_id', $positions))),
            'minuted' => $query->whereIn('memos.status', MemoStatus::openValues())
                ->whereExists(fn (QueryBuilder $minutes) => $minutes->selectRaw('1')->from('memo_messages')
                    ->whereColumn('memo_messages.memo_id', 'memos.id')
                    ->where('memo_messages.kind', MemoMessageKind::Minute->value)
                    ->where(fn (QueryBuilder $who) => $who->whereIn('memo_messages.author_user_id', $userIds)
                        ->orWhere('memo_messages.on_behalf_of_user_id', $userId)
                        ->orWhereIn('memo_messages.author_position_id', $positions))),
            'bu' => $query->whereExists(fn (QueryBuilder $bringUps) => $bringUps->selectRaw('1')->from('memo_bring_ups')
                ->whereColumn('memo_bring_ups.memo_id', 'memos.id')
                ->where('memo_bring_ups.user_id', $userId)
                ->whereNull('memo_bring_ups.fired_at')
                ->whereNull('memo_bring_ups.cancelled_at')),
            'flagged' => $query->whereExists(fn (QueryBuilder $reads) => $reads->selectRaw('1')->from('memo_reads')
                ->whereColumn('memo_reads.memo_id', 'memos.id')
                ->where('memo_reads.user_id', $userId)
                ->whereNotNull('memo_reads.flagged_at')),
            'closed' => $query->whereIn('memos.status', MemoStatus::closedValues()),
        };
    }

    /** When the actor was last asked for clarification, if they were: the one the memo is waiting for, or any. */
    private function askedSql(MemoActor $actor, bool $open = true): string
    {
        // Integers only, so they are safe in the SQL (it is also used for ordering).
        $positions = implode(',', array_map('intval', $actor->positionIds() ?: [0]));
        $users = implode(',', array_map('intval', [$actor->user->id, $actor->realUser()->id]));

        return 'select max(asked.asked_at) from memo_clarifications as asked where asked.memo_id = memos.id'
            .($open ? ' and asked.ended_at is null' : '')
            ." and (asked.asked_position_id in ({$positions}) or (asked.asked_originator = 1"
            ." and (memos.created_by_user_id in ({$users}) or memos.created_on_behalf_of_user_id = ".(int) $actor->user->id.')))';
    }

    /** When the memo last came back to its originator, not just to an earlier officer in the chain. */
    private function cameBackSql(): string
    {
        return "select max(back.created_at) from memo_events as back where back.memo_id = memos.id and (back.event = 'returned_to_originator'"
            ." or (back.event = 'returned' and json_extract(back.metadata, '$.to') is null))";
    }

    /**
     * When the memo last came back to the actor with something new: closed and
     * returned, returned for revision, or sent to them for clarification. Such
     * a memo is unread again and goes to the top, however old it is.
     */
    private function newsSql(MemoActor $actor, string $folder): string
    {
        if ($folder === 'inbox') {
            // Closed and answered memos stay in the inbox, so a return is news only to the originator it came back to.
            $positions = implode(',', array_map('intval', $actor->positionIds() ?: [0]));
            $users = implode(',', array_map('intval', [$actor->user->id, $actor->realUser()->id]));
            $mine = "(memos.origin_position_id in ({$positions}) or memos.created_by_user_id in ({$users}) or memos.created_on_behalf_of_user_id = ".(int) $actor->user->id.')';

            return "case when {$mine} and memos.status in ('closed_returned', 'closed') and memos.returned_to_originator_at is not null then memos.returned_to_originator_at"
                ." when {$mine} and memos.status = 'returned' then ({$this->cameBackSql()})"
                ." else coalesce(({$this->askedSql($actor, false)}), case when {$mine} then ({$this->cameBackSql()}) end) end";
        }

        return "case when memos.status in ('closed_returned', 'closed') then memos.returned_to_originator_at"
            ." when memos.status = 'returned' then (select max(back.created_at) from memo_events as back where back.memo_id = memos.id and back.event = 'returned')"
            ." when memos.status = 'clarification' then ({$this->askedSql($actor)}) end";
    }

    /**
     * Narrow a folder query by the folder filters (FR-10.4).
     *
     * @param  Builder<Memo>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<Memo>
     */
    public function filter(Builder $query, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            app(MemoSearchIndexer::class)->apply($query, $term);
        }
        if (($tag = MemoTag::tryFrom((string) ($filters['tag'] ?? ''))) !== null) {
            $query->where('memos.current_tag', $tag->value);
        }
        if (($priority = MemoPriority::tryFrom((string) ($filters['priority'] ?? ''))) !== null) {
            $query->where('memos.priority', $priority->value);
        }
        if (($type = MemoType::tryFrom((string) ($filters['type'] ?? ''))) !== null) {
            $query->where('memos.type', $type->value);
        }
        if (($action = MemoAction::tryFrom((string) ($filters['action'] ?? ''))) !== null) {
            $query->where('memos.action_required', $action->value);
        }
        if (! empty($filters['since']) && strtotime((string) $filters['since']) !== false) {
            $query->where('memos.dispatched_at', '>=', CarbonImmutable::parse((string) $filters['since'], config('ememo.timezone'))->startOfDay()->setTimezone(config('app.timezone')));
        }

        return $query;
    }

    /**
     * One page of a folder, with everything the rows need loaded up front.
     *
     * @param  array<string, mixed>  $filters
     */
    public function page(string $folder, MemoActor $actor, array $filters, int $page = 1): LengthAwarePaginator
    {
        $userId = $actor->user->id;
        $positions = $actor->positionIds() ?: [0];
        $query = $this->filter($this->query($folder, $actor), $filters)
            ->select('memos.*')
            ->withCount('attachments')
            ->addSelect([
                'read_at' => DB::table('memo_reads')->select('last_read_at')
                    ->whereColumn('memo_reads.memo_id', 'memos.id')->where('memo_reads.user_id', $userId)->limit(1),
                'flagged_at' => DB::table('memo_reads')->select('flagged_at')
                    ->whereColumn('memo_reads.memo_id', 'memos.id')->where('memo_reads.user_id', $userId)->limit(1),
                'last_message_at' => DB::table('memo_messages')->selectRaw('max(created_at)')
                    ->whereColumn('memo_messages.memo_id', 'memos.id')
                    ->where(fn (QueryBuilder $others) => $others->whereNull('memo_messages.author_user_id')
                        ->orWhereNotIn('memo_messages.author_user_id', [$userId, $actor->realUser()->id])),
                // When the memo reached one of the actor's offices, for "Received" in the lists.
                'reached_me_at' => DB::table('memo_parties')->selectRaw('max(reached_at)')
                    ->whereColumn('memo_parties.memo_id', 'memos.id')
                    ->where(fn (QueryBuilder $who) => $who->whereIn('memo_parties.position_id', $positions)->orWhere('memo_parties.user_id', $userId)),
                'news_at' => DB::query()->selectRaw($this->newsSql($actor, $folder)),
                'bring_up_on' => DB::table('memo_bring_ups')->select('bring_up_on')
                    ->whereColumn('memo_bring_ups.memo_id', 'memos.id')->where('memo_bring_ups.user_id', $userId)
                    ->whereNull('memo_bring_ups.fired_at')->whereNull('memo_bring_ups.cancelled_at')->limit(1),
            ])
            ->with(['openClarification', 'clocks' => fn ($clocks) => $clocks->whereNull('completed_at')->with(['party', 'organizationalUnit'])]);

        match ($folder) {
            'pending', 'gateway', 'decision' => $query->orderByRaw('case when memos.due_at is null then 1 else 0 end')->orderBy('memos.due_at'),
            'drafts' => $query->orderByDesc('memos.updated_at'),
            'bu' => $query->orderBy('bring_up_on'),
            'closed' => $query->orderByDesc('memos.closed_at'),
            'inbox', 'copied' => $query->orderByRaw("coalesce({$this->newsSql($actor, $folder)}, memos.dispatched_at) desc"),
            default => $query->orderByDesc('memos.dispatched_at'),
        };

        return $query->orderByDesc('memos.id')->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
    }

    /** @return array<string, mixed> */
    public function row(Memo $memo, string $folder): array
    {
        $tz = config('ememo.timezone');
        $readAt = $memo->getAttribute('read_at');
        $lastMessage = $memo->getAttribute('last_message_at');
        $news = in_array($folder, self::NEWS, true) ? $memo->getAttribute('news_at') : null;
        $unread = $memo->isDispatched() && ($readAt === null || ($lastMessage !== null && $lastMessage > $readAt) || ($news !== null && $news > $readAt));
        $with = match (true) {
            $memo->openClarification !== null => collect([$memo->openClarification->asked_label]),
            $memo->status === MemoStatus::ClosedReturned => collect([$memo->originLabel()]),
            default => $memo->clocks->map(fn (MemoClock $clock) => $clock->party?->label_snapshot ?? $clock->organizationalUnit?->name)->filter()->unique()->values(),
        };
        $bringUp = $memo->getAttribute('bring_up_on');

        return [
            'uuid' => $memo->uuid,
            'url' => $memo->status === MemoStatus::Draft && $folder === 'drafts' ? route('ememo.drafts.edit', $memo) : route('ememo.show', $memo),
            'reference' => $memo->reference,
            'subject' => $memo->subject !== '' && $memo->subject !== null ? $memo->subject : '(No subject yet)',
            'from' => $memo->origin_label,
            'with' => $with->isEmpty() ? null : $with->implode(', '),
            'type' => $memo->type->label(),
            'status' => ['value' => $memo->status->value, 'label' => $memo->status->label().($memo->openClarification !== null ? " by {$memo->openClarification->asker_label}" : '')],
            'tag' => ['value' => $memo->current_tag->value, 'label' => $memo->current_tag->label()],
            'priority' => ['value' => $memo->priority->value, 'label' => $memo->priority->label()],
            'confidential' => $memo->confidential,
            'attachments' => (int) $memo->getAttribute('attachments_count'),
            'unread' => $unread,
            'flagged' => $memo->getAttribute('flagged_at') !== null,
            'paused' => $memo->clocks->isNotEmpty() && $memo->clocks->every(fn (MemoClock $clock) => $clock->paused_at !== null),
            'date' => ($memo->dispatched_at ?? $memo->updated_at)?->timezone($tz)->format('j M Y, H:i'),
            'when' => $this->when($memo, $folder),
            'due' => $memo->due_at?->timezone($tz)->format('j M Y'),
            'bring_up_on' => $bringUp ? CarbonImmutable::parse($bringUp)->format('j M Y') : null,
            // Whole days since the memo went out, and since the oldest open clock started (who it is waiting on).
            'days' => $memo->dispatched_at === null ? null : (int) $memo->dispatched_at->diffInDays(now()),
            'waiting_days' => ($started = $memo->clocks->min('started_at')) === null ? null : (int) CarbonImmutable::parse($started)->diffInDays(now()),
        ];
    }

    /**
     * The date and time a list shows for a memo, said in words: when it was
     * received in the actor's offices, sent, last saved (drafts) or closed.
     *
     * @return array{label: string, day: string, date: string, time: string, iso: string, ago: string}|null
     */
    public function when(Memo $memo, string $folder): ?array
    {
        $reached = $memo->getAttribute('reached_me_at');
        $news = in_array($folder, self::NEWS, true) ? $memo->getAttribute('news_at') : null;
        [$label, $at] = match (true) {
            $memo->dispatched_at === null || $folder === 'drafts' => ['Saved', $memo->updated_at],
            $news !== null => [
                match (true) {
                    $memo->status === MemoStatus::Clarification => 'Received',
                    $folder === 'copied' => 'Closed',
                    $memo->status->isClosed() || $memo->status === MemoStatus::Returned => 'Returned',
                    default => 'Received',
                },
                CarbonImmutable::parse($news, config('app.timezone')),
            ],
            $folder === 'closed' && $memo->closed_at !== null => ['Closed', $memo->closed_at],
            in_array($folder, self::RECEIVED, true) && $reached !== null => ['Received', CarbonImmutable::parse($reached, config('app.timezone'))],
            default => ['Sent', $memo->dispatched_at],
        };
        if ($at === null) {
            return null;
        }

        $tz = config('ememo.timezone');
        $local = CarbonImmutable::instance($at)->setTimezone($tz);
        $today = CarbonImmutable::now($tz)->startOfDay();
        $date = $local->format('D j M Y');

        return [
            'label' => $label,
            'day' => match (true) {
                $local->isSameDay($today) => 'Today',
                $local->isSameDay($today->subDay()) => 'Yesterday',
                default => $date,
            },
            'date' => $date,
            'time' => $local->format('H:i'),
            'iso' => $local->toIso8601String(),
            'ago' => $local->diffInSeconds(now(), true) < 60 ? 'just now' : $local->diffForHumans(['parts' => 1]),
        ];
    }

    /**
     * The folder rail: every folder with a count for the urgent ones.
     *
     * @return list<array{key: string, label: string, primary: bool, count: ?int, overdue: bool, url: string}>
     */
    public function rail(MemoActor $actor): array
    {
        $rail = [];
        foreach (self::FOLDERS as $key => [$label, , $primary]) {
            if (($key === 'gateway' && $actor->gatewayUnitIds === []) || ($key === 'acting' && $actor->actingPositionIds === [])) {
                continue;
            }
            $count = null;
            $overdue = false;
            if (in_array($key, self::COUNTED, true)) {
                $query = $this->query($key, $actor);
                if ($key === 'inbox') {
                    // Inbox counts unread memos only; one that came back since it was read is unread again.
                    $userId = $actor->user->id;
                    $query->whereNotExists(fn (QueryBuilder $reads) => $reads->selectRaw('1')->from('memo_reads')
                        ->whereColumn('memo_reads.memo_id', 'memos.id')->where('memo_reads.user_id', $userId)
                        ->whereRaw("memo_reads.last_read_at >= coalesce({$this->newsSql($actor, $key)}, memo_reads.last_read_at)"));
                }
                $count = $query->count();
                $overdue = $count > 0 && in_array($key, self::URGENT, true)
                    && (clone $query)->where('memos.current_tag', MemoTag::Red->value)->whereNotIn('memos.status', MemoStatus::closedValues())->exists();
                // For my decision appears only when something is waiting.
                if ($key === 'decision' && $count === 0) {
                    continue;
                }
            }
            $rail[] = ['key' => $key, 'label' => $label, 'primary' => $primary, 'count' => $count, 'overdue' => $overdue, 'url' => route('ememo.folders.show', $key)];
        }

        return $rail;
    }
}
