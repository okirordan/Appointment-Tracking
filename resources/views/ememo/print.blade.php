<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $memo['reference'] ?? 'Draft memo' }} — {{ $memo['type']['label'] }}</title>
    <style>
        /* Shared by the browser print view and dompdf, so layout uses tables, not grid. */
        @page { size: A4; margin: 16mm 16mm 18mm; }
        * { box-sizing: border-box; }
        body { margin: 0; background: {{ $pdf ? '#fff' : '#f2f0eb' }}; color: #1f1d1a; font-family: 'DejaVu Sans', 'Instrument Sans', Arial, sans-serif; font-size: 11.5pt; line-height: 1.45; }
        .toolbar { position: sticky; top: 0; display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 10px 20px; background: #fff; border-bottom: 1px solid #d9d3c6; font-size: 10pt; }
        .toolbar a, .toolbar button { border: 1px solid #1f1d1a; background: #1f1d1a; color: #fff; padding: 8px 14px; font: inherit; font-weight: bold; cursor: pointer; text-decoration: none; }
        .toolbar a.secondary { background: #fff; color: #1f1d1a; }
        .sheet { position: relative; width: 210mm; min-height: 270mm; margin: {{ $pdf ? '0' : '18px auto' }}; padding: {{ $pdf ? '0' : '16mm' }}; background: #fff; {{ $pdf ? '' : 'border: 1px solid #d9d3c6;' }} overflow: hidden; }
        .masthead { width: 100%; border-collapse: collapse; }
        .masthead td { vertical-align: middle; text-align: center; }
        .crest { width: 62px; height: auto; }
        .country { margin: 6px 0 0; font-size: 8.5pt; letter-spacing: .12em; text-transform: uppercase; color: #5f5a50; }
        .ministry { margin: 2px 0; font-size: 15pt; font-weight: bold; text-transform: uppercase; letter-spacing: .02em; }
        .unit { margin: 0; font-size: 10.5pt; }
        .address { margin: 2px 0 0; font-size: 8.5pt; color: #5f5a50; }
        .flag { width: 100%; height: 5px; margin: 10px 0 8px; border-collapse: collapse; }
        .flag td { height: 5px; padding: 0; }
        .mtype { margin: 6px 0 12px; text-align: center; font-size: 13pt; font-weight: bold; letter-spacing: .14em; text-decoration: underline; }
        .hdr { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .hdr th { width: 86px; padding: 3px 8px 3px 0; text-align: left; vertical-align: top; font-weight: bold; }
        .hdr td { padding: 3px 0; vertical-align: top; }
        .ref { font-family: 'DejaVu Sans Mono', 'Source Code Pro', monospace; font-size: 10.5pt; }
        .rule { border: 0; border-top: 1.5px solid #1f1d1a; margin: 6px 0 10px; }
        .subject { margin: 0 0 12px; font-weight: bold; text-transform: uppercase; text-decoration: underline; }
        .body p { margin: 0 0 9px; text-align: justify; }
        .body table { width: 100%; border-collapse: collapse; margin: 8px 0; }
        .body th, .body td { border: 1px solid #8d877b; padding: 4px 6px; vertical-align: top; }
        .body blockquote { margin: 6px 0 9px 18px; padding-left: 10px; border-left: 2px solid #b4ad9f; }
        .sig { margin-top: 26px; }
        .sig img { height: 54px; width: auto; }
        .sig .office { font-weight: bold; text-transform: uppercase; }
        .sig .statement { font-size: 9pt; color: #5f5a50; }
        .pending { display: inline-block; border: 1px dashed #8d877b; padding: 4px 10px; font-size: 9pt; color: #5f5a50; }
        .attachments { margin-top: 18px; font-size: 9.5pt; }
        .attachments h2 { margin: 0 0 4px; font-size: 10pt; text-transform: uppercase; }
        .attachments ol { margin: 0; padding-left: 18px; }
        .watermark { position: absolute; top: 42%; left: 4%; width: 92%; text-align: center; font-size: 64pt; font-weight: bold; color: rgba(152, 45, 43, .12); transform: rotate(-30deg); letter-spacing: .1em; z-index: 0; }
        .stamp { position: absolute; top: 120px; right: 26px; border: 3px solid rgba(152, 45, 43, .75); color: rgba(152, 45, 43, .85); padding: 6px 12px; font-weight: bold; text-align: center; transform: rotate(-8deg); font-size: 12pt; }
        .content { position: relative; z-index: 1; }
        .footer { margin-top: 24px; padding-top: 6px; border-top: 1px solid #d9d3c6; font-size: 8pt; color: #5f5a50; }
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { width: auto; min-height: 0; margin: 0; padding: 0; border: 0; }
        }
    </style>
</head>
<body>
@unless($pdf)
    <div class="toolbar">
        <span>Official memo layout · printing is recorded in the memo history</span>
        <span>
            <a class="secondary" href="{{ route('ememo.print', $memo['uuid']) }}?format=pdf">Download PDF</a>
            <button type="button" onclick="window.print()">Print</button>
        </span>
    </div>
@endunless
<div class="sheet">
    @if($memo['confidential'])<div class="watermark">CONFIDENTIAL</div>@endif
    @if($memo['closed_at'])<div class="stamp">CLOSED<br>{{ strtoupper($memo['closed_at']) }}</div>@endif
    <div class="content">
        <table class="masthead" role="presentation"><tr><td>
            @if($crest)<img class="crest" src="{{ $crest }}" alt="Coat of arms of the Republic of Uganda">@endif
            <p class="country">The Republic of Uganda</p>
            <p class="ministry">{{ $memo['letterhead']['line_1'] }}</p>
            @if($memo['letterhead']['line_2'])<p class="unit">{{ $memo['letterhead']['line_2'] }}</p>@endif
            @if($memo['letterhead']['address'])<p class="address">{{ $memo['letterhead']['address'] }}</p>@endif
        </td></tr></table>
        <table class="flag" role="presentation"><tr><td style="background:#1f1d1a"></td><td style="background:#d5ae30"></td><td style="background:#982d2b"></td></tr></table>

        <p class="mtype">{{ $memo['type']['heading'] }}</p>

        <table class="hdr">
            <tr><th scope="row">TO:</th><td>{{ implode('; ', $memo['address']['to']) ?: '—' }}</td></tr>
            @foreach($memo['address']['thru'] as $office)<tr><th scope="row">{{ $loop->first ? 'THRU:' : '' }}</th><td>{{ $loop->iteration }}. {{ $office }}</td></tr>@endforeach
            @if($memo['address']['cc'])<tr><th scope="row">CC:</th><td>{{ implode('; ', $memo['address']['cc']) }}</td></tr>@endif
            <tr><th scope="row">FROM:</th><td>{{ $memo['address']['from'] ?? '—' }}</td></tr>
            <tr><th scope="row">DATE:</th><td>{{ $memo['date'] ?? 'Draft – issued on submission' }}</td></tr>
            <tr><th scope="row">REF:</th><td class="ref">{{ $memo['reference'] ?? 'Draft – issued on submission' }}</td></tr>
            @if($memo['revision'])<tr><th scope="row">REVISION:</th><td>Version {{ $memo['revision']['version'] }}, resubmitted {{ $memo['revision']['date'] }}</td></tr>@endif
        </table>
        <hr class="rule">

        <p class="subject">{{ $memo['subject'] }}</p>
        {{-- body_html is sanitised on save by MemoSanitizer (allow-listed formatting tags only). --}}
        <div class="body">{!! $memo['body_html'] !!}</div>

        <div class="sig">
            @if($memo['signature'])
                @if($signature)<img src="{{ $signature }}" alt="Signature"><br>@endif
                <div class="office">{{ $memo['signature']['office'] }}</div>
                <div class="statement">{{ $memo['signature']['statement'] }} · {{ $memo['signature']['signed_at'] }}</div>
            @else
                <span class="pending">Signature applied on dispatch</span>
            @endif
        </div>

        @if($memo['attachments'])
            <div class="attachments">
                <h2>Attachments</h2>
                <ol>@foreach($memo['attachments'] as $attachment)<li>{{ $attachment['name'] }} ({{ $attachment['size'] }})</li>@endforeach</ol>
            </div>
        @endif

        <div class="footer">
            {{ $memo['type']['label'] }} · {{ $memo['reference'] ?? 'Draft' }} · {{ $memo['priority']['label'] }} · {{ $memo['action']['label'] }}
        </div>
    </div>
</div>
</body>
</html>
