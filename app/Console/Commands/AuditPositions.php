<?php

namespace App\Console\Commands;

use App\Services\PositionAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AuditPositions extends Command
{
    protected $signature = 'ats:audit-positions {--output= : Where to save the report (default: storage/app/private/reports)}';

    protected $description = 'Report duplicate, vacant and wrongly linked positions, with a recommended fix for each. Changes nothing.';

    private const HEADINGS = ['No.', 'Finding', 'Position ID', 'Position', 'Office', 'Department', 'Current holder(s)', 'Recommended fix', 'What to do', 'Approve? (Yes / No)', 'Your comment'];

    private const WIDTHS = [6, 42, 10, 40, 36, 40, 34, 16, 60, 14, 30];

    public function handle(PositionAudit $audit): int
    {
        $sections = $audit->run();
        $path = $this->option('output') ?: storage_path('app/private/reports/position-audit-'.now()->format('Y-m-d').'.xlsx');
        File::ensureDirectoryExists(dirname($path));

        $book = new Spreadsheet;
        $this->summary($book->getActiveSheet()->setTitle('Summary'), $sections);
        foreach ($sections as $key => $section) {
            $this->section($book->createSheet()->setTitle($section['title']), $section, $key === 'no_position');
        }
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);

        $this->table(['Section', 'Findings', 'Recommended'], array_map(fn (array $section) => [$section['title'], count($section['rows']), $this->fixes($section['rows'])], array_values($sections)));
        $this->info("Report saved to {$path}. No data was changed.");

        return self::SUCCESS;
    }

    /** @param  array<string, array{title: string, note: string, rows: list<array<string, string|int>>}>  $sections */
    private function summary(Worksheet $sheet, array $sections): void
    {
        $sheet->setCellValue('A1', 'Position audit');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->setCellValue('A2', 'Checked on '.now()->format('j F Y').'. No data was changed. Mark each row Yes or No on the other sheets; only approved fixes will be made.');
        $sheet->fromArray(['Section', 'Findings', 'Recommended fixes', 'What it means'], null, 'A4');
        $line = 5;
        foreach ($sections as $section) {
            $sheet->fromArray([$section['title'], count($section['rows']), $this->fixes($section['rows']), $section['note']], null, "A{$line}", true);
            $sheet->getCell("A{$line}")->getHyperlink()->setUrl("sheet://'{$section['title']}'!A1");
            $line++;
        }
        foreach (['A' => 28, 'B' => 11, 'C' => 46, 'D' => 90] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $this->heading($sheet, 'A4:D4');
        $sheet->getStyle('A5:D'.($line - 1))->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
    }

    /** @param  array{title: string, note: string, rows: list<array<string, string|int>>}  $section */
    private function section(Worksheet $sheet, array $section, bool $people): void
    {
        $sheet->fromArray($people ? array_replace(self::HEADINGS, [2 => 'User ID', 3 => 'Officer', 4 => 'Job title']) : self::HEADINGS, null, 'A1');
        foreach ($section['rows'] as $index => $row) {
            $line = $index + 2;
            $sheet->setCellValue("A{$line}", $index + 1);
            foreach (['B' => 'finding', 'C' => 'id', 'D' => 'record', 'E' => 'office', 'F' => 'department', 'G' => 'holders', 'H' => 'fix', 'I' => 'advice'] as $column => $key) {
                // Names and titles are text, never formulas.
                $sheet->setCellValueExplicit("{$column}{$line}", $row[$key], is_int($row[$key]) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        if ($section['rows'] === []) {
            $sheet->setCellValue('B2', 'Nothing found.');
        }
        foreach (self::WIDTHS as $index => $width) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        $last = max(2, count($section['rows']) + 1);
        $this->heading($sheet, 'A1:K1');
        $sheet->getStyle("A2:K{$last}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:K{$last}");
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
    }

    private function heading(Worksheet $sheet, string $range): void
    {
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF982D2B');
        $style->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
    }

    /** @param  list<array<string, string|int>>  $rows */
    private function fixes(array $rows): string
    {
        return collect($rows)->countBy('fix')->map(fn (int $count, string $fix) => "{$fix} {$count}")->implode(', ') ?: 'None';
    }
}
