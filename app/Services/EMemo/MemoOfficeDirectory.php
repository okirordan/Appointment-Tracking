<?php

namespace App\Services\EMemo;

use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\UserPosition;
use App\Services\PositionDirectory;
use Carbon\CarbonInterface;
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
     * The officer in each office, briefly: "Moses Atuhereize – PITO". A vacant
     * office, or one more than two officers share, is named by its label alone.
     *
     * @param  Collection<int, Position>  $positions
     * @param  CarbonInterface|null  $on  as it was on an earlier date; null for today
     * @return array<int, string>
     */
    public function officersFor(Collection $positions, ?CarbonInterface $on = null): array
    {
        $labels = $this->labelsFor($positions);
        $surviving = Position::withTrashed()->whereIn('id', $positions->pluck('id'))->whereNotNull('merged_into_position_id')->pluck('merged_into_position_id', 'id');
        $holders = UserPosition::query()
            ->whereIn('position_id', $positions->pluck('id')->merge($surviving->values())->unique())
            ->when($on === null, fn ($rows) => $rows->current()->whereHas('user', fn ($user) => $user->where('active', true)))
            // Ended appointments are switched off, so an earlier date goes by their dates alone.
            ->when($on !== null, fn ($rows) => $rows
                ->where(fn ($start) => $start->whereNull('starts_at')->orWhere('starts_at', '<=', $on))
                ->where(fn ($end) => $end->whereNull('ends_at')->orWhere('ends_at', '>', $on)))
            ->with(['user' => fn ($user) => $user->withTrashed()])->orderBy('id')->get()->whereNotNull('user')->groupBy('position_id');

        $officers = [];
        foreach ($positions as $position) {
            $held = $holders->get($position->id) ?? $holders->get((int) ($surviving[$position->id] ?? 0)) ?? collect();
            $own = $held->where('is_acting', false);
            $names = ($own->isNotEmpty() ? $own : $held)->unique('user_id')->map(fn (UserPosition $row) => $row->user->full_name)->values();
            $short = $position->abbreviation ?: MemoShortTitle::brief($position->title, $labels[$position->id]);
            $officers[$position->id] = $names->isEmpty() || $names->count() > 2
                ? $labels[$position->id]
                : $names->implode(' / ').' – '.($own->isEmpty() ? 'Ag. ' : '').$short;
        }

        return $officers;
    }

    /**
     * Offices as the compose page shows and orders them.
     *
     * @param  Collection<int, Position>  $positions
     * @return array<int, array{id: int, label: string, officer: string, level: int, unit_id: ?int}>
     */
    public function describe(Collection $positions): array
    {
        $labels = $this->labelsFor($positions);
        $officers = $this->officersFor($positions);

        return $positions->mapWithKeys(fn (Position $position) => [$position->id => [
            'id' => $position->id,
            'label' => $labels[$position->id],
            'officer' => $officers[$position->id],
            'level' => (int) $position->hierarchy_level,
            'unit_id' => $position->organizational_unit_id,
        ]])->all();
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
