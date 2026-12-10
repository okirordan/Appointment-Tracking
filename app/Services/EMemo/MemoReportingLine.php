<?php

namespace App\Services\EMemo;

use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\UserPosition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reporting line for the Thru suggestion (FR-3.2) and red escalation (BR-14).
 *
 * The approved structure seeds positions without supervisor lines, so:
 *  1. an explicit supervisor_position_id wins when set and active;
 *  2. otherwise the next more senior position in the same unit (the
 *     immediate senior: Principal → Assistant Commissioner → Commissioner);
 *  3. otherwise the head (most senior position) of the nearest ancestor unit
 *     that has a position more senior than this one.
 * Lower hierarchy_level numbers are more senior.
 *
 * Most posts are set to report to the head of their unit, so a memo going up
 * does not follow that line alone: see immediateSenior().
 */
class MemoReportingLine
{
    private const MAX_DEPTH = 12;

    /** Assistant Commissioner and above: a step on the way up for everyone in the unit, whatever their cadre. */
    private const MANAGEMENT_LEVEL = 30;

    /** @var array<int, ?Position> */
    private array $supervisors = [];

    public function supervisorOf(Position $position): ?Position
    {
        if (array_key_exists($position->id, $this->supervisors)) {
            return $this->supervisors[$position->id];
        }

        return $this->supervisors[$position->id] = $this->explicitSupervisor($position) ?? $this->fallbackSupervisor($position);
    }

    /** True when the line comes from the unit tree rather than an explicit supervisor. */
    public function usesFallback(Position $position): bool
    {
        return $this->explicitSupervisor($position) === null;
    }

    public function isMoreSenior(Position $a, Position $b): bool
    {
        return (int) $a->hierarchy_level < (int) $b->hierarchy_level;
    }

    /**
     * The next officer up by rank, who receives a memo first: IT Officer →
     * Senior IT Officer → Principal IT Officer → Commissioner. It is the closest
     * of the next grade of the same cadre in the unit, the unit's management,
     * and the post they report to. A vacant post is passed over, because a
     * memo sent there would wait for nobody.
     */
    public function immediateSenior(Position $position): ?Position
    {
        $reports = $this->supervisorOf($position);
        $visited = [$position->id => true];
        while ($reports !== null && ! isset($visited[$reports->id]) && ! $this->staffed(Position::query()->whereKey($reports->id))->exists()) {
            $visited[$reports->id] = true;
            $reports = $this->supervisorOf($reports);
        }
        if ($reports !== null && isset($visited[$reports->id])) {
            $reports = null;
        }

        $cadre = $this->cadre($position);
        $ranked = $position->organizational_unit_id === null ? null : $this->staffed(Position::query())
            ->where('organizational_unit_id', $position->organizational_unit_id)->where('active', true)
            ->where('hierarchy_level', '<', (int) $position->hierarchy_level)
            ->orderByDesc('hierarchy_level')->orderBy('id')->get()
            ->first(fn (Position $senior) => (int) $senior->hierarchy_level <= self::MANAGEMENT_LEVEL || $this->cadre($senior) === $cadre);

        return $ranked !== null && ($reports === null || $this->isMoreSenior($reports, $ranked)) ? $ranked : $reports;
    }

    /** @param Builder<Position> $posts @return Builder<Position> */
    private function staffed(Builder $posts): Builder
    {
        return $posts->whereIn('id', UserPosition::query()->current()
            ->whereHas('user', fn ($user) => $user->where('active', true)->where('locked', false))->select('position_id'));
    }

    /** "it officer" for an IT Officer, a Senior IT Officer and a Principal Information Technology Officer – IT Services. */
    private function cadre(Position $position): string
    {
        $base = trim(preg_split('/\s+[–—-]\s+|\//u', $position->title, 2)[0]);
        $base = preg_replace('/\b(Information\s+(and\s+Communications?\s+)?Technology|ICT)\b/iu', 'IT', $base);

        return mb_strtolower(preg_replace('/^((Principal|Senior|Assistant|Chief)\s+)+/iu', '', $base));
    }

    /**
     * Thru officers from the sender up to, but not including, a more senior
     * addressee, the sender's immediate senior first. Empty when the
     * addressee is not senior.
     *
     * @return Collection<int, Position>
     */
    public function thruChain(Position $from, Position $to): Collection
    {
        $chain = collect();
        if ($from->id === $to->id || ! $this->isMoreSenior($to, $from)) {
            return $chain;
        }

        $visited = [$from->id => true];
        $current = $from;
        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            $next = $this->immediateSenior($current);
            if ($next === null || $next->id === $to->id || isset($visited[$next->id])) {
                break;
            }
            // Stop below the addressee: an office as senior as the addressee is not a Thru stop.
            if ((int) $next->hierarchy_level <= (int) $to->hierarchy_level) {
                break;
            }
            $chain->push($next);
            $visited[$next->id] = true;
            $current = $next;
        }

        return $chain;
    }

    private function explicitSupervisor(Position $position): ?Position
    {
        if ($position->supervisor_position_id === null || $position->supervisor_position_id === $position->id) {
            return null;
        }

        return Position::query()->where('active', true)->find($position->supervisor_position_id);
    }

    private function fallbackSupervisor(Position $position): ?Position
    {
        $level = (int) $position->hierarchy_level;
        $unit = $position->organizational_unit_id === null ? null : OrganizationalUnit::query()->find($position->organizational_unit_id);
        if ($unit === null) {
            return null;
        }

        $sameUnit = Position::query()
            ->where('organizational_unit_id', $unit->id)
            ->where('active', true)
            ->where('id', '!=', $position->id)
            ->where('hierarchy_level', '<', $level)
            ->orderByDesc('hierarchy_level')
            ->orderBy('id')
            ->first();
        if ($sameUnit !== null) {
            return $sameUnit;
        }

        $visited = [$unit->id => true];
        for ($depth = 0; $depth < self::MAX_DEPTH && $unit->parent_id !== null; $depth++) {
            $unit = OrganizationalUnit::query()->where('active', true)->find($unit->parent_id);
            if ($unit === null || isset($visited[$unit->id])) {
                return null;
            }
            $visited[$unit->id] = true;

            $head = Position::query()
                ->where('organizational_unit_id', $unit->id)
                ->where('active', true)
                ->where('hierarchy_level', '<', $level)
                ->orderBy('hierarchy_level')
                ->orderBy('id')
                ->first();
            if ($head !== null) {
                return $head;
            }
        }

        return null;
    }
}
