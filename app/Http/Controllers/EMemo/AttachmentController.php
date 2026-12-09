<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoAttachmentPreviewer;
use App\Services\EMemo\MemoDraftService;
use App\Services\EMemo\MemoHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Memo attachments. Uploads go to a draft only; every download is
 * authorised on the request and written to the memo history and audit log.
 */
class AttachmentController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private MemoDraftService $drafts,
        private MemoHistory $history,
        private EMemoSettings $settings,
        private MemoAttachmentPreviewer $previews,
    ) {}

    public function store(Request $request, Memo $memo): RedirectResponse
    {
        $this->authorize('update', $memo);
        $request->validate([
            'file' => ['required', 'file', 'max:'.$this->settings->attachmentMaxKb(), 'mimes:'.implode(',', config('ememo.attachment_types'))],
        ], [
            'file.max' => 'Each attachment can be up to '.round($this->settings->attachmentMaxKb() / 1024).' MB.',
            'file.mimes' => 'Attach a PDF, Word, Excel, JPG or PNG file.',
        ]);

        $attachment = $this->drafts->addAttachment($memo, $this->actors->for($request->user(), $request), $request->file('file'));

        return back()->with('success', "{$attachment->original_name} attached.");
    }

    public function destroy(Memo $memo, MemoAttachment $attachment): RedirectResponse
    {
        $this->authorize('update', $memo);
        abort_unless($attachment->memo_id === $memo->id, 404);
        $this->drafts->removeAttachment($attachment);

        return back()->with('success', 'Attachment removed.');
    }

    public function download(Request $request, Memo $memo, MemoAttachment $attachment): StreamedResponse
    {
        $this->authorize('downloadAttachment', [$memo, $attachment]);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);

        $this->history->record($memo, MemoEventType::AttachmentDownloaded, $request->user(), ['attachment' => $attachment->original_name]);

        return $disk->download($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Read an attachment in the app without downloading it: PDFs and images
     * inline, Word documents and spreadsheets as a formatted read-only page.
     * Authorised exactly like a download.
     */
    public function preview(Memo $memo, MemoAttachment $attachment): Response|StreamedResponse
    {
        $this->authorize('downloadAttachment', [$memo, $attachment]);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->path), 404);
        $kind = $this->previews->kind($attachment);
        abort_if($kind === 'none', 415, 'This file type cannot be previewed. Download it instead.');

        $private = ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store'];
        if ($kind === 'document' || $kind === 'sheet') {
            return response($this->previews->html($attachment), 200, ['Content-Type' => 'text/html; charset=UTF-8', ...$private]);
        }

        return $disk->response($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'Content-Disposition' => HeaderUtils::makeDisposition('inline', $attachment->original_name, 'attachment.'.pathinfo((string) $attachment->original_name, PATHINFO_EXTENSION)),
            ...$private,
        ]);
    }
}
