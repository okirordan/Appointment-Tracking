<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\Position;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\AuditLogger;
use App\Services\DelegatedRecordingService;
use App\Services\ImpersonationService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Writes and verifies the append-only memo history (FR-11.2).
 *
 * Each entry takes the next per-memo sequence number (unique in the
 * database) and stores hash = sha256(previous hash + canonical entry), so
 * any later change, deletion or insertion breaks the chain and is reported
 * by verify(). While a delegate acts for a principal, the entry names the
 * delegate as actor and the principal as "on behalf of", like AuditLogger.
 */
class MemoHistory
{
    public function __construct(
        private DelegatedRecordingService $delegation,
        private AuditLogger $audit,
        private MemoOfficeDirectory $offices,
        private ImpersonationService $support,
    ) {}

    /**
     * @param  array<string, mixed>  $metadata  context for the entry; never secrets
     * @param  Position|null  $position  the office the action concerns (e.g. the Thru office endorsing)
     * @param  Position|null  $actingIn  set when the actor acts in this office under an acting appointment
     */
    public function record(
        Memo $memo,
        MemoEventType $event,
        ?User $actor = null,
        array $metadata = [],
        ?Position $position = null,
        ?Position $actingIn = null,
    ): MemoHistoryEntry {
        $request = request();
        $onBehalfOf = null;
        $delegate = $request?->hasSession() ? $this->delegation->delegate($request) : null;
        $auditActor = $actor;
        // Printing or downloading through Login As is the Super Admin's doing, not the officer's.
        $operator = $this->support->operator($request);
        if ($operator !== null && $actor !== null && $actor->id === $request->user()?->id) {
            $metadata['note'] = "Through Login As, viewing as {$actor->full_name}";
            $actor = $operator;
        } elseif ($delegate !== null && ($actor === null || $actor->id === $request->user()?->id)) {
            $onBehalfOf = $request->user();
            $actor = $delegate;
        }

        $actorName = $actor?->full_name ?? 'System';
        $actingLabel = $actingIn === null ? null : "by {$actorName}, acting {$this->offices->label($actingIn)}";

        // Section 4 of the workflow: every entry names the officer's post and the memo version.
        if ($actor !== null && ! array_key_exists('post', $metadata)) {
            $post = $actingIn ?? ($position !== null && UserPosition::query()->current()->where('user_id', $actor->id)->where('position_id', $position->id)->exists()
                ? $position
                : UserPosition::query()->current()->where('user_id', $actor->id)->with('position')->orderByDesc('is_primary')->orderBy('is_acting')->first()?->position);
            $metadata['post'] = mb_substr((string) ($post?->title ?? $actor->officialTitle()), 0, 255);
        }
        if (! array_key_exists('version', $metadata) && (int) $memo->version > 0) {
            $metadata['version'] = (int) $memo->version;
        }

        $entry = DB::transaction(function () use ($memo, $event, $actor, $actorName, $onBehalfOf, $metadata, $position, $actingIn, $actingLabel, $request) {
            // Increment first so the memo row lock orders concurrent writers.
            DB::table('memos')->where('id', $memo->id)->increment('history_count');
            $sequence = (int) DB::table('memos')->where('id', $memo->id)->value('history_count');
            $previous = $sequence > 1
                ? MemoHistoryEntry::query()->where('memo_id', $memo->id)->where('sequence', $sequence - 1)->value('hash')
                : null;

            $attributes = [
                'memo_id' => $memo->id,
                'sequence' => $sequence,
                'event' => $event->value,
                'actor_user_id' => $actor?->id,
                'actor_name_snapshot' => mb_substr($actorName, 0, 255),
                'on_behalf_of_user_id' => $onBehalfOf?->id,
                'on_behalf_of_name_snapshot' => $onBehalfOf === null ? null : mb_substr($onBehalfOf->full_name, 0, 255),
                'acting_position_id' => $actingIn?->id,
                'acting_label' => $actingLabel === null ? null : mb_substr($actingLabel, 0, 255),
                'position_id' => $position?->id,
                'metadata' => $metadata === [] ? null : $metadata,
                'ip_address' => $request?->ip(),
                'created_at' => now()->startOfSecond(),
                'prev_hash' => $previous,
            ];
            $attributes['hash'] = self::hash($attributes, $previous);

            return MemoHistoryEntry::create($attributes);
        });

        $memo->history_count = $entry->sequence;
        app(MemoNotifier::class)->onEvent($memo, $event, $position?->id);
        if (! in_array($event, MemoSearchIndexer::IGNORED_EVENTS, true)) {
            app(MemoSearchIndexer::class)->index($memo);
        }

        if ($event->isSecurityRelevant()) {
            $this->audit->log('ememo', "{$event->label()}: memo ".($memo->reference ?? "#{$memo->id}"), $auditActor, 'Memo', $memo->id, [
                'event' => $event->value,
                'sequence' => $entry->sequence,
            ]);
        }

        return $entry;
    }

    /**
     * Check the whole chain for one memo.
     *
     * @return array{valid: bool, entries: int, broken_at: ?int, reason: ?string}
     */
    public function verify(Memo $memo): array
    {
        $previous = null;
        $expected = 1;
        $count = 0;
        foreach (MemoHistoryEntry::query()->where('memo_id', $memo->id)->orderBy('sequence')->cursor() as $entry) {
            $count++;
            if ($entry->sequence !== $expected) {
                return ['valid' => false, 'entries' => $count, 'broken_at' => $expected, 'reason' => 'An entry is missing.'];
            }
            $attributes = $entry->getAttributes();
            $attributes['metadata'] = $entry->metadata;
            $attributes['created_at'] = $entry->created_at;
            if ($entry->prev_hash !== $previous || ! hash_equals(self::hash($attributes, $previous), (string) $entry->hash)) {
                return ['valid' => false, 'entries' => $count, 'broken_at' => $entry->sequence, 'reason' => 'An entry was changed.'];
            }
            $previous = $entry->hash;
            $expected++;
        }

        $recorded = (int) DB::table('memos')->where('id', $memo->id)->value('history_count');
        if ($recorded !== $count) {
            return ['valid' => false, 'entries' => $count, 'broken_at' => $count + 1, 'reason' => 'The memo records more entries than exist.'];
        }

        return ['valid' => true, 'entries' => $count, 'broken_at' => null, 'reason' => null];
    }

    /** @param array<string, mixed> $attributes */
    public static function hash(array $attributes, ?string $previous): string
    {
        $createdAt = $attributes['created_at'];
        $metadata = $attributes['metadata'] ?? null;
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        $canonical = [
            'memo_id' => (int) $attributes['memo_id'],
            'sequence' => (int) $attributes['sequence'],
            'event' => (string) $attributes['event'],
            'actor_user_id' => self::nullableInt($attributes['actor_user_id'] ?? null),
            'actor_name_snapshot' => (string) $attributes['actor_name_snapshot'],
            'on_behalf_of_user_id' => self::nullableInt($attributes['on_behalf_of_user_id'] ?? null),
            'on_behalf_of_name_snapshot' => $attributes['on_behalf_of_name_snapshot'] ?? null,
            'acting_position_id' => self::nullableInt($attributes['acting_position_id'] ?? null),
            'acting_label' => $attributes['acting_label'] ?? null,
            'position_id' => self::nullableInt($attributes['position_id'] ?? null),
            'metadata' => self::sortKeys($metadata),
            'ip_address' => $attributes['ip_address'] ?? null,
            'created_at' => $createdAt instanceof CarbonInterface ? $createdAt->format('Y-m-d H:i:s') : (string) $createdAt,
        ];

        return hash('sha256', ($previous ?? '').'|'.json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
