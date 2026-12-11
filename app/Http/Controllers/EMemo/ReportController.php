<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Services\AuditLogger;
use App\Services\EMemo\EMemoReportService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * e-Memo reports (§12): within the viewer's organisational scope, with
 * confidential memos as counts only. Exports are audited.
 */
class ReportController extends Controller
{
    public function __construct(private EMemoReportService $reports) {}

    public function index(Request $request, ?string $report = null): Response
    {
        $this->authorize('viewReports', Memo::class);
        abort_if($report !== null && ! array_key_exists($report, EMemoReportService::REPORTS), 404);
        $filters = $this->filters($request);
        $user = $request->user();

        return Inertia::render('ememo/reports/index', [
            'reports' => collect(EMemoReportService::REPORTS)->map(fn (array $report, string $key) => ['key' => $key, 'title' => $report[0], 'description' => $report[1]])->values(),
            'report' => $report,
            'filters' => $filters,
            'options' => $this->reports->options($user),
            'summary' => $report === null ? $this->reports->summary($user, $filters) : null,
            'result' => $report === null ? null : [
                ...$this->reports->run($report, $user, $filters),
                'title' => EMemoReportService::REPORTS[$report][0],
                'description' => EMemoReportService::REPORTS[$report][1],
                'limit' => EMemoReportService::SCREEN_LIMIT,
            ],
            'canExport' => $user->can('exportReports', Memo::class),
        ]);
    }

    public function export(Request $request, string $report, AuditLogger $audit): StreamedResponse|HttpResponse
    {
        $this->authorize('exportReports', Memo::class);
        abort_unless(array_key_exists($report, EMemoReportService::REPORTS), 404);
        $format = $request->validate(['format' => ['required', Rule::in(['xlsx', 'pdf'])]])['format'];
        $filters = $this->filters($request);
        $result = $this->reports->run($report, $request->user(), $filters, EMemoReportService::EXPORT_LIMIT);
        [$title] = EMemoReportService::REPORTS[$report];
        $audit->log('ememo', "Exported the {$title} report to ".($format === 'pdf' ? 'PDF' : 'Excel'), $request->user(), null, null, [
            'report' => $report,
            'filters' => $filters,
            'rows' => count($result['rows']),
            'confidential_counted' => $result['confidential'],
        ]);
        $name = "ememo-{$report}-".now()->format('Ymd-Hi');

        return $format === 'pdf' ? $this->pdf($title, $result, $filters, $name) : $this->excel($title, $result, $name);
    }

    /** @param array<string, mixed> $result */
    private function excel(string $title, array $result, string $name): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(mb_substr($title, 0, 31));
        foreach ($result['columns'] as $index => $column) {
            $sheet->setCellValueExplicit([$index + 1, 1], $column['label'], DataType::TYPE_STRING);
            $sheet->getColumnDimensionByColumn($index + 1)->setAutoSize(true);
        }
        $sheet->getStyle([1, 1, max(1, count($result['columns'])), 1])->getFont()->setBold(true);
        foreach ($result['rows'] as $line => $row) {
            foreach ($result['columns'] as $index => $column) {
                $value = $row[$column['key']] ?? '';
                // Explicit strings: a subject starting with "=" is never run as a formula.
                $sheet->setCellValueExplicit([$index + 1, $line + 2], is_int($value) || is_float($value) ? $value : (string) $value, is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        $after = count($result['rows']) + 3;
        foreach (array_filter([
            $result['confidential'] > 0 ? "{$result['confidential']} confidential memo(s) counted but not listed." : null,
            $result['note'],
        ]) as $offset => $line) {
            $sheet->setCellValueExplicit([1, $after + $offset], $line, DataType::TYPE_STRING);
        }
        $sheet->freezePane('A2');

        return response()->streamDownload(fn () => (new Xlsx($spreadsheet))->save('php://output'), "{$name}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $filters
     */
    private function pdf(string $title, array $result, array $filters, string $name): HttpResponse
    {
        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('ememo.report', [
            'title' => $title,
            'result' => $result,
            'period' => $this->reports->periodLabel($filters['period'] ?? null),
            'generated' => now()->timezone(config('ememo.timezone'))->format('j M Y H:i'),
        ])->render());
        $dompdf->setPaper('A4', count($result['columns']) > 5 ? 'landscape' : 'portrait');
        $dompdf->render();

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$name}.pdf\"",
        ]);
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        return array_filter($request->validate($this->reports->rules()), fn ($value) => $value !== null && $value !== '');
    }
}
