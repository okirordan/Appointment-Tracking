<?php

namespace App\Http\Controllers\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoDraftService;
use App\Services\EMemo\MemoHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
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
}
