<?php

namespace App\Services\Performance;

use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Staff performance table as an Excel workbook or a PDF. Text cells are
 * written as explicit strings, so a name such as "=SUM(...)" can never run
 * as a formula (RPT-006).
 */
class StaffPerformanceExport
{
    public const HEADINGS = [
        'Name', 'Title', 'Department', 'Division', 'Assigned', 'Completed',
        'Completed on time', 'Overdue', 'On-time rate', 'Average days to complete',
    ];

    /** @param list<array<string, mixed>> $rows */
    public function __construct(
        private array $rows,
        private string $scopeLabel,
        private string $periodLabel,
    ) {}

    /** @return list<list<string|int|null>> */
    public function table(): array
    {
        return array_map(fn (array $row) => [
            (string) $row['full_name'],
            (string) ($row['title'] ?? ''),
            (string) $row['department_name'],
            (string) $row['division_name'],
            (int) $row['assigned'],
            (int) $row['completed'],
            (int) $row['completed_on_time'],
            (int) $row['overdue'],
            $row['on_time_rate'] === null ? '—' : $row['on_time_rate'].'%',
            $row['average_days_to_complete'] === null ? '—' : (string) $row['average_days_to_complete'],
        ], $this->rows);
    }

    public function writeXlsx(string $path): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Staff performance');

        $sheet->setCellValueExplicit('A1', 'Staff performance', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('A2', $this->scopeLabel.' · '.$this->periodLabel, DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        foreach (self::HEADINGS as $column => $heading) {
            $sheet->setCellValueExplicit([$column + 1, 4], $heading, DataType::TYPE_STRING);
        }
        $sheet->getStyle('A4:J4')->getFont()->setBold(true);

        foreach ($this->table() as $index => $cells) {
            foreach ($cells as $column => $value) {
                $sheet->setCellValueExplicit(
                    [$column + 1, $index + 5],
                    $value,
                    is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING,
                );
            }
        }

        foreach (range('A', 'J') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $sheet->freezePane('A5');

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }

    public function pdf(): string
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html());
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        return (string) $dompdf->output();
    }

    public function html(): string
    {
        $e = fn (string|int|null $value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

        $head = implode('', array_map(fn (string $heading) => '<th>'.$e($heading).'</th>', self::HEADINGS));
        $body = implode('', array_map(
            fn (array $cells) => '<tr>'.implode('', array_map(
                fn ($value) => '<td'.(is_int($value) ? ' class="n"' : '').'>'.$e($value).'</td>',
                $cells,
            )).'</tr>',
            $this->table(),
        ));
        if ($body === '') {
            $body = '<tr><td colspan="10">No staff in this report.</td></tr>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            .'body{font-family:"DejaVu Sans",sans-serif;font-size:9px;color:#29261f}'
            .'h1{font-size:15px;margin:0 0 2px;color:#a61b1b}p{margin:0 0 10px;color:#706859}'
            .'table{width:100%;border-collapse:collapse}th,td{border:1px solid #e3dccb;padding:4px 5px;text-align:left}'
            .'th{background:#f6edc5}td.n{text-align:right}'
            .'</style></head><body>'
            .'<h1>Staff performance</h1><p>'.$e($this->scopeLabel).' · '.$e($this->periodLabel).' · Generated '.$e(now()->format('d/m/Y H:i')).'</p>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table>'
            .'</body></html>';
    }
}
