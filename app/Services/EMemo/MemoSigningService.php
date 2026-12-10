<?php

namespace App\Services\EMemo;

use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoSignature;
use App\Models\EMemo\MemoSignatureDelegate;
use App\Models\Position;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\EMemo\Signing\SignatureProvider;
use Closure;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Who may sign a memo and how the signature is applied (E2).
 *
 * - The signatory office must be senior enough (hierarchy level 40 or above
 *   by default) or carry the memo_sign capability.
 * - The signer holds that office (substantive or acting), or is a delegate
 *   acting for the holder with the "dispatch for" scope (FR-2.3). The memo
 *   then reads "Signed for <principal> by <delegate> under delegation".
 * - A memo from someone who holds no office is signed by its writer.
 * - Signing always needs a one-time code, emailed for that memo or from the
 *   signer's authenticator app. Attempts are throttled per person.
 */
class MemoSigningService
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 900;

    public function __construct(
        private SignatureProvider $provider,
        private EMemoSettings $settings,
        private AuditLogger $audit,
    ) {}

    public function officeMaySign(?Position $position): bool
    {
        if ($position === null || ! $position->active) {
            return false;
        }

        return $position->hierarchy_level <= $this->settings->signingMinimumHierarchyLevel()
            || in_array('memo_sign', (array) ($position->workflow_capabilities ?? []), true);
    }

    /**
     * How this actor would sign the memo, or null when they may not.
     *
     * @return array{mode: 'own'|'for', signed_by: User, signed_for: ?User, signature: ?MemoSignature}|null
     */
    public function signatoryFor(MemoActor $actor, Memo $memo): ?array
    {
        $position = $memo->signatoryPosition;
        // The originator signs their own memo whatever their grade; seniority shows in the Thru chain.
        // A memo from someone who holds no office is signed by that person only.
        $theirs = $memo->isPersonal()
            ? $memo->authorId() === $actor->user->id
            : $position !== null && $position->active && $actor->holds($position->id);
        if (! $actor->canView() || ! $theirs) {
            return null;
        }

        if (! $actor->isDelegateSession()) {
            return [
                'mode' => 'own',
                'signed_by' => $actor->user,
                'signed_for' => null,
                'signature' => $this->activeSignature($actor->user),
            ];
        }

        if (! $actor->hasScope('dispatch_for')) {
            return null;
        }

        $signature = $this->activeSignature($actor->user);
        $named = $signature !== null && MemoSignatureDelegate::query()->current()
            ->where('signature_id', $signature->id)
            ->where('delegate_user_id', $actor->realUser()->id)
            ->exists();

        return [
            'mode' => 'for',
            'signed_by' => $actor->realUser(),
            'signed_for' => $actor->user,
            // The principal's image is used only where it was delegated by name.
            'signature' => $named ? $signature : null,
        ];
    }

    /**
     * Check the one-time code of the person really signing (the delegate in a
     * delegate session). Failures are throttled and written to the audit log.
     * The closure returned uses the code up; call it in the signing transaction.
     *
     * @return Closure(): bool
     *
     * @throws ValidationException
     */
    public function reauthenticate(User $signer, Memo $memo, #[SensitiveParameter] string $code, ?string $ip = null): Closure
    {
        $key = 'ememo-sign:'.$signer->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
            throw ValidationException::withMessages([
                'credential' => "Too many failed attempts. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').'.',
            ]);
        }

        $proof = $this->provider->authenticate($signer, $memo, trim($code));
        if ($proof === null) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            $this->audit->log('ememo', 'Failed e-Memo signing re-authentication', $signer, 'User', $signer->id, ['ip' => $ip]);
            throw ValidationException::withMessages(['credential' => 'That code is not correct or has expired. Check it, or ask for a new one.']);
        }

        RateLimiter::clear($key);

        return $proof;
    }

    public function method(): string
    {
        return $this->provider->method();
    }

    private function activeSignature(User $user): ?MemoSignature
    {
        return MemoSignature::query()->where('user_id', $user->id)->where('active', true)->whereNull('revoked_at')->latest('id')->first();
    }
}
