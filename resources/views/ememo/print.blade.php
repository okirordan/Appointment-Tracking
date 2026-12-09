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
        {{-- In the PDF the @page margins already frame an A4 page, so the sheet fills what is left; a fixed 210mm × 270mm sheet would overflow it onto a blank second page. --}}
        .sheet { position: relative; width: {{ $pdf ? 'auto' : '210mm' }}; min-height: {{ $pdf ? '0' : '270mm' }}; margin: {{ $pdf ? '0' : '18px auto' }}; padding: {{ $pdf ? '0' : '16mm' }}; background: #fff; {{ $pdf ? '' : 'border: 1px solid #d9d3c6;' }} overflow: hidden; }
        /* One standard header: crest and ministry name side by side on one line, never stacked or wrapped. */
        .masthead { margin: 0 auto; border-collapse: collapse; }
        .masthead td { vertical-align: middle; padding: 0; white-space: nowrap; }
        .crest { width: 50px; height: 50px; display: block; }
        .ministry { padding-left: 12px !important; font-size: 15pt; font-weight: bold; text-transform: uppercase; letter-spacing: .04em; }
        .headrule { border: 0; border-top: 1px solid #1f1d1a; margin: 10px 0 8px; }
        .mtype { margin: 0 0 14px; text-align: center; font-size: 13pt; font-weight: bold; letter-spacing: .14em; text-decoration: underline; }
        .hdr { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        .hdr th { width: 92px; padding: 3px 8px 3px 0; text-align: left; vertical-align: top; font-weight: bold; }
        .hdr td { padding: 3px 0; vertical-align: top; }
        .hdr .from-sig { height: 34px; width: auto; vertical-align: middle; margin: 0 10px; }
        .hdr .from-date { font-size: 9pt; color: #5f5a50; }
        .hdr .subject { font-weight: bold; text-transform: uppercase; text-decoration: underline; }
        .minutes { margin-top: 22px; page-break-inside: auto; }
        .minutes h2 { margin: 0 0 2px; font-size: 10.5pt; letter-spacing: .08em; text-transform: uppercase; }
        .minutes .lead { margin: 0 0 8px; font-size: 8.5pt; color: #5f5a50; }
        .minute { width: 100%; border-collapse: collapse; margin-bottom: 8px; page-break-inside: avoid; border: 1px solid #b4ad9f; }
        .minute td { padding: 6px 8px; vertical-align: top; font-size: 10pt; }
        .minute .who { font-weight: bold; }
        .minute .act { font-size: 8.5pt; font-weight: bold; text-transform: uppercase; letter-spacing: .04em; color: #5f5a50; }
        .minute .text { margin: 3px 0 0; white-space: pre-wrap; }
        .minute .sign { width: 150px; text-align: right; font-size: 8.5pt; color: #5f5a50; }
        .minute .sign img { height: 36px; width: auto; max-width: 140px; }
        .minute .sign .when { margin-top: 2px; white-space: nowrap; }
        .ref { font-family: 'DejaVu Sans Mono', 'Source Code Pro', monospace; font-size: 10.5pt; }
        .rule { border: 0; border-top: 1.5px solid #1f1d1a; margin: 6px 0 10px; }
        .body p { margin: 0 0 9px; text-align: justify; }
        .body table { width: 100%; border-collapse: collapse; margin: 8px 0; }
        .body th, .body td { border: 1px solid #8d877b; padding: 4px 6px; vertical-align: top; }
        .body blockquote { margin: 6px 0 9px 18px; padding-left: 10px; border-left: 2px solid #b4ad9f; }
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
        <table class="masthead" role="presentation"><tr>
            @if($crest)<td><img class="crest" src="{{ $crest }}" alt="Ministry of Education and Sports logo"></td>@endif
            <td class="ministry">Ministry of Education and Sports</td>
        </tr></table>
        <hr class="headrule">

        <p class="mtype">{{ $memo['type']['heading'] }}</p>

        <table class="hdr">
            <tr><th scope="row">TO:</th><td>{{ implode('; ', $memo['address']['to']) ?: '—' }}</td></tr>
            @foreach($memo['address']['thru'] as $office)<tr><th scope="row">{{ $loop->first ? 'THRU:' : '' }}</th><td>{{ $office }}</td></tr>@endforeach
            @if($memo['address']['cc'])<tr><th scope="row">CC:</th><td>{{ implode('; ', $memo['address']['cc']) }}</td></tr>@endif
            <tr><th scope="row">FROM:</th><td>{{ $memo['address']['from'] ?? '—' }}@if($memo['signature'])@if($signature)<img class="from-sig" src="{{ $signature }}" alt="Signature">@endif<span class="from-date">{{ $memo['signature']['mode'] === 'for' ? $memo['signature']['statement'].' · ' : 'Signed ' }}{{ $memo['signature']['signed_at'] }}</span>@else <span class="from-date">(signature and date added on submission)</span>@endif</td></tr>
            <tr><th scope="row">DATE:</th><td>{{ $memo['date'] ?? 'Draft – issued on submission' }}</td></tr>
            <tr><th scope="row">REF:</th><td class="ref">{{ $memo['reference'] ?? 'Draft – issued on submission' }}</td></tr>
            @if($memo['revision'])<tr><th scope="row">REVISION:</th><td>Version {{ $memo['revision']['version'] }}, resubmitted {{ $memo['revision']['date'] }}</td></tr>@endif
            <tr><th scope="row">SUBJECT:</th><td class="subject">{{ $memo['subject'] }}</td></tr>
        </table>
        <hr class="rule">

        {{-- body_html is sanitised on save by MemoSanitizer (allow-listed formatting tags only). --}}
        <div class="body">{!! $memo['body_html'] !!}</div>


        @if($memo['attachments'])
            <div class="attachments">
                <h2>Attachments</h2>
                <ol>@foreach($memo['attachments'] as $attachment)<li>{{ $attachment['name'] }} ({{ $attachment['size'] }})</li>@endforeach</ol>
            </div>
        @endif

        @if($memo['date'])
            <div class="minutes">
                <h2>Minutes / Endorsements</h2>
                <p class="lead">Each officer's minute, signed and dated when they acted, oldest first. Minutes cannot be edited or deleted.</p>
                @forelse($memo['endorsements'] as $entry)
                    <table class="minute" role="presentation"><tr>
                        <td>
                            <div class="who">{{ $entry['title'] }} – {{ $entry['name'] }}</div>
                            <div class="act">{{ $entry['action']['label'] }}@if($entry['target']) to {{ $entry['target'] }}@endif @if($entry['version'] > 1)· Version {{ $entry['version'] }}@endif</div>
                            @if($entry['comment'])<p class="text">{{ $entry['comment'] }}</p>@endif
                        </td>
                        <td class="sign">
                            <div>@if($entry['signature_id'] && ($minuteSignatures[$entry['signature_id']] ?? null))<img src="{{ $minuteSignatures[$entry['signature_id']] }}" alt="Signature of {{ $entry['name'] }}">@else<em>No signature on file</em>@endif</div>
                            <div class="when">{{ $entry['when'] }}</div>
                        </td>
                    </tr></table>
                @empty
                    <p class="lead">No minutes yet.</p>
                @endforelse
            </div>
        @endif

        <div class="footer">
            {{ $memo['type']['label'] }} · {{ $memo['reference'] ?? 'Draft' }} · {{ $memo['priority']['label'] }} · {{ $memo['action']['label'] }}
        </div>
    </div>
</div>
</body>
</html>
