<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\OrganizationalUnit;
use App\Models\RetentionClass;
use App\Models\SubjectFile;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The file plan and its retention classes, kept by Records (FR-8.2, FR-8.6). Neither is ever deleted. */
class SubjectFileController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewRegistry', Memo::class);
        $term = trim((string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? ''));
        $like = '%'.addcslashes($term, '\\%_').'%';
        $page = SubjectFile::query()->with(['organizationalUnit', 'retentionClass'])
            ->when($term !== '', fn ($files) => $files->where(fn ($match) => $match->where('code', 'like', $like)->orWhere('title', 'like', $like)))
            ->orderByRaw("case when status = 'open' then 0 else 1 end")->orderBy('code')->paginate(50)->withQueryString();

        return Inertia::render('ememo/registry/files', [
            'files' => collect($page->items())->map(fn (SubjectFile $file) => [
                'id' => $file->id,
                'code' => $file->code,
                'title' => $file->title,
                'organizational_unit_id' => $file->organizational_unit_id,
                'unit' => $file->organizationalUnit?->name,
                'retention_class_id' => $file->retention_class_id,
                'retention' => $file->retentionClass?->summary(),
                'folios' => $file->next_folio - 1,
                'confidential' => $file->confidential,
                'open' => $file->status === 'open',
            ])->all(),
            'pagination' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'q' => $term,
            'classes' => RetentionClass::query()->orderBy('name')->get()->map(fn (RetentionClass $class) => [
                'id' => $class->id,
                'name' => $class->name,
                'retention_years' => $class->retention_years,
                'disposal_action' => $class->disposal_action,
                'description' => $class->description,
                'active' => $class->active,
                'summary' => $class->summary(),
            ])->all(),
            'actions' => collect(RetentionClass::ACTIONS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values()->all(),
            'units' => OrganizationalUnit::query()->where('active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (OrganizationalUnit $unit) => ['value' => $unit->id, 'label' => $unit->name])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('registry', Memo::class);
        $file = SubjectFile::query()->create([...$this->fileData($request), 'created_by_user_id' => $request->user()->id]);
        $this->audit->log('ememo', 'Opened a subject file', $request->user(), 'SubjectFile', $file->id, $file->only(['code', 'title', 'confidential', 'retention_class_id']));

        return back()->with('success', "Subject file {$file->code} opened.");
    }

    public function update(Request $request, SubjectFile $file): RedirectResponse
    {
        $this->authorize('registry', Memo::class);
        $data = $this->fileData($request, $file);
        if ($data['confidential'] && ! $file->confidential && $file->memos()->whereNotNull('folio_number')->where('confidential', false)->exists()) {
            throw ValidationException::withMessages(['confidential' => 'This file holds memos that are not confidential. Open a separate confidential file instead.']);
        }
        $before = $file->only(array_keys($data));
        $file->update($data);
        if ($file->wasChanged()) {
            $this->audit->log('ememo', 'Changed a subject file', $request->user(), 'SubjectFile', $file->id, ['before' => $before, 'after' => $file->only(array_keys($data))]);
        }

        return back()->with('success', "Subject file {$file->code} saved.");
    }

    public function storeClass(Request $request): RedirectResponse
    {
        $this->authorize('registry', Memo::class);
        $class = RetentionClass::query()->create($this->classData($request));
        $this->audit->log('ememo', 'Added a retention class', $request->user(), 'RetentionClass', $class->id, ['name' => $class->name, 'rule' => $class->summary()]);

        return back()->with('success', "Retention class {$class->name} added.");
    }

    public function updateClass(Request $request, RetentionClass $class): RedirectResponse
    {
        $this->authorize('registry', Memo::class);
        $data = $this->classData($request, $class);
        $before = $class->only(array_keys($data));
        $class->update($data);
        if ($class->wasChanged()) {
            $this->audit->log('ememo', 'Changed a retention class', $request->user(), 'RetentionClass', $class->id, ['before' => $before, 'after' => $class->only(array_keys($data))]);
        }

        return back()->with('success', "Retention class {$class->name} saved.");
    }

    /** @return array<string, mixed> */
    private function fileData(Request $request, ?SubjectFile $file = null): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:60', Rule::unique('subject_files', 'code')->ignore($file)],
            'title' => ['required', 'string', 'max:255'],
            'organizational_unit_id' => ['nullable', 'integer', Rule::exists('organizational_units', 'id')],
            // A class no longer offered stays on the files that already have it.
            'retention_class_id' => ['nullable', 'integer', Rule::exists('retention_classes', 'id')
                ->where(fn ($classes) => $classes->where(fn ($offered) => $offered->where('active', 1)->orWhere('id', $file?->retention_class_id)))],
            'confidential' => ['required', 'boolean'],
            'open' => ['required', 'boolean'],
        ], [
            'code.required' => 'Enter the file number.',
            'code.unique' => 'Another subject file has this number.',
            'title.required' => 'Enter the title of the file.',
            'retention_class_id.exists' => 'Choose a retention class from the list.',
        ]);

        return [
            'code' => trim($data['code']),
            'title' => trim($data['title']),
            'organizational_unit_id' => $data['organizational_unit_id'] ?? null,
            'retention_class_id' => $data['retention_class_id'] ?? null,
            'confidential' => (bool) $data['confidential'],
            'status' => $data['open'] ? 'open' : 'closed',
        ];
    }

    /** @return array<string, mixed> */
    private function classData(Request $request, ?RetentionClass $class = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('retention_classes', 'name')->ignore($class)],
            'disposal_action' => ['required', Rule::in(array_keys(RetentionClass::ACTIONS))],
            'retention_years' => ['nullable', 'required_unless:disposal_action,permanent', 'integer', 'min:1', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'active' => ['required', 'boolean'],
        ], [
            'name.required' => 'Enter a name.',
            'name.unique' => 'Another retention class has this name.',
            'retention_years.required_unless' => 'Enter how many years the memos are kept.',
        ]);

        return [
            'name' => trim($data['name']),
            'disposal_action' => $data['disposal_action'],
            'retention_years' => $data['disposal_action'] === 'permanent' ? null : (int) $data['retention_years'],
            'description' => $data['description'] ?? null,
            'active' => (bool) $data['active'],
        ];
    }
}
