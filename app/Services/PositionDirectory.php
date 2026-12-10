<?php

namespace App\Services;

use App\Models\Position;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoShortTitle;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The one way to ask who an officer is, officially, and who holds a post.
 * It reads the post and its dated appointments; nothing is worked out from
 * the words of a title or kept against the person.
 */
class PositionDirectory
{
    /**
     * @param  Position|null  $in  the post they are acting in, when that is the capacity they are writing in
     * @return array{user_id: int, position_id: ?int, name: string, title: string, abbreviation: ?string, office: ?string, department: ?string, acting: bool}
     */
    public function officer(User $user, ?Position $in = null): array
    {
        $own = $user->currentPositionAssignment()->with('position.organizationalUnit.department')->first()?->position;
        $other = $in !== null && $in->id !== $own?->id;
        // Someone may hold a second post in their own right, and then they are not acting in it.
        $acting = $other && $this->holders($in)->doesntContain('user_id', $user->id);
        $post = $other ? $in->loadMissing('organizationalUnit.department') : $own;
        $title = $other ? ($acting ? 'Ag. ' : '').$post->officialTitle() : $user->officialTitle();
        // A secretary's title can differ from their post's, and then the post's abbreviation is not theirs.
        $abbreviation = $post !== null && ($other || $title === $post->officialTitle()) ? $post->abbreviation : null;

        return [
            'user_id' => $user->id,
            'position_id' => $post?->id,
            'name' => $user->full_name,
            'title' => $title,
            'abbreviation' => $acting && $abbreviation !== null ? "Ag. {$abbreviation}" : $abbreviation,
            'office' => $other ? $post->organizationalUnit?->name : $user->officialOfficeName(),
            'department' => $post?->organizationalUnit?->department?->name ?? ($other ? null : $user->department?->name),
            'acting' => $acting,
        ];
    }

    /**
     * What a document stores, so it always reads as it did when it was issued.
     *
     * @return array{name: string, title: string, abbreviation: string, office: ?string}
     */
    public function snapshot(User $user, ?Position $in = null): array
    {
        $officer = $this->officer($user, $in);

        return [
            'name' => $officer['name'],
            'title' => $officer['title'],
            'abbreviation' => $officer['abbreviation'] ?? $officer['title'],
            'office' => $officer['office'],
        ];
    }

    /** An abbreviation to offer an administrator, who decides. Null when the title has no obvious one. */
    public function suggestedAbbreviation(Position $position): ?string
    {
        $short = MemoShortTitle::for($position->title);
        if ($short !== null && preg_match('/^\p{Lu}{2,8}$/u', $short) === 1) {
            return $short;
        }
        $code = $position->organizationalUnit?->department?->code;

        return filled($code) && preg_match('/^Commissioner\b/iu', $position->title) === 1 ? "C/{$code}" : null;
    }

    /**
     * Officers with a substantive appointment, now or on another date. People
     * whose account is switched off are not counted as holding a post.
     *
     * @return Collection<int, UserPosition>
     */
    public function holders(Position $position, ?CarbonInterface $on = null): Collection
    {
        $on ??= now();

        return UserPosition::query()->where('position_id', $position->id)->where('is_acting', false)->where('active', true)
            ->where(fn ($start) => $start->whereNull('starts_at')->orWhere('starts_at', '<=', $on))
            ->where(fn ($end) => $end->whereNull('ends_at')->orWhere('ends_at', '>=', $on))
            ->whereHas('user', fn ($user) => $user->where('active', true))
            ->with('user')->orderBy('id')->get()->unique('user_id')->values();
    }

    /**
     * Posts whose title has every word typed, in any order and however IT is
     * written: “Senior Information Technology Officer” finds “Senior IT Officer”.
     *
     * @return list<int>
     */
    public function matching(string $term): array
    {
        $short = ['snr' => 'senior', 'sr' => 'senior', 'asst' => 'assistant', 'ass' => 'assistant'];
        $typed = collect($this->words($term))->reject(fn (string $word) => in_array($word, ['and', 'of', 'the', 'for'], true))->map(fn (string $word) => $short[$word] ?? $word)->unique();
        if ($typed->isEmpty()) {
            return [];
        }

        return Position::query()->get(['id', 'title', 'official_title'])->filter(function (Position $post) use ($typed) {
            $title = $post->title.' '.$post->official_title;
            $words = [...$this->words($title), ...explode(' ', PositionAudit::normalize($title))];
            if (in_array('it', $words, true)) {
                array_push($words, 'ict', 'information', 'communications', 'technology');
            }

            return $typed->every(fn (string $word) => collect($words)->contains(fn (string $other) => str_starts_with($other, $word)));
        })->pluck('id')->all();
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * These posts, and every duplicate that was merged into one of them.
     *
     * @param  list<int>  $positionIds
     * @return list<int>
     */
    public function withMerged(array $positionIds): array
    {
        if ($positionIds === []) {
            return [];
        }
        $merged = Position::withTrashed()->whereIn('merged_into_position_id', $positionIds)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...$positionIds, ...$merged]));
    }

    /**
     * Where each post's work goes now: to itself, or to the post it was merged into.
     *
     * @param  list<int>  $positionIds
     * @return list<int>
     */
    public function surviving(array $positionIds): array
    {
        $into = Position::withTrashed()->whereIn('id', $positionIds)->whereNotNull('merged_into_position_id')->pluck('merged_into_position_id', 'id');

        return array_values(array_unique(array_map(fn ($id) => (int) ($into[$id] ?? $id), $positionIds)));
    }
}
