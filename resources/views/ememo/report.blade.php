<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 18mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #1f2937; }
        h1 { font-size: 14pt; margin: 0 0 2pt; }
        .meta { color: #6b7280; margin-bottom: 10pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 0.5pt solid #d1d5db; padding: 3pt 4pt; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; font-weight: bold; }
        td.num, th.num { text-align: right; }
        .note { margin-top: 8pt; color: #4b5563; }
        .empty { padding: 10pt; color: #6b7280; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>
    <div class="meta">Ministry of Education and Sports · e-Memo · {{ $period }} · generated {{ $generated }}</div>
    @if (count($result['rows']) === 0)
        <div class="empty">Nothing to report for these filters.</div>
    @else
        <table>
            <thead>
                <tr>
                    @foreach ($result['columns'] as $column)
                        <th class="{{ $column['numeric'] ? 'num' : '' }}">{{ $column['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($result['rows'] as $row)
                    <tr>
                        @foreach ($result['columns'] as $column)
                            <td class="{{ $column['numeric'] ? 'num' : '' }}">{{ $row[$column['key']] ?? '—' }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if ($result['confidential'] > 0)
        <div class="note">{{ $result['confidential'] }} confidential memo(s) counted but not listed.</div>
    @endif
    @if ($result['note'])
        <div class="note">{{ $result['note'] }}</div>
    @endif
</body>
</html>
