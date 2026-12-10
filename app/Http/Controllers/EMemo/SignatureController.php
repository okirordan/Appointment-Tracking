<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoEndorsement;
use App\Models\EMemo\MemoSignature;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoSpecimenService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * My signature: each officer uploads their specimen signature once. It is
 * added automatically to the memos they submit and the minutes they write.
 */
class SignatureController extends Controller
{
    public function __construct(private MemoSpecimenService $specimens, private MemoActorResolver $actors) {}

    public function show(Request $request): Response
    {
        $this->authorize('viewAny', Memo::class);
        $user = $this->actors->for($request->user(), $request)->realUser();
        $signature = $this->specimens->active($user);

        return Inertia::render('ememo/signature', [
            'signature' => $signature === null ? null : [
                'image_url' => route('ememo.my-signature.image', ['v' => $signature->id]),
                'uploaded_at' => $signature->created_at?->timezone(config('ememo.timezone'))->format('j M Y, H:i'),
            ],
            'name' => $user->full_name,
            'blocked' => $this->specimens->blockedReason($user),
            'back' => $this->safeBack($request->query('back')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Memo::class);
        $request->validate([
            'file' => ['required', 'file', 'image', 'mimes:png,jpg,jpeg', 'max:1024', 'dimensions:min_width=80,min_height=30,max_width=3000,max_height=2000'],
        ], [
            'file.required' => 'Choose an image of your signature.',
            'file.mimes' => 'Upload a PNG or JPG image.',
            'file.max' => 'The image can be up to 1 MB.',
            'file.dimensions' => 'The image should be at least 80 × 30 pixels and at most 3000 × 2000.',
        ]);

        $actor = $this->actors->for($request->user(), $request);
        $this->specimens->store($actor->realUser(), $request->file('file'));

        $back = $this->safeBack($request->input('back'));

        return ($back !== null ? redirect()->to($back) : redirect()->route('ememo.my-signature'))
            ->with('success', 'Your specimen signature is saved. It is added automatically when you act on a memo.');
    }

    /** The signed-in officer's own specimen. */
    public function image(Request $request): HttpResponse
    {
        $this->authorize('viewAny', Memo::class);
        $signature = $this->specimens->active($this->actors->for($request->user(), $request)->realUser());

        return $this->send($signature);
    }

    /** The specimen a minute was signed with, for viewers of that memo only. */
    public function endorsement(Memo $memo, MemoEndorsement $endorsement): HttpResponse
    {
        $this->authorize('view', $memo);
        abort_unless($endorsement->memo_id === $memo->id, 404);

        return $this->send($endorsement->signature_id ? MemoSignature::query()->find($endorsement->signature_id) : null);
    }

    private function send(?MemoSignature $signature): HttpResponse
    {
        $contents = $this->specimens->contents($signature);
        abort_if($contents === null, 404);

        return response($contents, 200, [
            'Content-Type' => $signature->mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Only a path on this site (back to the memo the officer was acting on). */
    private function safeBack(mixed $back): ?string
    {
        return is_string($back) && str_starts_with($back, '/') && ! str_starts_with($back, '//') ? $back : null;
    }
}
