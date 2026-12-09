<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps `memos.search_text` current for full-text search (FR-10.2): the
 * subject, reference, sender, body, messages everyone on the memo can read,
 * and attachment names. Direct messages are left out, so searching never
 * reveals what only one office was told. Who may see a memo at all is still
 * decided by MemoVisibility on every search.
 */
class MemoSearchIndexer
{
    /** Events that change nothing a search could find. */
    public const IGNORED_EVENTS = [
        MemoEventType::Opened, MemoEventType::AttachmentDownloaded, MemoEventType::Printed,
        MemoEventType::TagChanged, MemoEventType::Escalated, MemoEventType::ClockPaused, MemoEventType::ClockResumed,
        MemoEventType::BringUpSet, MemoEventType::BringUpFired, MemoEventType::BringUpCancelled, MemoEventType::Acknowledged,
    ];

    private const MAX_LENGTH = 60000;

    public function index(Memo $memo): void
    {
        $messages = MemoMessage::query()->where('memo_id', $memo->id)->where('audience', 'all')->orderBy('id')->pluck('body');
        $attachments = MemoAttachment::query()->where('memo_id', $memo->id)->pluck('original_name');
        $fresh = DB::table('memos')->where('id', $memo->id)->first(['subject', 'reference', 'origin_label', 'body_text']);
        if ($fresh === null) {
            return;
        }

        $text = collect([$fresh->reference, $fresh->subject, $fresh->origin_label, $fresh->body_text, ...$messages, ...$attachments])
            ->filter()->map(fn ($part) => trim(preg_replace('/\s+/u', ' ', strip_tags((string) $part)) ?? ''))->implode("\n");

        DB::table('memos')->where('id', $memo->id)->update(['search_text' => mb_substr($text, 0, self::MAX_LENGTH)]);
    }

    /**
     * Match a search term against the index, falling back to the subject,
     * reference and sender for memos not yet indexed.
     *
     * @param  Builder<Memo>  $query
     * @return Builder<Memo>
     */
    public function apply(Builder $query, string $term): Builder
    {
        $term = mb_substr(trim(preg_replace('/\s+/u', ' ', $term) ?? $term), 0, 100);
        if ($term === '') {
            return $query;
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
        $tokens = array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($term)) ?: [],
            fn (string $token) => mb_strlen($token) >= 3,
        )));

        return $query->where(function (Builder $match) use ($like, $tokens, $query) {
            $match->where('memos.subject', 'like', $like)
                ->orWhere('memos.reference', 'like', $like)
                ->orWhere('memos.origin_label', 'like', $like);
            if ($query->getConnection()->getDriverName() === 'mysql' && $tokens !== []) {
                $match->orWhereFullText('memos.search_text', implode(' ', array_map(fn (string $token) => '+'.$token.'*', $tokens)), ['mode' => 'boolean']);
            } else {
                $match->orWhere('memos.search_text', 'like', $like);
            }
        });
    }

    /** Rebuild the index for every memo; returns how many were indexed. */
    public function reindexAll(): int
    {
        $count = 0;
        Memo::query()->select('id')->chunkById(200, function ($memos) use (&$count) {
            foreach ($memos as $memo) {
                $this->index($memo);
                $count++;
            }
        });

        return $count;
    }
}
