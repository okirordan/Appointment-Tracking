<?php

namespace App\Services\EMemo;

use App\Models\EMemo\MemoSignature;
use App\Models\User;
use App\Services\AuditLogger;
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
    public function __construct(private EMemoSettings $settings, private AuditLogger $audit) {}

    public function active(User $user): ?MemoSignature
    {
        return MemoSignature::query()->where('user_id', $user->id)->where('active', true)->whereNull('revoked_at')->latest('id')->first();
    }

    /**
     * Stop the action when the officer has no specimen signature and one is required.
     *
     * @throws ValidationException
     */
    public function require(User $user): ?MemoSignature
    {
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
     * What the sign and act dialogs need: whether a specimen is on file (with
     * its image), whether one is required, and where to upload one.
     *
     * @return array{on_file: bool, required: bool, image_url: ?string, upload_url: string, store_url: string}
     */
    public function summary(User $user, ?string $back = null): array
    {
        $specimen = $this->active($user);

        return [
            'on_file' => $specimen !== null,
            'required' => $this->settings->requireSpecimen(),
            'image_url' => $specimen === null ? null : route('ememo.my-signature.image', ['v' => $specimen->id]),
            'upload_url' => route('ememo.my-signature', $back === null ? [] : ['back' => $back]),
            'store_url' => route('ememo.my-signature.store'),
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
