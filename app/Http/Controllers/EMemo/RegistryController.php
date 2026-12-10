<?php

namespace App\Http\Controllers\EMemo;

use App\Contracts\EMemo\EdrmsExporter;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\Position;
use App\Models\SubjectFile;
use App\Services\AuditLogger;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDisposalService;
use App\Services\EMemo\MemoFilingService;
use App\Services\EMemo\MemoRegistryService;
use App\Services\EMemo\MemoSearchIndexer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Records' pages (E8): the registry desk with its unfiled queue, scan-in of
 * paper memos, and the memo register. Confidential memos are counted, never
 * listed, searched or exported here (BR-15).
 */
class RegistryController extends Controller
{
    private const EXPORT_LIMIT = 10000;

    public function __construct(
        private MemoActorResolver $actors,
        private MemoRegistryService $registry,
    ) {}

    public function index(MemoDisposalService $disposal, EdrmsExporter $edrms, EMemoSettings $settings): Response
    {
        $this->authorize('viewRegistry', Memo::class);
        $page = $this->registry->unfiled()->orderBy('dispatched_at')->orderBy('id')->paginate(25);
        $suggested = $this->registry->suggestions(collect($page->items()));

        return Inertia::render('ememo/registry/index', [
            'counts' => [...$this->registry->counts(), 'due_for_disposal' => $disposal->due()->count()],
            'unfiled' => collect($page->items())->map(fn (Memo $memo) => [
                'uuid' => $memo->uuid,
                'reference' => $memo->reference,
                'subject' => $memo->subject,
                'from' => $memo->origin_label,
                'date' => $this->date($memo->dispatched_at),
                'suggested' => $suggested[$memo->id] ?? null,
                'url' => route('ememo.show', $memo),
            ])->all(),
            'pagination' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'files' => SubjectFile::query()->where('status', 'open')->where('confidential', false)->orderBy('code')->get()
                ->map(fn (SubjectFile $file) => ['value' => $file->id, 'label' => "{$file->code} · {$file->title}", 'next_folio' => $file->next_folio])->all(),
            'series' => $this->registry->series(),
            'subjectFiles' => SubjectFile::query()->where('status', 'open')->with('retentionClass')->orderBy('code')->limit(8)->get()
                ->map(fn (SubjectFile $file) => [
                    'id' => $file->id, 'code' => $file->code, 'title' => $file->title,
                    'folios' => $file->next_folio - 1, 'retention' => $file->retentionClass?->summary(),
                ])->all(),
            'edrmsConnected' => $edrms->available(),
            'maxScanMb' => round($settings->attachmentMaxKb() / 1024, 1),
        ]);
    }

    /** FR-8.3: file a memo from the queue, or move one already filed (with a reason). */
    public function file(Request $request, Memo $memo, MemoFilingService $filing): RedirectResponse
    {
        $this->authorize('fileInRegistry', $memo);
        $data = $request->validate([
            'subject_file_id' => ['required', 'integer', Rule::exists('subject_files', 'id')],
            'reason' => ['nullable', 'string', 'max:500'],
        ], ['subject_file_id.required' => 'Choose a subject file.', 'subject_file_id.exists' => 'Choose a subject file from the list.']);

        $file = SubjectFile::query()->findOrFail($data['subject_file_id']);
        $folio = $filing->file($memo, $file, $this->actors->for($request->user(), $request), $data['reason'] ?? null);

        return back()->with('success', "{$memo->reference} filed on {$file->code} as folio {$folio}.");
    }

    /** FR-8.5: register a paper memo from its scan. */
    public function scan(Request $request, EMemoSettings $settings): RedirectResponse
    {
        $this->authorize('registry', Memo::class);
        $office = Rule::exists('positions', 'id')->where('active', 1)->whereNull('deleted_at');
        $data = $request->validate([
            'scan' => ['required', 'file', 'mimes:pdf', 'max:'.$settings->attachmentMaxKb()],
            'original_reference' => ['nullable', 'string', 'max:150'],
            'original_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now()->timezone(config('ememo.timezone'))->format('Y-m-d')],
            'from_position_id' => ['required', 'integer', $office],
            'to_position_id' => ['required', 'integer', 'different:from_position_id', $office],
            'subject' => ['required', 'string', 'max:255'],
        ], [
            'scan.required' => 'Add the scanned memo.',
            'scan.mimes' => 'The scan must be a PDF.',
            'original_date.required' => 'Enter the date on the memo.',
            'original_date.before_or_equal' => 'The date on the memo cannot be in the future.',
            'from_position_id.required' => 'Choose the office the memo is from.',
            'to_position_id.required' => 'Choose the office the memo is to.',
            'to_position_id.different' => 'The memo cannot be from and to the same office.',
            'subject.required' => 'Enter the subject.',
        ]);

        $memo = $this->registry->scanIn(
            $this->actors->for($request->user(), $request),
            Position::query()->with('organizationalUnit')->findOrFail($data['from_position_id']),
            Position::query()->with('organizationalUnit')->findOrFail($data['to_position_id']),
            $data,
            $request->file('scan'),
        );

        return back()->with('success', "Paper memo registered as {$memo->reference} and routed to the addressee.");
    }

    /** FR-8.4: every memo issued or scanned in, with where it is filed. */
    public function register(Request $request): Response
    {
        $this->authorize('viewRegistry', Memo::class);
        $filters = $this->filters($request);
        $page = $this->registerQuery($filters)->paginate(50)->withQueryString();

        return Inertia::render('ememo/registry/register', [
            'rows' => collect($page->items())->map(fn (Memo $memo) => [...$this->row($memo), 'uuid' => $memo->uuid, 'url' => route('ememo.show', $memo)])->all(),
            'pagination' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
            'filters' => (object) $filters,
            'types' => array_map(fn (MemoType $type) => ['value' => $type->value, 'label' => $type->label()], MemoType::cases()),
            // A fixed total: counting confidential memos per search would give their content away.
            'confidential' => Memo::query()->whereNotNull('dispatched_at')->where('confidential', true)->count(),
        ]);
    }

    /** The register as shown, to Excel: details only, never bodies or attachments. Every export is logged. */
    public function export(Request $request, AuditLogger $audit): StreamedResponse|RedirectResponse
    {
        $this->authorize('viewRegistry', Memo::class);
        $filters = $this->filters($request);
        $total = $this->registerQuery($filters)->count();
        if ($total > self::EXPORT_LIMIT) {
            return back()->with('error', 'This is '.number_format($total).' memos. An export holds up to '.number_format(self::EXPORT_LIMIT).', so choose a shorter period.');
        }
        $rows = $this->registerQuery($filters)->get()->map(fn (Memo $memo) => $this->row($memo))->values();
        $audit->log('ememo', 'Exported the memo register to Excel', $request->user(), null, null, ['filters' => $filters, 'rows' => $rows->count()]);

        $columns = [
            'reference' => 'Reference', 'date' => 'Date', 'type' => 'Type', 'subject' => 'Subject', 'from' => 'From', 'to' => 'To',
            'status' => 'Status', 'file' => 'Subject file', 'folio' => 'Folio', 'original_reference' => 'Original reference', 'original_date' => 'Original date',
        ];
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Memo register');
        foreach (array_values($columns) as $index => $heading) {
            $sheet->setCellValueExplicit([$index + 1, 1], $heading, DataType::TYPE_STRING);
            $sheet->getColumnDimensionByColumn($index + 1)->setAutoSize(true);
        }
        $sheet->getStyle('A1:K1')->getFont()->setBold(true);
        foreach ($rows as $line => $row) {
            foreach (array_keys($columns) as $index => $key) {
                // Explicit strings: a subject starting with "=" is never run as a formula.
                $sheet->setCellValueExplicit([$index + 1, $line + 2], $row[$key] ?? '', is_int($row[$key]) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        $sheet->freezePane('A2');

        return response()->streamDownload(fn () => (new Xlsx($spreadsheet))->save('php://output'), 'memo-register-'.now()->format('Ymd-Hi').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** @return array<string, string> */
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::enum(MemoType::class)],
            'show' => ['nullable', Rule::in(['filed', 'unfiled', 'paper'])],
            'since' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return array_filter($data, fn ($value) => is_string($value) && trim($value) !== '');
    }

    /**
     * @param  array<string, string>  $filters
     * @return Builder<Memo>
     */
    private function registerQuery(array $filters): Builder
    {
        $day = fn (string $date) => CarbonImmutable::parse($date, config('ememo.timezone'))->startOfDay()->timezone(config('app.timezone'));
        $query = Memo::query()->whereNotNull('memos.dispatched_at')->where('memos.confidential', false)
            ->with(['subjectFile', 'parties'])
            ->when($filters['type'] ?? null, fn (Builder $memos, string $type) => $memos->where('memos.type', $type))
            ->when($filters['since'] ?? null, fn (Builder $memos, string $date) => $memos->where('memos.dispatched_at', '>=', $day($date)))
            ->when($filters['until'] ?? null, fn (Builder $memos, string $date) => $memos->where('memos.dispatched_at', '<', $day($date)->addDay()));
        match ($filters['show'] ?? null) {
            'filed' => $query->whereNotNull('memos.folio_number'),
            'unfiled' => $query->whereNull('memos.folio_number'),
            'paper' => $query->where('memos.paper_origin', true),
            default => null,
        };
        if (isset($filters['q'])) {
            app(MemoSearchIndexer::class)->apply($query, $filters['q']);
        }

        return $query->orderByDesc('memos.dispatched_at')->orderByDesc('memos.id');
    }

    /** @return array<string, int|string|null> */
    private function row(Memo $memo): array
    {
        return [
            'reference' => $memo->reference,
            'date' => $this->date($memo->dispatched_at),
            'type' => $memo->paper_origin ? 'Paper memo' : $memo->typeLabel(),
            'subject' => $memo->subject,
            'from' => $memo->origin_label,
            'to' => $memo->parties->where('role', MemoPartyRole::To)->sortBy('sequence')->pluck('label_snapshot')->implode('; '),
            'status' => $memo->disposed_at !== null ? 'Disposed' : $memo->status->label(),
            'file' => $memo->folio_number === null ? null : $memo->subjectFile?->code,
            'folio' => $memo->folio_number === null ? null : (int) $memo->folio_number,
            'original_reference' => $memo->original_reference,
            'original_date' => $memo->original_date?->format('j M Y'),
        ];
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->timezone(config('ememo.timezone'))->format('j M Y');
    }
}
