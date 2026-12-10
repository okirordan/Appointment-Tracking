<?php

namespace App\Services\EMemo;

use App\Enums\EMemo\MemoType;
use App\Enums\Role;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoGateway;
use App\Models\Position;
use Illuminate\Support\Collection;

/**
 * Works out the route a memo takes: the suggested Thru chain from the
 * reporting line (FR-3.2), the stops that cannot be removed (category extra
 * Thru stops, and PS/ES on a submission, FR-6.5) and whether the memo passes
 * through a gateway such as the Office of the PS (FR-4.1, BR-15).
 */
class MemoRoutingService
{
    public function __construct(private MemoReportingLine $line, private MemoOfficeDirectory $offices) {}

    /**
     * @param  list<int>  $toIds
     * @return list<array{id: int, label: string, officer: string, level: int, unit_id: ?int, required: bool, source: string}>
     */
    public function suggestThru(?Position $from, array $toIds, ?MemoCategory $category, MemoType $type): array
    {
        $to = $this->positions($toIds);
        $stops = [];
        $exclude = [...$toIds, $from?->id];

        $senior = $to->sortBy('hierarchy_level')->first();
        if ($from !== null && $senior !== null) {
            foreach ($this->line->thruChain($from, $senior) as $position) {
                if (! in_array($position->id, $exclude, true)) {
                    $stops[$position->id] = ['position' => $position, 'required' => false, 'source' => 'line'];
                }
            }
        }

        foreach ($this->required($from, $toIds, $category, $type) as $id => $source) {
            $stops[$id] = ['position' => $stops[$id]['position'] ?? Position::query()->find($id), 'required' => true, 'source' => $source];
        }

        $stops = array_filter($stops, fn (array $stop) => $stop['position'] !== null);
        // A submission's PS/ES stop is always the last Thru before the Minister.
        uasort($stops, fn (array $a, array $b) => ($a['source'] === 'submission') <=> ($b['source'] === 'submission'));
        $offices = $this->offices->describe(collect(array_column($stops, 'position')));

        return array_values(array_map(fn (array $stop) => [
            ...$offices[$stop['position']->id],
            'required' => $stop['required'],
            'source' => $stop['source'],
        ], $stops));
    }

    /**
     * Who must be Thru 1 when a memo goes up: the sender's immediate senior, or
     * another officer of their own unit who stands between them.
     *
     * @param  list<int>  $toIds
     * @return array{position: Position, level: int, below: int, units: list<int>}|null
     */
    public function firstThru(?Position $from, array $toIds): ?array
    {
        $to = $this->positions($toIds)->sortBy('hierarchy_level')->first();
        $senior = $from === null || $to === null ? null : $this->line->thruChain($from, $to)->first();

        return $senior === null || in_array($senior->id, $toIds, true) ? null : [
            'position' => $senior,
            'level' => (int) $senior->hierarchy_level,
            'below' => (int) $from->hierarchy_level,
            'units' => array_values(array_unique(array_filter([$from->organizational_unit_id, $senior->organizational_unit_id]))),
        ];
    }

    /** @param array{position: Position, level: int, below: int, units: list<int>} $first */
    public function canBeFirst(Position $thru, array $first): bool
    {
        return $thru->id === $first['position']->id || (in_array($thru->organizational_unit_id, $first['units'], true)
            && (int) $thru->hierarchy_level >= $first['level'] && (int) $thru->hierarchy_level < $first['below']);
    }

    /**
     * Thru officers in the order the memo climbs: the immediate senior first,
     * then by rank, the highest last. Officers of the same rank keep the order
     * they were chosen in, and a submission still ends with PS/ES. The compose
     * page does the same (orderThru in resources/js/lib/ememo.ts).
     *
     * @param  list<int>  $thruIds
     * @param  list<int>  $toIds
     * @return list<int>
     */
    public function climbingOrder(?Position $from, array $toIds, array $thruIds, MemoType $type): array
    {
        $posts = $this->positions($thruIds)->keyBy('id');
        $last = $type === MemoType::Submission ? $this->principalSecretaryPosition()?->id : null;
        $ordered = collect($thruIds)->sortBy(fn (int $id) => $id === $last ? PHP_INT_MAX : -(int) ($posts->get($id)?->hierarchy_level ?? 0))->values();

        $first = $this->firstThru($from, $toIds);
        $senior = $first === null ? null : $ordered->first(fn (int $id) => $posts->has($id) && $this->canBeFirst($posts[$id], $first));

        return $senior === null ? $ordered->all() : [$senior, ...$ordered->reject(fn (int $id) => $id === $senior)->values()->all()];
    }

    /**
     * Thru stops that may not be removed, keyed by position id.
     *
     * @param  list<int>  $toIds
     * @return array<int, string> position id => 'category' | 'submission'
     */
    public function required(?Position $from, array $toIds, ?MemoCategory $category, MemoType $type): array
    {
        $required = [];
        foreach ((array) ($category?->extra_thru_position_ids ?? []) as $id) {
            $id = (int) $id;
            if ($id > 0 && ! in_array($id, $toIds, true) && $id !== $from?->id) {
                $required[$id] = 'category';
            }
        }

        if ($type === MemoType::Submission) {
            $ps = $this->principalSecretaryPosition();
            if ($ps !== null && ! in_array($ps->id, $toIds, true) && $ps->id !== $from?->id) {
                $required[$ps->id] = 'submission';
            }
        }

        return $required;
    }

    /**
     * The gateway a memo passes through: the first addressed office that has
     * one. Confidential memos never pass through a gateway (BR-15).
     *
     * @param  list<int>  $toIds
     */
    public function gatewayFor(array $toIds, bool $confidential): ?MemoGateway
    {
        if ($confidential || $toIds === []) {
            return null;
        }

        $gateways = MemoGateway::query()
            ->with('gatewayUnit')
            ->where('active', true)
            ->whereIn('principal_position_id', $toIds)
            ->get()
            ->keyBy('principal_position_id');

        foreach ($toIds as $id) {
            if ($gateways->has($id) && $gateways[$id]->gatewayUnit?->active) {
                return $gateways[$id];
            }
        }

        return null;
    }

    /** The PS/ES office: the most senior active position held under the PS role. */
    public function principalSecretaryPosition(): ?Position
    {
        return Position::query()
            ->where('active', true)
            ->whereHas('role', fn ($role) => $role->where('name', Role::Ps->value))
            ->orderBy('hierarchy_level')
            ->orderBy('id')
            ->first();
    }

    /** @param list<int> $ids @return Collection<int, Position> */
    private function positions(array $ids): Collection
    {
        return $ids === [] ? collect() : Position::query()->whereIn('id', $ids)->where('active', true)->get();
    }
}
