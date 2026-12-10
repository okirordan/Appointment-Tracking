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
        .headlines { margin: 5px 0 0; text-align: center; font-size: 9.5pt; line-height: 1.4; }
        .headlines .dept { margin-top: 3px; font-size: 10.5pt; font-weight: bold; }
        .headrule { border: 0; border-top: 1px solid #1f1d1a; margin: 10px 0 8px; }
        .mtype { margin: 0 0 14px; text-align: center; font-size: 13pt; font-weight: bold; letter-spacing: .14em; text-decoration: underline; }
        .hdr { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        .hdr th { width: 92px; padding: 3px 8px 3px 0; text-align: left; vertical-align: top; font-weight: bold; }
        .hdr td { padding: 3px 0; vertical-align: top; }
        .hdr .from-sig { height: 34px; width: auto; vertical-align: middle; margin: 0 10px; }
        .hdr .from-date { font-size: 9pt; color: #5f5a50; }
        .hdr .thru-comment { margin: 1px 0 3px; white-space: pre-wrap; }
        /* Comments are handwritten in blue ballpoint, as on the memo page. The PDF has the font registered (MemoController::print). */
@unless($pdf)
        @@font-face { font-family: 'Kalam'; src: url('{{ asset('fonts/Kalam-Regular.ttf') }}') format('truetype'); }
@endunless
        .hdr .thru-comment, .minute .text { color: #1d3fa8; font-family: 'Kalam', 'DejaVu Sans', sans-serif; font-size: 11.5pt; line-height: 1.3; }
        .hdr .subject { font-weight: bold; text-transform: uppercase; text-decoration: underline; }
        /* Minutes and comments follow the memo, one numbered step per officer. The area grows with them and runs on to the next page if it must. */
        .minutes { margin: 20px 0 0; padding: 6px 10px 4px; border: 1px solid #b4ad9f; page-break-inside: auto; }
        .minutes .flow { margin: 0 0 4px; font-size: 9pt; }
        .minutes h2 { margin: 0 0 2px; font-size: 8.5pt; letter-spacing: .1em; text-transform: uppercase; color: #5f5a50; }
        .minute { padding: 5px 0; border-top: 1px solid #d9d3c6; }
        .minute.first { border-top: 0; }
        .minute.keep { page-break-inside: avoid; }
        .minute table { width: 100%; border-collapse: collapse; }
        .minute td { padding: 0; vertical-align: middle; font-size: 9.5pt; }
        .minute .step { width: 22px; font-size: 9pt; font-weight: bold; color: #982d2b; vertical-align: top; }
        .minute .stage { font-size: 8pt; font-weight: bold; text-transform: uppercase; color: #982d2b; }
        .minute .who { font-weight: bold; }
        .minute .act { font-size: 8.5pt; color: #5f5a50; }
        .minute .sig { width: 120px; text-align: center; font-size: 8pt; color: #5f5a50; }
        .minute .sig img { height: 28px; width: auto; max-width: 110px; }
        .minute .when { width: 125px; text-align: right; font-size: 8.5pt; color: #5f5a50; white-space: nowrap; }
        .minute .text { margin: 2px 0 0 22px; white-space: pre-wrap; }
        .memotop { position: relative; }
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
        .stamp { position: absolute; top: 4px; right: 10px; border: 3px solid rgba(152, 45, 43, .75); color: rgba(152, 45, 43, .85); padding: 6px 12px; font-weight: bold; text-align: center; transform: rotate(-8deg); font-size: 12pt; }
        .content { position: relative; z-index: 1; }
        .footer { margin-top: 16px; padding-top: 6px; page-break-inside: avoid; border-top: 1px solid #d9d3c6; font-size: 8pt; color: #5f5a50; }
        .scan { width: 100%; border-collapse: collapse; }
        .scan td { padding: 0; vertical-align: middle; line-height: 1.6; }
        .scan .qr { width: 27mm; }
        .scan img { display: block; width: 25mm; height: 25mm; }
        .scan b { color: #1f1d1a; }
@if($preview)
        /* Opened from a phone by scanning the printed copy. */
        @media screen and (max-width: 820px) {
            .toolbar { flex-wrap: wrap; padding: 10px 14px; }
            .sheet { width: auto; min-height: 0; margin: 0; padding: 18px 14px; border: 0; }
            .masthead td { white-space: normal; }
            .ministry { font-size: 12pt; }
            .hdr th { width: 82px; }
            .body { overflow-x: auto; }
            .minute .sig { width: 90px; }
            .minute .when { width: 80px; white-space: normal; }
        }
@endif
        @media print {
            body { background: #fff; }
            .toolbar { display: none; }
            .sheet { width: auto; min-height: 0; margin: 0; padding: 0; border: 0; }
        }
    </style>
</head>
<body>
@if($preview)
    <div class="toolbar">
        <span>View only · opened from the printed copy</span>
        <a href="{{ route('ememo.show', $memo['uuid']) }}">Open in e-Memo</a>
    </div>
@elseif(! $pdf)
    <div class="toolbar">
        <span>Official memo layout · printing is recorded in the memo history</span>
        <span>
            <a class="secondary" href="{{ route('ememo.print', $memo['uuid']) }}?format=pdf">Download PDF</a>
            <button type="button" id="print">Print</button>
        </span>
    </div>
    <script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">document.getElementById('print').addEventListener('click', () => window.print());</script>
@endif
<div class="sheet">
    @if($memo['confidential'])<div class="watermark">CONFIDENTIAL</div>@endif
    <div class="content">
        <table class="masthead" role="presentation"><tr>
            @if($crest)<td><img class="crest" src="{{ $crest }}" alt="Ministry of Education and Sports logo"></td>@endif
            <td class="ministry">Ministry of Education and Sports</td>
        </tr></table>
        <div class="headlines">
            @if($memo['letterhead']['address'])<div>{{ $memo['letterhead']['address'] }}</div>@endif
            @if($memo['letterhead']['department'])<div class="dept">{{ $memo['letterhead']['department'] }}</div>@endif
        </div>
        <hr class="headrule">

        <div class="memotop">
        @if($memo['closed_at'])<div class="stamp">CLOSED<br>{{ strtoupper($memo['closed_at']) }}</div>@endif
        <p class="mtype">{{ $memo['type']['heading'] }}</p>

        <table class="hdr">
            <tr><th scope="row">TO:</th><td>{{ implode('; ', $memo['address']['to']) ?: '—' }}</td></tr>
            @foreach($memo['address']['thru'] as $line)<tr><th scope="row">{{ $line['label'] }}</th><td>{{ $line['officer'] }}@if($minute = $line['minute'])@if($minuteSignatures[$minute['signature_id']] ?? null)<img class="from-sig" src="{{ $minuteSignatures[$minute['signature_id']] }}" alt="Signature of {{ $minute['name'] }}">@endif <span class="from-date">{{ $minute['status'] }}</span>@if($minute['comment'])<div class="thru-comment">{{ $minute['comment'] }}</div>@endif @endif</td></tr>@endforeach
            <tr><th scope="row">FROM:</th><td>{{ $memo['address']['from'] ?? '—' }}@if($memo['signature'])@if($signature)<img class="from-sig" src="{{ $signature }}" alt="Signature">@endif<span class="from-date">{{ $memo['signature']['mode'] === 'for' ? $memo['signature']['statement'].' · ' : 'Signed ' }}{{ $memo['signature']['signed_at'] }}</span>@elseif($memo['paper'])<span class="from-date">Signed on the paper original</span>@else <span class="from-date">(signature and date added on submission)</span>@endif</td></tr>
            @if($memo['address']['cc'])<tr><th scope="row">CC:</th><td>{{ implode('; ', $memo['address']['cc']) }}</td></tr>@endif
            <tr><th scope="row">DATE:</th><td>{{ $memo['date'] ?? 'Draft – issued on submission' }}</td></tr>
            <tr><th scope="row">REF:</th><td class="ref">{{ $memo['reference'] ?? 'Draft – issued on submission' }}</td></tr>
            @if($memo['paper'])<tr><th scope="row">ORIGINAL:</th><td>Paper memo dated {{ $memo['paper']['date'] }}@if($memo['paper']['reference']), reference {{ $memo['paper']['reference'] }}@endif</td></tr>@endif
            @if($memo['revision'])<tr><th scope="row">REVISION:</th><td>Version {{ $memo['revision']['version'] }}, resubmitted {{ $memo['revision']['date'] }}</td></tr>@endif
            <tr><th scope="row">SUBJECT:</th><td class="subject">{{ $memo['subject'] }}</td></tr>
        </table>
        </div>
        <hr class="rule">

        {{-- body_html is sanitised on save by MemoSanitizer (allow-listed formatting tags only). --}}
        <div class="body">{!! $memo['body_html'] !!}</div>

        @if($memo['attachments'])
            <div class="attachments">
                <h2>Attachments</h2>
                <ol>@foreach($memo['attachments'] as $attachment)<li>{{ $attachment['name'] }} ({{ $attachment['size'] }})</li>@endforeach</ol>
            </div>
        @endif

        @if($memo['submitted'] || $memo['endorsements'])
            <div class="minutes">
                <h2>Minutes and comments</h2>
                @if($memo['flow'])<p class="flow"><b>Flow:</b> {{ implode(' → ', $memo['flow']) }}</p>@endif
                @if($memo['submitted'])
                    <div class="minute first keep">
                        <table role="presentation"><tr>
                            <td class="step">1</td>
                            <td><span class="stage">From</span> <span class="who">{{ $memo['submitted']['name'] }}@if($memo['submitted']['role']) – {{ $memo['submitted']['role'] }}@endif</span><br><span class="act">Submitted to {{ $memo['submitted']['target'] }}</span></td>
                            <td class="when">{{ $memo['submitted']['when'] }}</td>
                        </tr></table>
                    </div>
                @endif
                @foreach($memo['endorsements'] as $entry)
                    {{-- A long minute may run on to the next page; a short one is kept whole. --}}
                    <div class="minute {{ $loop->first && ! $memo['submitted'] ? 'first' : '' }} {{ mb_strlen((string) $entry['comment']) < 900 ? 'keep' : '' }}">
                        <table role="presentation"><tr>
                            <td class="step">{{ $loop->iteration + ($memo['submitted'] ? 1 : 0) }}</td>
                            <td><span class="stage">{{ $entry['role'] }}</span> <span class="who">{{ $entry['name'] }} – {{ $entry['short_title'] }}</span><br><span class="act">{{ $entry['action']['text'] }}@if($entry['version'] > 1) · Version {{ $entry['version'] }}@endif</span></td>
                            <td class="sig">@if($entry['signature_id'] && ($minuteSignatures[$entry['signature_id']] ?? null))<img src="{{ $minuteSignatures[$entry['signature_id']] }}" alt="Signature of {{ $entry['name'] }}">@else<em>{{ $entry['signature_note'] ?? 'No signature on file' }}</em>@endif</td>
                            <td class="when">{{ $entry['when'] }}</td>
                        </tr></table>
                        @if($entry['comment'])<div class="text">{{ $entry['comment'] }}</div>@endif
                    </div>
                @endforeach
            </div>
        @endif

        @php($line = implode(' · ', [$memo['type']['label'], $memo['reference'] ?? 'Draft', $memo['priority']['label'], $memo['action']['label']]))
        <div class="footer">
            @if($qr)
                {{-- One block, so that the last line never goes to a page of its own. --}}
                <table class="scan" role="presentation"><tr>
                    <td class="qr"><img src="{{ $qr }}" alt="QR code that opens this memo in ATS"></td>
                    <td>{{ $line }}<br><b>Scan to view this memo in ATS.</b><br>You will be asked to sign in. Only officers in this memo’s exchange can open it.</td>
                </tr></table>
            @else
                {{ $line }}
            @endif
        </div>
    </div>
</div>
</body>
</html>
