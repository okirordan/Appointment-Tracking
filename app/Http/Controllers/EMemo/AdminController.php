<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoGateway;
use App\Models\EMemo\MemoLetterhead;
use App\Models\EMemo\MemoMinutePhrase;
use App\Models\EMemo\MemoSignature;
use App\Models\EMemo\MemoSignatureDelegate;
use App\Models\EMemo\MemoTemplate;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoOfficeDirectory;
use App\Services\EMemo\MemoReportingLine;
use App\Services\EMemo\MemoSanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * e-Memo settings (E12, FR-12.1–12.4). Administrators only (MemoPolicy::administer).
 * Offices and reporting lines come from ATS; this page keeps the e-Memo rules
 * around them. Every change is written to the audit log.
 */
class AdminController extends Controller
{
    public function __construct(
        private EMemoSettings $settings,
        private AuditLogger $audit,
        private MemoOfficeDirectory $offices,
        private MemoReportingLine $line,
        private MemoSanitizer $sanitizer,
    ) {}

    public function index(): Response
    {
        $this->authorize('administer', Memo::class);
        $tz = config('ememo.timezone');

        $gateways = MemoGateway::query()->with(['principalPosition', 'gatewayUnit'])->orderBy('id')->get();
        $principals = $gateways->map->principalPosition->filter()->values();
        $labels = $this->offices->labelsFor($principals);

        $categories = MemoCategory::query()->orderBy('sort_order')->orderBy('name')->get();
        $categoryPositions = Position::withTrashed()->whereIn('id', $categories->flatMap(fn (MemoCategory $category) => [
            ...($category->extra_thru_position_ids ?? []), $category->funds_check_position_id,
        ])->filter()->unique()->values())->get();
        $categoryLabels = $this->offices->labelsFor($categoryPositions);

        return Inertia::render('ememo/admin/index', [
            'settings' => collect($this->settings->definitions())->map(fn (array $definition, string $key) => [
                'key' => $key,
                'type' => $definition[0],
                'label' => $definition[2],
                'value' => $this->settings->raw($key),
                'default' => $definition[1],
            ])->values(),
            'priorities' => collect(MemoPriority::cases())->map(fn (MemoPriority $priority) => ['value' => $priority->value, 'label' => $priority->label()]),
            'types' => collect(MemoType::cases())->reject(fn (MemoType $type) => $type === MemoType::Custom)
                ->map(fn (MemoType $type) => ['value' => $type->value, 'label' => $type->label()])->values(),
            'holidays' => PublicHoliday::query()->whereDate('date', '>=', CarbonImmutable::now($tz)->subYear()->startOfYear())
                ->orderBy('date')->get()->map(fn (PublicHoliday $holiday) => [
                    'id' => $holiday->id,
                    'date' => $holiday->date->toDateString(),
                    'label' => $holiday->date->format('j M Y'),
                    'name' => $holiday->name,
                    'past' => $holiday->date->lt(CarbonImmutable::now($tz)->startOfDay()),
                ]),
            'gateways' => $gateways->map(fn (MemoGateway $gateway) => [
                'id' => $gateway->id,
                'principal_position_id' => $gateway->principal_position_id,
                'office' => $gateway->principalPosition === null ? 'Office removed' : ($labels[$gateway->principal_position_id] ?? $gateway->principalPosition->title),
                'reports_to' => $gateway->principalPosition === null ? null : $this->reportsTo($gateway->principalPosition),
                'gateway_unit_id' => $gateway->gateway_unit_id,
                'unit' => $gateway->gatewayUnit?->name,
                'active' => $gateway->active,
            ]),
            'units' => OrganizationalUnit::query()->where('active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (OrganizationalUnit $unit) => ['id' => $unit->id, 'name' => $unit->name]),
            'categories' => $categories->map(fn (MemoCategory $category) => [
                'id' => $category->id,
                'name' => $category->name,
                'extra_thru' => collect($category->extra_thru_position_ids ?? [])->map(fn ($id) => ['id' => (int) $id, 'label' => $categoryLabels[$id] ?? 'Office removed'])->values(),
                'funds_check' => $category->funds_check,
                'funds_check_office' => $category->funds_check_position_id === null ? null
                    : ['id' => $category->funds_check_position_id, 'label' => $categoryLabels[$category->funds_check_position_id] ?? 'Office removed'],
                'active' => $category->active,
                'sort_order' => $category->sort_order,
            ]),
            'phrases' => MemoMinutePhrase::query()->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (MemoMinutePhrase $phrase) => ['id' => $phrase->id, 'text' => $phrase->text, 'sort_order' => $phrase->sort_order, 'active' => $phrase->active]),
            'letterheads' => MemoLetterhead::query()->with('organizationalUnit')->orderByDesc('active')->orderBy('line_1')->get()
                ->map(fn (MemoLetterhead $letterhead) => [
                    'id' => $letterhead->id,
                    'organizational_unit_id' => $letterhead->organizational_unit_id,
                    'unit' => $letterhead->organizationalUnit?->name,
                    'line_1' => $letterhead->line_1,
                    'line_2' => $letterhead->line_2,
                    'address' => $letterhead->address,
                    'active' => $letterhead->active,
                ]),
            'templates' => MemoTemplate::query()->orderByDesc('active')->orderBy('name')->get()
                ->map(fn (MemoTemplate $template) => [
                    'id' => $template->id,
                    'name' => $template->name,
                    'type' => $template->type,
                    'body_html' => $template->body_html,
                    'active' => $template->active,
                ]),
            'signatures' => MemoSignature::query()->where('active', true)->whereNull('revoked_at')
                ->with(['user:id,full_name,title', 'delegates' => fn ($delegates) => $delegates->with('delegate:id,full_name')
                    ->where(fn ($period) => $period->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()))->orderBy('starts_on')])
                ->get()->sortBy(fn (MemoSignature $signature) => $signature->user?->full_name)->values()
                ->map(fn (MemoSignature $signature) => [
                    'id' => $signature->id,
                    'owner' => $signature->user?->full_name,
                    'title' => $signature->user?->title,
                    'since' => $signature->created_at?->timezone($tz)->format('j M Y'),
                    'delegates' => $signature->delegates->map(fn (MemoSignatureDelegate $delegate) => [
                        'id' => $delegate->id,
                        'name' => $delegate->delegate?->full_name,
                        'starts_on' => $delegate->starts_on?->format('j M Y'),
                        'ends_on' => $delegate->ends_on?->format('j M Y'),
                    ])->values(),
                ]),
        ]);
    }

    /** FR-12.2: turnaround, thresholds, office hours, reminders, escalation, reopen window and reference patterns. */
    public function updateSettings(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        // A list of key/value pairs: setting keys contain dots, which validation would read as nesting.
        $data = $request->validate([
            'settings' => ['required', 'array', 'min:1', 'max:60'],
            'settings.*.key' => ['required', 'string', 'max:80'],
            'settings.*.value' => ['nullable', 'string', 'max:255'],
        ]);
        $values = collect($data['settings'])->mapWithKeys(fn (array $setting) => [$setting['key'] => $setting['value'] ?? ''])->all();
        // Errors come back under the setting key; the page shows them beside the field.
        try {
            $changed = $this->settings->setMany($values, $request->user());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn ($messages, $key) => ["settings.{$key}" => $messages])->all());
        }

        return back()->with('success', $changed === [] ? 'Nothing changed.' : 'Settings saved.');
    }

    /** FR-9.2: the clocks skip these days. */
    public function storeHoliday(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->holiday($request);
        $holiday = PublicHoliday::query()->create([...$data, 'created_by_user_id' => $request->user()->id]);
        $this->log($request, 'Added public holiday', $holiday, $data);

        return back()->with('success', 'Holiday added.');
    }

    public function updateHoliday(Request $request, PublicHoliday $holiday): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->holiday($request, $holiday);
        $before = ['date' => $holiday->date->toDateString(), 'name' => $holiday->name];
        $holiday->update($data);
        $this->log($request, 'Changed public holiday', $holiday, ['before' => $before, 'after' => $data]);

        return back()->with('success', 'Holiday saved.');
    }

    /** A holiday entered by mistake is removed; clocks already running keep their due times. */
    public function destroyHoliday(Request $request, PublicHoliday $holiday): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $this->log($request, 'Removed public holiday', $holiday, ['date' => $holiday->date->toDateString(), 'name' => $holiday->name]);
        $holiday->delete();

        return back()->with('success', 'Holiday removed.');
    }

    /** FR-12.4: memos to this office wait in the gateway unit first (FR-4.1). */
    public function storeGateway(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $request->validate([
            'principal_position_id' => ['required', 'integer', Rule::exists('positions', 'id')->where('active', true)->whereNull('deleted_at'), Rule::unique('memo_gateways', 'principal_position_id')],
            'gateway_unit_id' => ['required', 'integer', Rule::exists('organizational_units', 'id')->where('active', true)],
        ], ['principal_position_id.unique' => 'This office already has a gateway.']);
        $gateway = MemoGateway::query()->create([...$data, 'active' => true]);
        $this->log($request, 'Added e-Memo gateway', $gateway, $data);

        return back()->with('success', 'Gateway added.');
    }

    public function updateGateway(Request $request, MemoGateway $gateway): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $request->validate([
            'gateway_unit_id' => ['required', 'integer', Rule::exists('organizational_units', 'id')->where('active', true)],
            'active' => ['required', 'boolean'],
        ]);
        $before = $gateway->only(['gateway_unit_id', 'active']);
        $gateway->update($data);
        $this->log($request, 'Changed e-Memo gateway', $gateway, ['before' => $before, 'after' => $data]);

        return back()->with('success', $data['active'] ? 'Gateway saved.' : 'Gateway switched off. New memos go straight to the office.');
    }

    /** FR-6.3: extra Thru stops and a funds check per category. */
    public function storeCategory(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->category($request);
        $category = MemoCategory::query()->create($data);
        $this->log($request, 'Added memo category', $category, $data);

        return back()->with('success', 'Category added.');
    }

    public function updateCategory(Request $request, MemoCategory $category): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->category($request, $category);
        $before = $category->only(array_keys($data));
        $category->update($data);
        $this->log($request, 'Changed memo category', $category, ['before' => $before, 'after' => $data]);

        return back()->with('success', 'Category saved.');
    }

    /** FR-5.4: standard minute phrases. */
    public function storePhrase(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->phrase($request);
        $phrase = MemoMinutePhrase::query()->create($data);
        $this->log($request, 'Added minute phrase', $phrase, $data);

        return back()->with('success', 'Phrase added.');
    }

    public function updatePhrase(Request $request, MemoMinutePhrase $phrase): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->phrase($request);
        $before = $phrase->only(array_keys($data));
        $phrase->update($data);
        $this->log($request, 'Changed minute phrase', $phrase, ['before' => $before, 'after' => $data]);

        return back()->with('success', 'Phrase saved.');
    }

    /** FR-1.3: the letterhead printed for memos from this unit. */
    public function storeLetterhead(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->letterhead($request);
        $letterhead = MemoLetterhead::query()->create($data);
        $this->log($request, 'Added letterhead', $letterhead, $data);

        return back()->with('success', 'Letterhead added.');
    }

    public function updateLetterhead(Request $request, MemoLetterhead $letterhead): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->letterhead($request);
        $before = $letterhead->only(array_keys($data));
        $letterhead->update($data);
        $this->log($request, 'Changed letterhead', $letterhead, ['before' => $before, 'after' => $data]);

        return back()->with('success', 'Letterhead saved.');
    }

    /** FR-1.5: templates. The body is sanitised like a memo body. */
    public function storeTemplate(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->template($request);
        $template = MemoTemplate::query()->create([...$data, 'created_by_user_id' => $request->user()->id]);
        $this->log($request, 'Added memo template', $template, ['name' => $data['name'], 'type' => $data['type']]);

        return back()->with('success', 'Template added.');
    }

    public function updateTemplate(Request $request, MemoTemplate $template): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $this->template($request);
        $template->update($data);
        $this->log($request, 'Changed memo template', $template, ['name' => $data['name'], 'type' => $data['type'], 'active' => $data['active']]);

        return back()->with('success', 'Template saved.');
    }

    /** A named delegate may apply an officer's signature image ("for" signing, FR-2.3). */
    public function storeSignatureDelegate(Request $request): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $data = $request->validate([
            'signature_id' => ['required', 'integer', Rule::exists('memo_signatures', 'id')->where('active', true)->whereNull('revoked_at')],
            'delegate_user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('active', true)],
            'starts_on' => ['required', 'date', 'after_or_equal:today'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ]);
        $signature = MemoSignature::query()->findOrFail($data['signature_id']);
        if ($signature->user_id === (int) $data['delegate_user_id']) {
            throw ValidationException::withMessages(['delegate_user_id' => 'The owner already applies their own signature.']);
        }
        $delegate = MemoSignatureDelegate::query()->create([...$data, 'created_by_user_id' => $request->user()->id]);
        $this->log($request, 'Named signature delegate', $delegate, [
            'owner' => $signature->user?->full_name,
            'delegate' => User::query()->find($data['delegate_user_id'])?->full_name,
            'starts_on' => $data['starts_on'],
            'ends_on' => $data['ends_on'] ?? null,
        ]);

        return back()->with('success', 'Delegate named.');
    }

    /** Ends a delegate's right to apply the signature. Kept on record, never deleted. */
    public function endSignatureDelegate(Request $request, MemoSignatureDelegate $delegate): RedirectResponse
    {
        $this->authorize('administer', Memo::class);
        $yesterday = today()->subDay();
        // A delegation that has not started yet ends before it begins.
        $delegate->update(['ends_on' => $delegate->starts_on->gt($yesterday) ? $delegate->starts_on->copy()->subDay() : $yesterday]);
        $this->log($request, 'Ended signature delegate', $delegate, ['delegate' => $delegate->delegate?->full_name]);

        return back()->with('success', 'Delegate removed.');
    }

    private function reportsTo(Position $position): ?string
    {
        $supervisor = $this->line->supervisorOf($position);

        return $supervisor === null ? null : $this->offices->label($supervisor).($this->line->usesFallback($position) ? ' (from the unit tree)' : '');
    }

    /** @return array{date: string, name: string} */
    private function holiday(Request $request, ?PublicHoliday $holiday = null): array
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:120'],
        ]);
        // Compared by day: the date column may hold a time part on some databases.
        if (PublicHoliday::query()->whereDate('date', $data['date'])->when($holiday, fn ($others) => $others->whereKeyNot($holiday->id))->exists()) {
            throw ValidationException::withMessages(['date' => 'That day is already a holiday.']);
        }

        return ['date' => $data['date'], 'name' => trim($data['name'])];
    }

    /** @return array<string, mixed> */
    private function category(Request $request, ?MemoCategory $category = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('memo_categories', 'name')->ignore($category?->id)],
            'extra_thru_position_ids' => ['nullable', 'array', 'max:5'],
            'extra_thru_position_ids.*' => ['integer', 'distinct', Rule::exists('positions', 'id')->whereNull('deleted_at')],
            'funds_check' => ['required', 'boolean'],
            'funds_check_position_id' => ['nullable', 'required_if:funds_check,true', 'integer', Rule::exists('positions', 'id')->whereNull('deleted_at')],
            'active' => ['required', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
        ], ['funds_check_position_id.required_if' => 'Choose the office that checks funds.']);

        return [
            'name' => trim($data['name']),
            'extra_thru_position_ids' => array_values(array_map('intval', $data['extra_thru_position_ids'] ?? [])) ?: null,
            'funds_check' => (bool) $data['funds_check'],
            'funds_check_position_id' => $data['funds_check'] ? (int) $data['funds_check_position_id'] : null,
            'active' => (bool) $data['active'],
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];
    }

    /** @return array{text: string, sort_order: int, active: bool} */
    private function phrase(Request $request): array
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'active' => ['required', 'boolean'],
        ]);

        return ['text' => trim($data['text']), 'sort_order' => (int) ($data['sort_order'] ?? 0), 'active' => (bool) $data['active']];
    }

    /** @return array<string, mixed> */
    private function letterhead(Request $request): array
    {
        $data = $request->validate([
            'organizational_unit_id' => ['nullable', 'integer', Rule::exists('organizational_units', 'id')],
            'line_1' => ['required', 'string', 'max:255'],
            'line_2' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'active' => ['required', 'boolean'],
        ]);

        return [...$data, 'active' => (bool) $data['active']];
    }

    /** @return array<string, mixed> */
    private function template(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['nullable', Rule::in(collect(MemoType::cases())->reject(fn (MemoType $type) => $type === MemoType::Custom)->map->value->all())],
            'body_html' => ['required', 'string', 'max:200000'],
            'active' => ['required', 'boolean'],
        ]);
        $body = $this->sanitizer->clean($data['body_html']);
        if ($this->sanitizer->text($body) === '') {
            throw ValidationException::withMessages(['body_html' => 'Write the template text.']);
        }

        return ['name' => trim($data['name']), 'type' => $data['type'] ?? null, 'body_html' => $body, 'active' => (bool) $data['active']];
    }

    /** @param array<string, mixed> $metadata */
    private function log(Request $request, string $action, Model $subject, array $metadata): void
    {
        $this->audit->log('settings', $action, $request->user(), class_basename($subject), $subject->getKey(), $metadata);
    }
}
