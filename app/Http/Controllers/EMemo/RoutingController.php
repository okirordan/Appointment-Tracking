<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoCategory;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDraftService;
use App\Services\EMemo\MemoOfficeDirectory;
use App\Services\EMemo\MemoRoutingService;
use App\Services\EMemo\WorkingCalendar;
use App\Services\PositionDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** JSON helpers for the compose page: office search and the Thru suggestion (FR-3.1, FR-3.2). */
class RoutingController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private MemoRoutingService $routing,
        private MemoDraftService $drafts,
        private MemoOfficeDirectory $offices,
        private WorkingCalendar $calendar,
        private EMemoSettings $settings,
    ) {}

    /** Offices are found by title or abbreviation, never by a person's name; who holds each one is shown. */
    public function offices(Request $request): JsonResponse
    {
        // Writers address offices; administrators pick them for gateways and category rules.
        abort_unless($request->user()->can('create', Memo::class) || $request->user()->can('administer', Memo::class), 403);
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []]);
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
        $aliased = RecipientAlias::query()->available()->where('target_type', Position::class)
            ->where('alias', 'like', $like)->limit(15)->pluck('target_id');

        $positions = Position::query()->with('organizationalUnit')->where('active', true)
            ->where(fn ($query) => $query->where('title', 'like', $like)->orWhere('abbreviation', 'like', $like)->orWhereIn('id', [...$aliased, ...app(PositionDirectory::class)->matching($term)]))
            ->orderBy('hierarchy_level')->orderBy('title')->limit(15)->get();
        $offices = $this->offices->describe($positions);

        return response()->json(['data' => $positions->map(fn (Position $position) => [
            ...$offices[$position->id],
            'title' => $position->title,
            'unit' => $position->organizationalUnit?->name,
        ])->values()]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $this->authorize('create', Memo::class);
        $data = $request->validate([
            'from' => ['nullable', 'integer'],
            'to' => ['array', 'max:200'],
            'to.*' => ['integer'],
            'category' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::enum(MemoType::class)],
            'priority' => ['nullable', Rule::enum(MemoPriority::class)],
            'confidential' => ['nullable', 'boolean'],
        ]);

        $actor = $this->actors->for($request->user(), $request);
        $fromId = (int) ($data['from'] ?? 0);
        $from = in_array($fromId, $this->drafts->fromOfficeIds($actor), true) ? Position::query()->find($fromId) : null;
        $to = array_values(array_unique(array_map('intval', $data['to'] ?? [])));
        $category = isset($data['category']) ? MemoCategory::query()->where('active', true)->find($data['category']) : null;
        $type = MemoType::from($data['type'] ?? MemoType::InternalMemo->value);
        $priority = MemoPriority::from($data['priority'] ?? MemoPriority::Normal->value);
        $gateway = $this->routing->gatewayFor($to, (bool) ($data['confidential'] ?? false));

        $first = $this->routing->firstThru($from, $to);

        return response()->json([
            // Thru 1: the writer's immediate senior, and what else would do in their place.
            'first' => $first === null ? null : [
                'office' => $this->offices->describe(collect([$first['position']]))[$first['position']->id],
                'level' => $first['level'],
                'below' => $first['below'],
                'units' => $first['units'],
            ],
            'thru' => $this->routing->suggestThru($from, $to, $category, $type),
            'gateway' => $gateway?->gatewayUnit?->name,
            'due' => $this->calendar->addWorkingDays(now(), $this->settings->tatDays($priority))
                ->timezone(config('ememo.timezone'))->format('j M Y'),
        ]);
    }
}
