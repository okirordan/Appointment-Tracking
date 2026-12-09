<?php

namespace App\Services\EMemo;

use App\Models\EMemo\MemoAttachment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;
use ZipArchive;

/**
 * In-app previews of memo attachments, so officers can read a file without
 * downloading it. PDFs and images are shown as they are; Word documents and
 * spreadsheets are turned into a formatted, read-only HTML page (headings,
 * emphasis, lists, tables, pictures; sheets with their formatting). The page
 * carries no scripts and is served under a CSP that only allows inline
 * styles and embedded images.
 */
class MemoAttachmentPreviewer
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const MAX_ROWS = 1000;

    private const MAX_COLUMNS = 60;

    private const MAX_SHEETS = 12;

    private const MAX_IMAGE_BYTES = 4 * 1024 * 1024;

    /** pdf, image, document (docx), sheet (xlsx, xls), or none. */
    public function kind(MemoAttachment $attachment): string
    {
        $extension = strtolower(pathinfo((string) $attachment->original_name, PATHINFO_EXTENSION));
        $mime = strtolower((string) $attachment->mime);

        return match (true) {
            $extension === 'pdf' || $mime === 'application/pdf' => 'pdf',
            in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true) || in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true) => 'image',
            $extension === 'docx' => 'document',
            in_array($extension, ['xlsx', 'xls'], true) => 'sheet',
            default => 'none',
        };
    }

    /** The preview page for a document or spreadsheet. */
    public function html(MemoAttachment $attachment): string
    {
        $path = Storage::disk($attachment->disk)->path($attachment->path);
        $name = (string) $attachment->original_name;

        try {
            $body = match ($this->kind($attachment)) {
                'document' => $this->document($path),
                'sheet' => $this->sheets($path),
                default => null,
            };
        } catch (Throwable $exception) {
            report($exception);
            $body = null;
        }

        return $this->page($name, $body ?? '<div class="empty"><strong>This file could not be shown here.</strong><br>Download it to open it on your computer.</div>', $this->kind($attachment));
    }

    // ── Word documents ────────────────────────────────────────────────────

    private function document(string $path): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }
        try {
            $xml = $this->zipEntry($zip, 'word/document.xml');
            if ($xml === null) {
                return null;
            }
            $context = [
                'zip' => $zip,
                'styles' => $this->styleNames($this->zipEntry($zip, 'word/styles.xml')),
                'numbering' => $this->numberFormats($this->zipEntry($zip, 'word/numbering.xml')),
                'rels' => $this->relationships($this->zipEntry($zip, 'word/_rels/document.xml.rels')),
                'imageBytes' => 0,
            ];
            $dom = $this->dom($xml);
            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('w', self::W);
            $body = $xpath->query('/w:document/w:body')->item(0);
            if (! $body instanceof DOMElement) {
                return null;
            }

            $html = $this->blocks($body, $xpath, $context);

            return '<article class="doc">'.($html !== '' ? $html : '<p class="muted">This document has no text.</p>').'</article>';
        } finally {
            $zip->close();
        }
    }

    /** Paragraphs and tables in order, with list paragraphs grouped into lists. */
    private function blocks(DOMElement $parent, DOMXPath $xpath, array &$context): string
    {
        $html = '';
        $lists = []; // stack of [tag, level]
        $closeLists = function (int $toLevel = -1) use (&$lists, &$html) {
            while ($lists !== [] && end($lists)[1] > $toLevel) {
                $html .= '</'.array_pop($lists)[0].'>';
            }
        };

        foreach ($this->children($parent) as $node) {
            $name = $node->localName;
            if ($name === 'sdt') {
                $content = $xpath->query('w:sdtContent', $node)->item(0);
                if ($content instanceof DOMElement) {
                    $closeLists();
                    $html .= $this->blocks($content, $xpath, $context);
                }

                continue;
            }
            if ($name === 'tbl') {
                $closeLists();
                $html .= $this->table($node, $xpath, $context);

                continue;
            }
            if ($name !== 'p') {
                continue;
            }

            $numId = $this->attr($xpath->query('w:pPr/w:numPr/w:numId', $node)->item(0));
            if ($numId !== null && $numId !== '0') {
                $level = (int) ($this->attr($xpath->query('w:pPr/w:numPr/w:ilvl', $node)->item(0)) ?? 0);
                $format = $context['numbering'][$numId][$level] ?? 'bullet';
                $tag = $format === 'bullet' || $format === 'none' ? 'ul' : 'ol';
                $closeLists($level);
                if ($lists === [] || end($lists)[1] < $level || end($lists)[0] !== $tag) {
                    if ($lists !== [] && end($lists)[1] === $level) {
                        $html .= '</'.array_pop($lists)[0].'>';
                    }
                    $html .= '<'.$tag.($tag === 'ol' ? ' class="'.$this->listClass($format).'"' : '').'>';
                    $lists[] = [$tag, $level];
                }
                $html .= '<li>'.$this->inline($node, $xpath, $context).'</li>';

                continue;
            }

            $closeLists();
            $html .= $this->paragraph($node, $xpath, $context);
        }
        $closeLists();

        return $html;
    }

    private function paragraph(DOMElement $p, DOMXPath $xpath, array &$context): string
    {
        $styleId = $this->attr($xpath->query('w:pPr/w:pStyle', $p)->item(0)) ?? '';
        $style = strtolower($context['styles'][$styleId] ?? $styleId);
        $align = match ($this->attr($xpath->query('w:pPr/w:jc', $p)->item(0))) {
            'center' => 'center',
            'right', 'end' => 'right',
            'both', 'distribute' => 'justify',
            default => null,
        };
        $content = $this->inline($p, $xpath, $context);
        $attrs = $align ? ' style="text-align:'.$align.'"' : '';

        if (preg_match('/^heading\s*([1-6])$/', $style, $match) === 1) {
            $level = (int) $match[1];

            return $content === '' ? '' : "<h{$level}{$attrs}>{$content}</h{$level}>";
        }

        return match (true) {
            $style === 'title' => '<h1 class="title"'.$attrs.'>'.$content.'</h1>',
            $style === 'subtitle' => '<p class="subtitle"'.$attrs.'>'.$content.'</p>',
            str_contains($style, 'quote') => '<blockquote'.$attrs.'>'.$content.'</blockquote>',
            $content === '' => '<p class="blank">&nbsp;</p>',
            default => '<p'.$attrs.'>'.$content.'</p>',
        };
    }

    /** The runs, links and pictures inside a paragraph. */
    private function inline(DOMElement $p, DOMXPath $xpath, array &$context): string
    {
        $html = '';
        foreach ($this->children($p) as $node) {
            $html .= match ($node->localName) {
                'r' => $this->run($node, $xpath, $context),
                'hyperlink' => '<span class="link">'.$this->inline($node, $xpath, $context).'</span>',
                'ins', 'smartTag', 'customXml', 'fldSimple' => $this->inline($node, $xpath, $context),
                default => '',
            };
        }

        return $html;
    }

    private function run(DOMElement $run, DOMXPath $xpath, array &$context): string
    {
        $text = '';
        foreach ($this->children($run) as $node) {
            $text .= match ($node->localName) {
                't' => e($node->textContent),
                'tab' => '<span class="tab"></span>',
                'br' => $node->getAttributeNS(self::W, 'type') === 'page' ? '<hr class="page-break">' : '<br>',
                'drawing', 'pict' => $this->picture($node, $context),
                'noBreakHyphen' => '&#8209;',
                default => '',
            };
        }
        if ($text === '') {
            return '';
        }

        $props = $xpath->query('w:rPr', $run)->item(0);
        if (! $props instanceof DOMElement) {
            return $text;
        }
        $on = fn (string $tag) => ($el = $xpath->query("w:{$tag}", $props)->item(0)) instanceof DOMElement
            && ! in_array($el->getAttributeNS(self::W, 'val'), ['0', 'false', 'none'], true);
        $styles = [];
        $color = $this->attr($xpath->query('w:color', $props)->item(0));
        if ($color !== null && preg_match('/^[0-9A-Fa-f]{6}$/', $color) === 1 && strtoupper($color) !== '000000') {
            $styles[] = "color:#{$color}";
        }
        $highlight = $this->attr($xpath->query('w:highlight', $props)->item(0));
        if ($highlight !== null && $highlight !== 'none') {
            $styles[] = 'background:'.$this->highlight($highlight);
        }
        $size = $this->attr($xpath->query('w:sz', $props)->item(0));
        if ($size !== null && ctype_digit($size) && (int) $size >= 8 && (int) $size <= 144 && (int) $size !== 22 && (int) $size !== 24) {
            $styles[] = 'font-size:'.round((int) $size / 2, 1).'pt';
        }

        if ($on('b')) {
            $text = "<strong>{$text}</strong>";
        }
        if ($on('i')) {
            $text = "<em>{$text}</em>";
        }
        if ($on('u')) {
            $text = "<u>{$text}</u>";
        }
        if ($on('strike') || $on('dstrike')) {
            $text = "<s>{$text}</s>";
        }
        $vertical = $this->attr($xpath->query('w:vertAlign', $props)->item(0));
        if ($vertical === 'superscript') {
            $text = "<sup>{$text}</sup>";
        } elseif ($vertical === 'subscript') {
            $text = "<sub>{$text}</sub>";
        }
        if ($on('caps')) {
            $styles[] = 'text-transform:uppercase';
        }
        if ($on('smallCaps')) {
            $styles[] = 'font-variant:small-caps';
        }

        return $styles === [] ? $text : '<span style="'.implode(';', $styles).'">'.$text.'</span>';
    }

    /** A picture in the document, embedded as a data URI. */
    private function picture(DOMElement $drawing, array &$context): string
    {
        $blip = null;
        foreach ($drawing->getElementsByTagName('*') as $element) {
            if (in_array($element->localName, ['blip', 'imagedata'], true)) {
                $blip = $element;
                break;
            }
        }
        if (! $blip instanceof DOMElement) {
            return '';
        }
        $relId = $blip->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed')
            ?: $blip->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
        $target = $context['rels'][$relId] ?? null;
        if ($target === null) {
            return '';
        }
        $entry = 'word/'.ltrim(str_replace('../', '', $target), '/');
        $mime = match (strtolower(pathinfo($entry, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'bmp' => 'image/bmp',
            default => null,
        };
        $stat = $context['zip']->statName($entry);
        if ($mime === null || $stat === false || $stat['size'] > self::MAX_IMAGE_BYTES || 4 * self::MAX_IMAGE_BYTES < $context['imageBytes'] + $stat['size']) {
            return '<span class="muted">[picture]</span>';
        }
        $bytes = $context['zip']->getFromName($entry);
        if ($bytes === false) {
            return '';
        }
        $context['imageBytes'] += $stat['size'];

        return '<img src="data:'.$mime.';base64,'.base64_encode($bytes).'" alt="">';
    }

    private function table(DOMElement $table, DOMXPath $xpath, array &$context): string
    {
        // Lay the rows out on the grid so vertically merged cells become rowspans.
        $grid = [];
        foreach ($xpath->query('w:tr', $table) as $r => $row) {
            $column = 0;
            foreach ($xpath->query('w:tc', $row) as $cell) {
                $span = max(1, (int) ($this->attr($xpath->query('w:tcPr/w:gridSpan', $cell)->item(0)) ?? 1));
                $merge = $xpath->query('w:tcPr/w:vMerge', $cell)->item(0);
                $continues = $merge instanceof DOMElement && ! in_array($merge->getAttributeNS(self::W, 'val'), ['restart'], true);
                if ($continues) {
                    for ($up = $r - 1; $up >= 0; $up--) {
                        if (isset($grid[$up][$column]) && is_array($grid[$up][$column])) {
                            $grid[$up][$column]['rowspan']++;
                            break;
                        }
                    }
                    $grid[$r][$column] = 'merged';
                } else {
                    $shade = $this->attr($xpath->query('w:tcPr/w:shd', $cell)->item(0), 'fill');
                    $grid[$r][$column] = [
                        'html' => $this->blocks($cell, $xpath, $context),
                        'colspan' => $span,
                        'rowspan' => 1,
                        'shade' => $shade !== null && preg_match('/^[0-9A-Fa-f]{6}$/', $shade) === 1 && strtoupper($shade) !== 'FFFFFF' ? $shade : null,
                        'header' => $r === 0 && $xpath->query('w:trPr/w:tblHeader', $row)->length > 0,
                    ];
                }
                $column += $span;
            }
        }

        $html = '<div class="table-wrap"><table>';
        foreach ($grid as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                if (! is_array($cell)) {
                    continue;
                }
                $tag = $cell['header'] ? 'th' : 'td';
                $html .= '<'.$tag
                    .($cell['colspan'] > 1 ? ' colspan="'.$cell['colspan'].'"' : '')
                    .($cell['rowspan'] > 1 ? ' rowspan="'.$cell['rowspan'].'"' : '')
                    .($cell['shade'] ? ' style="background:#'.$cell['shade'].'"' : '')
                    .'>'.$cell['html'].'</'.$tag.'>';
            }
            $html .= '</tr>';
        }

        return $html.'</table></div>';
    }

    /** @return array<string, string> styleId => style name */
    private function styleNames(?string $xml): array
    {
        if ($xml === null) {
            return [];
        }
        $xpath = new DOMXPath($this->dom($xml));
        $xpath->registerNamespace('w', self::W);
        $names = [];
        foreach ($xpath->query('//w:style') as $style) {
            $id = $style->getAttributeNS(self::W, 'styleId');
            $name = $this->attr($xpath->query('w:name', $style)->item(0));
            if ($id !== '' && $name !== null) {
                $names[$id] = $name;
            }
        }

        return $names;
    }

    /** @return array<string, array<int, string>> numId => level => format (bullet, decimal, lowerLetter…) */
    private function numberFormats(?string $xml): array
    {
        if ($xml === null) {
            return [];
        }
        $xpath = new DOMXPath($this->dom($xml));
        $xpath->registerNamespace('w', self::W);
        $abstract = [];
        foreach ($xpath->query('//w:abstractNum') as $definition) {
            $levels = [];
            foreach ($xpath->query('w:lvl', $definition) as $level) {
                $levels[(int) $level->getAttributeNS(self::W, 'ilvl')] = $this->attr($xpath->query('w:numFmt', $level)->item(0)) ?? 'bullet';
            }
            $abstract[$definition->getAttributeNS(self::W, 'abstractNumId')] = $levels;
        }
        $formats = [];
        foreach ($xpath->query('//w:num') as $num) {
            $abstractId = $this->attr($xpath->query('w:abstractNumId', $num)->item(0));
            $formats[$num->getAttributeNS(self::W, 'numId')] = $abstract[$abstractId] ?? [];
        }

        return $formats;
    }

    /** @return array<string, string> relationship id => target */
    private function relationships(?string $xml): array
    {
        if ($xml === null) {
            return [];
        }
        $rels = [];
        foreach ($this->dom($xml)->getElementsByTagName('Relationship') as $rel) {
            if ($rel->getAttribute('TargetMode') !== 'External') {
                $rels[$rel->getAttribute('Id')] = $rel->getAttribute('Target');
            }
        }

        return $rels;
    }

    private function listClass(string $format): string
    {
        return match ($format) {
            'lowerLetter' => 'lower-alpha',
            'upperLetter' => 'upper-alpha',
            'lowerRoman' => 'lower-roman',
            'upperRoman' => 'upper-roman',
            default => 'decimal',
        };
    }

    private function highlight(string $name): string
    {
        return [
            'yellow' => '#fff3a3', 'green' => '#c8f2c2', 'cyan' => '#c4eef5', 'magenta' => '#f6c6f0',
            'blue' => '#c7d7fb', 'red' => '#f9c4c4', 'darkYellow' => '#e9d98a', 'lightGray' => '#e4e4e4',
            'darkGray' => '#bdbdbd', 'darkGreen' => '#a9d8a2', 'darkCyan' => '#a1d8df', 'darkBlue' => '#a9bdf0',
            'darkRed' => '#e5a5a5', 'darkMagenta' => '#e2a9da', 'black' => '#d9d9d9',
        ][$name] ?? '#fff3a3';
    }

    // ── Spreadsheets ──────────────────────────────────────────────────────

    private function sheets(string $path): ?string
    {
        $reader = IOFactory::createReaderForFile($path);
        $book = $reader->load($path);
        $sheets = array_slice($book->getAllSheets(), 0, self::MAX_SHEETS);
        if ($sheets === []) {
            return null;
        }

        $tabs = '';
        $panels = '';
        foreach ($sheets as $index => $sheet) {
            $id = 'sheet-'.$index;
            $tabs .= '<input type="radio" name="sheet" id="'.$id.'"'.($index === 0 ? ' checked' : '').'>'
                .'<label for="'.$id.'">'.e($sheet->getTitle()).'</label>';
            $panels .= '<section class="sheet" data-for="'.$id.'">'.$this->sheet($sheet).'</section>';
        }
        $book->disconnectWorksheets();

        // One radio per sheet switches the visible table without any script.
        $rules = '';
        foreach (array_keys($sheets) as $index) {
            $rules .= "#sheet-{$index}:checked ~ .panels .sheet[data-for=\"sheet-{$index}\"]{display:block}"
                ."#sheet-{$index}:checked + label{background:#fff;color:#7a1f1d;border-color:#d9d3c6;border-bottom-color:#fff;font-weight:700}";
        }

        return '<div class="book">'.(count($sheets) > 1 ? '' : '<style>.book>label{display:none}</style>')
            .'<style>'.$rules.'</style>'.$tabs.'<div class="panels">'.$panels.'</div></div>';
    }

    private function sheet(Worksheet $sheet): string
    {
        $lastRow = min($sheet->getHighestDataRow(), self::MAX_ROWS);
        $lastColumn = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), self::MAX_COLUMNS);
        $truncated = $sheet->getHighestDataRow() > self::MAX_ROWS || Coordinate::columnIndexFromString($sheet->getHighestDataColumn()) > self::MAX_COLUMNS;

        // Merged ranges: the top-left cell spans, the others are skipped.
        $spans = [];
        $skip = [];
        foreach ($sheet->getMergeCells() as $range) {
            [[$c1, $r1], [$c2, $r2]] = Coordinate::rangeBoundaries($range);
            $spans["{$c1}:{$r1}"] = [$c2 - $c1 + 1, $r2 - $r1 + 1];
            for ($r = $r1; $r <= $r2; $r++) {
                for ($c = $c1; $c <= $c2; $c++) {
                    if ($r !== $r1 || $c !== $c1) {
                        $skip["{$c}:{$r}"] = true;
                    }
                }
            }
        }

        $html = '<div class="grid-wrap"><table class="grid"><thead><tr><th class="corner"></th>';
        for ($c = 1; $c <= $lastColumn; $c++) {
            $html .= '<th>'.Coordinate::stringFromColumnIndex($c).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        for ($r = 1; $r <= $lastRow; $r++) {
            $html .= '<tr><th class="row">'.$r.'</th>';
            for ($c = 1; $c <= $lastColumn; $c++) {
                if (isset($skip["{$c}:{$r}"])) {
                    continue;
                }
                $cell = $sheet->getCell([$c, $r]);
                try {
                    $value = (string) $cell->getFormattedValue();
                } catch (Throwable) {
                    $value = (string) ($cell->getOldCalculatedValue() ?? '');
                }
                $style = $sheet->getStyle([$c, $r]);
                $css = [];
                $font = $style->getFont();
                if ($font->getBold()) {
                    $css[] = 'font-weight:700';
                }
                if ($font->getItalic()) {
                    $css[] = 'font-style:italic';
                }
                $rgb = $font->getColor()->getRGB();
                if ($rgb !== '' && strtoupper($rgb) !== '000000' && preg_match('/^[0-9A-Fa-f]{6}$/', $rgb) === 1) {
                    $css[] = "color:#{$rgb}";
                }
                if ($style->getFill()->getFillType() === Fill::FILL_SOLID) {
                    $fill = $style->getFill()->getStartColor()->getRGB();
                    if (preg_match('/^[0-9A-Fa-f]{6}$/', $fill) === 1 && strtoupper($fill) !== 'FFFFFF') {
                        $css[] = "background:#{$fill}";
                    }
                }
                $align = $style->getAlignment()->getHorizontal();
                if (in_array($align, [Alignment::HORIZONTAL_CENTER, Alignment::HORIZONTAL_CENTER_CONTINUOUS], true)) {
                    $css[] = 'text-align:center';
                } elseif ($align === Alignment::HORIZONTAL_RIGHT || ($align === Alignment::HORIZONTAL_GENERAL && is_numeric($cell->getCalculatedValue() ?? null))) {
                    $css[] = 'text-align:right';
                }
                $span = $spans["{$c}:{$r}"] ?? null;
                $html .= '<td'
                    .($span && $span[0] > 1 ? ' colspan="'.$span[0].'"' : '')
                    .($span && $span[1] > 1 ? ' rowspan="'.$span[1].'"' : '')
                    .($css !== [] ? ' style="'.implode(';', $css).'"' : '')
                    .'>'.nl2br(e($value)).'</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';

        if ($lastRow === 0 || ($lastRow === 1 && $lastColumn === 1 && trim((string) $sheet->getCell('A1')->getValue()) === '')) {
            return '<p class="muted pad">This sheet is empty.</p>';
        }

        return $html.($truncated ? '<p class="muted pad">Showing the first '.self::MAX_ROWS.' rows and '.self::MAX_COLUMNS.' columns. Download the file to see all of it.</p>' : '');
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function page(string $name, string $body, string $kind): string
    {
        $title = e($name);
        $css = <<<'CSS'
*{box-sizing:border-box}html,body{margin:0}
body{background:#eceae4;color:#22201c;font:15px/1.6 "Segoe UI",Calibri,"Helvetica Neue",Arial,sans-serif;-webkit-font-smoothing:antialiased}
.doc{max-width:816px;min-height:calc(100vh - 48px);margin:24px auto;padding:72px 84px;background:#fff;border-radius:4px;box-shadow:0 1px 2px rgba(0,0,0,.06),0 12px 40px rgba(34,32,28,.12)}
.doc p{margin:0 0 10px}.doc p.blank{margin:0;line-height:1.1}.doc h1,.doc h2,.doc h3,.doc h4,.doc h5,.doc h6{margin:22px 0 10px;line-height:1.25;color:#1b1a17}
.doc h1{font-size:24px}.doc h1.title{font-size:30px;margin-top:0}.doc h2{font-size:20px}.doc h3{font-size:17px}.doc h4,.doc h5,.doc h6{font-size:15px}
.doc .subtitle{color:#6b655a;font-size:17px}.doc blockquote{margin:12px 0;padding:6px 16px;border-left:3px solid #c9a227;color:#4a463e;background:#faf8f2}
.doc ul,.doc ol{margin:0 0 10px;padding-left:28px}.doc li{margin:2px 0}.doc ol.lower-alpha{list-style:lower-alpha}.doc ol.upper-alpha{list-style:upper-alpha}.doc ol.lower-roman{list-style:lower-roman}.doc ol.upper-roman{list-style:upper-roman}
.doc img{max-width:100%;height:auto;vertical-align:middle}.doc .tab{display:inline-block;width:3em}.doc .link{color:#1d4ed8;text-decoration:underline}
.doc hr.page-break{border:0;border-top:1px dashed #d4cfc4;margin:28px -84px}
.table-wrap{overflow-x:auto;margin:6px 0 14px}.doc table{border-collapse:collapse;width:100%}.doc td,.doc th{border:1px solid #c9c3b6;padding:6px 8px;vertical-align:top;text-align:left}.doc th{background:#f4f1ea}.doc td p,.doc th p{margin:0 0 4px}
.book{padding:16px 16px 24px}.book>input{position:absolute;opacity:0;pointer-events:none}
.book>label{display:inline-block;margin:0 2px -1px 0;padding:7px 14px;border:1px solid transparent;border-radius:6px 6px 0 0;color:#5f5a50;cursor:pointer;font-size:13px;background:#e2dfd7}
.panels{background:#fff;border:1px solid #d9d3c6;border-radius:0 8px 8px 8px;box-shadow:0 8px 28px rgba(34,32,28,.08);overflow:hidden}
.sheet{display:none}.grid-wrap{overflow:auto;max-height:calc(100vh - 110px)}
.grid{border-collapse:separate;border-spacing:0;font:13px/1.4 "Segoe UI",Calibri,Arial,sans-serif;min-width:100%}
.grid td{border-right:1px solid #e7e3da;border-bottom:1px solid #e7e3da;padding:4px 8px;white-space:nowrap;max-width:420px;overflow:hidden;text-overflow:ellipsis;background:#fff}
.grid thead th{position:sticky;top:0;z-index:2;background:#f4f1ea;color:#6b655a;font-weight:600;font-size:12px;padding:4px 8px;border-right:1px solid #ddd8cc;border-bottom:1px solid #d4cfc4}
.grid th.row{position:sticky;left:0;z-index:1;background:#f4f1ea;color:#6b655a;font-weight:600;font-size:12px;text-align:center;padding:4px 8px;border-right:1px solid #d4cfc4;border-bottom:1px solid #e7e3da}
.grid th.corner{left:0;z-index:3}
.muted{color:#7b756a}.pad{padding:10px 14px;margin:0}
.empty{max-width:520px;margin:15vh auto;padding:36px 28px;text-align:center;color:#5f5a50;background:#fff;border-radius:10px;box-shadow:0 10px 32px rgba(34,32,28,.1);line-height:1.7}
@media (max-width:760px){.doc{margin:0;padding:28px 22px;border-radius:0;min-height:100vh}.doc hr.page-break{margin:22px -22px}}
CSS;

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.$title.'</title><style>'.$css.'</style></head><body class="kind-'.e($kind).'">'.$body.'</body></html>';
    }

    private function zipEntry(ZipArchive $zip, string $name): ?string
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > 20 * 1024 * 1024) {
            return null;
        }
        $contents = $zip->getFromName($name);

        return $contents === false ? null : $contents;
    }

    private function dom(string $xml): DOMDocument
    {
        $dom = new DOMDocument;
        // Office parts never carry a DTD: refuse one rather than expand entities from an untrusted file.
        if (stripos($xml, '<!DOCTYPE') !== false) {
            return $dom;
        }
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);

        return $dom;
    }

    /** @return list<DOMElement> */
    private function children(DOMNode $node): array
    {
        $children = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[] = $child;
            }
        }

        return $children;
    }

    private function attr(?DOMNode $node, string $name = 'val'): ?string
    {
        if (! $node instanceof DOMElement) {
            return null;
        }
        $value = $node->getAttributeNS(self::W, $name);

        return $value === '' ? null : $value;
    }
}
