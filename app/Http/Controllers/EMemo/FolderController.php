<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoPriority;
use App\Enums\EMemo\MemoTag;
use App\Enums\EMemo\MemoType;
use App\Http\Controllers\Controller;
use App\Http\Controllers\EMemoController;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoSavedFilter;
use App\Services\AuditLogger;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoBringUpService;
use App\Services\EMemo\MemoFolders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Memo folders with filters and saved filters (FR-10.1, FR-10.4). */
class FolderController extends Controller
{
    private const FILTER_KEYS = ['q', 'tag', 'priority', 'type', 'action', 'since'];

    /** An export holds at most this many pages of 25 rows. */
    private const EXPORT_PAGES = 200;

    public function __construct(
        private MemoActorResolver $actors,
        private MemoFolders $folders,
        private MemoBringUpService $bringUps,
    ) {}

    /** The legacy "Memo inbox" menu entry. */
    public function inbox(Request $request): Response
    {
        if (! config('ememo.enabled')) {
            return app(EMemoController::class)->inbox();
        }

        return $this->show($request, 'inbox');
    }

    public function show(Request $request, string $folder): Response
    {
        abort_unless(MemoFolders::exists($folder), 404);
        $this->authorize('viewAny', Memo::class);
        $actor = $this->actors->for($request->user(), $request);
        $this->bringUps->fireDue($request->user());

        $filters = array_filter($request->only(self::FILTER_KEYS), fn ($value) => is_string($value) && trim($value) !== '');
        $page = $this->folders->page($folder, $actor, $filters, (int) $request->query('page', 1));
        [$label, $hint] = MemoFolders::FOLDERS[$folder];

        return Inertia::render('ememo/folder', [
            'folder' => ['key' => $folder, 'label' => $label, 'hint' => $hint],
            'filters' => (object) $filters,
            'rows' => collect($page->items())->map(fn (Memo $memo) => $this->folders->row($memo, $folder))->all(),
            'pagination' => [
                'total' => $page->total(),
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            'savedFilters' => MemoSavedFilter::query()->where('user_id', $request->user()->id)->where('folder', $folder)
                ->orderBy('name')->get()->map(fn (MemoSavedFilter $saved) => [
                    'id' => $saved->id,
                    'name' => $saved->name,
                    'filters' => (object) $saved->filters,
                ])->all(),
            'options' => [
                'tags' => [
                    ['value' => MemoTag::Green->value, 'label' => 'On track'],
                    ['value' => MemoTag::Orange->value, 'label' => 'Due soon'],
                    ['value' => MemoTag::Red->value, 'label' => 'Overdue'],
                    ['value' => MemoTag::Grey->value, 'label' => 'No clock running'],
                ],
                'priorities' => array_map(fn (MemoPriority $priority) => ['value' => $priority->value, 'label' => $priority->label()], MemoPriority::cases()),
                'types' => array_map(fn (MemoType $type) => ['value' => $type->value, 'label' => $type->label()], MemoType::cases()),
                'actions' => array_map(fn (MemoAction $action) => ['value' => $action->value, 'label' => $action->label()], MemoAction::cases()),
            ],
        ]);
    }

    /**
     * The folder as an Excel sheet (prototype "Export", FR-12): the rows the
     * person can see, with the same filters. Subjects, references and offices
     * only, never memo bodies or attachments. Every export is logged.
     */
    public function export(Request $request, string $folder, AuditLogger $audit): StreamedResponse
    {
        abort_unless(MemoFolders::exists($folder), 404);
        $this->authorize('viewAny', Memo::class);
        $actor = $this->actors->for($request->user(), $request);
        $filters = array_filter($request->only(self::FILTER_KEYS), fn ($value) => is_string($value) && trim($value) !== '');
        [$label] = MemoFolders::FOLDERS[$folder];

        $rows = [];
        for ($page = 1; $page <= self::EXPORT_PAGES; $page++) {
            $chunk = $this->folders->page($folder, $actor, $filters, $page);
            foreach ($chunk->items() as $memo) {
                $rows[] = $this->folders->row($memo, $folder);
            }
            if ($page >= $chunk->lastPage()) {
                break;
            }
        }
        $audit->log('ememo', "Exported the {$label} folder to Excel", $request->user(), null, null, [
            'folder' => $folder, 'filters' => $filters, 'rows' => count($rows),
        ]);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr($label, 0, 31));
        $headings = ['Reference', 'Subject', 'Type', 'From', 'With', 'Status', 'Deadline', 'Priority', 'Sent', 'Due', 'Days'];
        foreach ($headings as $column => $heading) {
            $sheet->setCellValueExplicit([$column + 1, 1], $heading, DataType::TYPE_STRING);
        }
        $sheet->getStyle('A1:K1')->getFont()->setBold(true);
        foreach ($rows as $index => $row) {
            $cells = [
                $row['reference'] ?? 'Draft', $row['subject'], $row['type'], $row['from'] ?? '', $row['with'] ?? '',
                $row['status']['label'], $row['tag']['label'], $row['priority']['label'], $row['date'] ?? '', $row['due'] ?? '', $row['days'] ?? '',
            ];
            foreach ($cells as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $index + 2], $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        foreach (range('A', 'K') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->freezePane('A2');

        return response()->streamDownload(fn () => (new Xlsx($spreadsheet))->save('php://output'), 'ememo-'.$folder.'-'.now()->format('Ymd-Hi').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function storeFilter(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Memo::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'folder' => ['required', Rule::in(array_keys(MemoFolders::FOLDERS))],
            'filters' => ['required', 'array'],
            'filters.*' => ['nullable', 'string', 'max:100'],
        ]);
        $filters = array_filter(
            array_intersect_key($data['filters'], array_flip(self::FILTER_KEYS)),
            fn ($value) => is_string($value) && trim($value) !== '',
        );
        if ($filters === []) {
            return back()->withErrors(['filters' => 'Set at least one filter before saving it.']);
        }
        if (MemoSavedFilter::query()->where('user_id', $request->user()->id)->count() >= 50) {
            return back()->withErrors(['name' => 'You can keep up to 50 saved filters. Delete one first.']);
        }

        MemoSavedFilter::query()->updateOrCreate(
            ['user_id' => $request->user()->id, 'folder' => $data['folder'], 'name' => trim($data['name'])],
            ['filters' => $filters],
        );

        return back()->with('success', 'Filter saved.');
    }

    public function destroyFilter(Request $request, MemoSavedFilter $filter): RedirectResponse
    {
        abort_unless($filter->user_id === $request->user()->id, 404);
        $filter->delete();

        return back()->with('success', 'Saved filter deleted.');
    }
}
