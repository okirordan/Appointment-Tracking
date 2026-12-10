<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoSignature;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDispatchService;
use App\Services\EMemo\MemoHistory;
use App\Services\EMemo\MemoPresenter;
use App\Services\EMemo\MemoSpecimenService;
use App\Services\ImpersonationService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** The memo page, the official print layout and its PDF (E11, FR-11.1). */
class MemoController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private MemoPresenter $presenter,
        private MemoDispatchService $dispatch,
        private MemoHistory $history,
    ) {}

    public function show(Request $request, Memo $memo, ImpersonationService $support): Response
    {
        $this->authorize('view', $memo);
        // A Super Admin looking through Login As is not the officer opening their memo.
        if (! $support->active($request)) {
            $this->dispatch->markOpened($memo, $this->actors->for($request->user(), $request));
        }

        return Inertia::render('ememo/show', ['memo' => $this->presenter->detail($memo->refresh(), $request->user())]);
    }

    /** Browser print view, or a PDF with ?format=pdf. Both are logged. */
    public function print(Request $request, Memo $memo): View|HttpResponse
    {
        $this->authorize('print', $memo);
        $pdf = $request->query('format') === 'pdf';
        $this->history->record($memo, MemoEventType::Printed, $request->user(), ['format' => $pdf ? 'pdf' : 'print']);

        $detail = $this->presenter->detail($memo, $request->user());
        // Each minute's specimen signature, inline: the PDF cannot fetch protected URLs.
        $ids = array_values(array_filter(array_column($detail['endorsements'], 'signature_id')));
        $minuteSignatures = MemoSignature::query()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (MemoSignature $signature) => [$signature->id => app(MemoSpecimenService::class)->dataUri($signature)])
            ->all();

        $data = [
            'memo' => $detail,
            'crest' => $this->dataUri(public_path('images/moes-crest.jpg'), 'image/jpeg'),
            'signature' => $this->signatureDataUri($memo),
            'minuteSignatures' => $minuteSignatures,
            'pdf' => $pdf,
        ];

        if (! $pdf) {
            return view('ememo.print', $data);
        }

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('ememo.print', $data)->render());
        $dompdf->setPaper('A4');
        $dompdf->render();

        $name = str_replace(['/', '\\'], '-', $memo->reference ?? 'draft-'.$memo->uuid).'.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The signature image on a signed memo, for viewers of that memo only. */
    public function signature(Memo $memo): HttpResponse
    {
        $this->authorize('view', $memo);
        $signature = $memo->signature_id ? MemoSignature::query()->find($memo->signature_id) : null;
        abort_if($signature === null || ! Storage::disk($signature->disk)->exists($signature->path), 404);

        return response(Storage::disk($signature->disk)->get($signature->path), 200, [
            'Content-Type' => $signature->mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function signatureDataUri(Memo $memo): ?string
    {
        $signature = $memo->signature_id ? MemoSignature::query()->find($memo->signature_id) : null;
        if ($signature === null || ! Storage::disk($signature->disk)->exists($signature->path)) {
            return null;
        }

        return 'data:'.$signature->mime.';base64,'.base64_encode((string) Storage::disk($signature->disk)->get($signature->path));
    }

    private function dataUri(string $path, string $mime): ?string
    {
        return is_file($path) ? 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($path)) : null;
    }
}
