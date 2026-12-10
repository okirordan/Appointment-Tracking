<?php

namespace App\Services\EMemo;

use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\UserPosition;
use App\Services\PositionDirectory;
use Illuminate\Support\Collection;

/**
 * Office names for memos. Memos are addressed to offices (positions), and
 * their short labels such as "C/LEIT" are the post's own abbreviation
 * or, for posts without one yet, from the shared title directory
 * (recipient aliases that target a position). Otherwise the full title shows.
 */
class MemoOfficeDirectory
{
    /** @var array<int, string> */
    private array $labels = [];

    public function label(Position $position): string
    {
        return $this->labels[$position->id] ??= $this->labelsFor(collect([$position]))[$position->id];
    }

    /**
     * @param  Collection<int, Position>  $positions
     * @return array<int, string>
     */
    public function labelsFor(Collection $positions): array
    {
        $ids = $positions->pluck('id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $aliases = RecipientAlias::query()->available()
            ->where('target_type', Position::class)
            ->whereIn('target_id', $ids)
            ->orderBy('id')
            ->get(['target_id', 'alias'])
            ->groupBy('target_id');

        $abbreviations = Position::withTrashed()->whereIn('id', $ids)->whereNotNull('abbreviation')->pluck('abbreviation', 'id');

        $labels = [];
        foreach ($positions as $position) {
            $labels[$position->id] = $this->labels[$position->id] = $abbreviations[$position->id]
                ?? $aliases->get($position->id)?->first()?->alias
                ?? $position->title;
        }

        return $labels;
    }

    /**
     * Current holders of an office (substantive and acting), as user IDs.
     * Ended or future appointments carry no authority (SEC-05).
     *
     * @return list<int>
     */
    public function holderIds(Position $position): array
    {
        return UserPosition::query()->current()
            ->whereIn('position_id', app(PositionDirectory::class)->surviving([$position->id]))
            ->whereHas('user', fn ($user) => $user->where('active', true)->where('locked', false))
            ->pluck('user_id')
            ->unique()
            ->values()
            ->all();
    }
}
