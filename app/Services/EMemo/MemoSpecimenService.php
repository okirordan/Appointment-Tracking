<?php

namespace App\Services\EMemo;

use App\Models\EMemo\MemoSignature;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\EMemo\Signing\MemoSigningCodes;
use App\Services\ImpersonationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Specimen signatures. Each officer uploads theirs once, under their
 * profile; it is applied automatically to the memos they submit and to the
 * minutes they write. A replacement only applies from then on: earlier
 * minutes keep the image they were signed with.
 */
class MemoSpecimenService
{
    public function __construct(
        private EMemoSettings $settings,
        private AuditLogger $audit,
        private ImpersonationService $support,
        private MemoSigningCodes $codes,
    ) {}

    public function active(User $user): ?MemoSignature
    {
        return MemoSignature::query()->where('user_id', $user->id)->where('active', true)->whereNull('revoked_at')->latest('id')->first();
    }

    /**
     * Stop the action when nothing may be signed from this session, or the
     * officer has no specimen signature and one is required.
     *
     * @throws ValidationException
     */
    public function require(User $user): ?MemoSignature
    {
        $this->assertMaySign($user);
        $signature = $this->active($user);
        if ($signature === null && $this->settings->requireSpecimen()) {
            throw ValidationException::withMessages([
                'signature' => 'Upload your specimen signature under My signature before you act on a memo. It is added to your minute automatically.',
            ]);
        }

        return $signature;
    }

    public function store(User $user, UploadedFile $file, ?User $uploadedBy = null): MemoSignature
    {
        $this->assertMaySign($user, 'file');
        $disk = (string) config('ememo.disk');
        $extension = $file->getMimeType() === 'image/png' ? 'png' : 'jpg';
        $path = $file->storeAs('ememo/signatures/'.$user->id, Str::uuid()->toString().'.'.$extension, $disk);
        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'The signature could not be saved. Please try again.']);
        }

        $signature = DB::transaction(function () use ($user, $file, $disk, $path, $uploadedBy) {
            MemoSignature::query()->where('user_id', $user->id)->where('active', true)->update(['active' => false]);

            return MemoSignature::query()->create([
                'user_id' => $user->id,
                'disk' => $disk,
                'path' => $path,
                'mime' => (string) $file->getMimeType(),
                'sha256' => hash_file('sha256', $file->getRealPath()),
                'uploaded_by_user_id' => ($uploadedBy ?? $user)->id,
                'active' => true,
            ]);
        });
        $this->audit->log('ememo', 'e-Memo specimen signature uploaded', $uploadedBy ?? $user, 'User', $user->id);

        return $signature;
    }

    /**
     * Why nothing may be signed, minuted or decided in this officer's name from
     * the current session, or null when it may. Super Admin "Login As" is for
     * viewing and support: only the officer puts their name to a memo.
     */
    public function blockedReason(User $user): ?string
    {
        return match (true) {
            $this->support->active() => ImpersonationService::MEMO_VIEW_ONLY,
            (bool) $user->force_password_change => 'Memos cannot be signed from this account yet. The officer must first sign in and set their own password.',
            default => null,
        };
    }

    /** @throws ValidationException */
    public function assertMaySign(User $user, string $field = 'signature'): void
    {
        $reason = $this->blockedReason($user);
        if ($reason !== null) {
            throw ValidationException::withMessages([$field => $reason]);
        }
    }

    /**
     * What the sign and act dialogs need: whether a specimen is on file (with
     * its image), whether one is required, where to upload one, and why signing
     * is not possible at all from this session, and how a one-time code reaches them.
     *
     * @return array{blocked: ?string, on_file: bool, required: bool, image_url: ?string, upload_url: string, store_url: string, code: array{email: ?string, app: bool, shown: bool, setup_url: string}}
     */
    public function summary(User $user, ?string $back = null): array
    {
        $specimen = $this->active($user);

        return [
            'blocked' => $this->blockedReason($user),
            'on_file' => $specimen !== null,
            'required' => $this->settings->requireSpecimen(),
            'image_url' => $specimen === null ? null : route('ememo.my-signature.image', ['v' => $specimen->id]),
            'upload_url' => route('ememo.my-signature', $back === null ? [] : ['back' => $back]),
            'store_url' => route('ememo.my-signature.store'),
            'code' => $this->codes->options($user),
        ];
    }

    /** The image bytes, or null when the file is missing. */
    public function contents(?MemoSignature $signature): ?string
    {
        if ($signature === null || ! Storage::disk($signature->disk)->exists($signature->path)) {
            return null;
        }

        return (string) Storage::disk($signature->disk)->get($signature->path);
    }

    /** For the print layout and the PDF, which cannot fetch protected URLs. */
    public function dataUri(?MemoSignature $signature): ?string
    {
        $contents = $this->contents($signature);

        return $contents === null ? null : 'data:'.$signature->mime.';base64,'.base64_encode($contents);
    }
}
