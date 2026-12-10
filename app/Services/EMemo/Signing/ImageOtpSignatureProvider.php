<?php

namespace App\Services\EMemo\Signing;

use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoSigningCode;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use Closure;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Throwable;

/**
 * Signature image plus a one-time code: the code emailed to the signer for
 * this memo, or the current code from their authenticator app when they have
 * set one up and the setting allows it. Passwords are not accepted.
 */
class ImageOtpSignatureProvider implements SignatureProvider
{
    public function __construct(
        private EMemoSettings $settings,
        private TwoFactorAuthenticationProvider $totp,
        private MemoSigningCodes $codes,
    ) {}

    public function method(): string
    {
        return 'image_otp';
    }

    public function authenticate(User $signer, Memo $memo, string $code): ?Closure
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }
        $issued = $this->codes->match($signer, $memo, $code);
        if ($issued !== null) {
            return fn (): bool => MemoSigningCode::query()->whereKey($issued->id)->whereNull('used_at')->update(['used_at' => now()]) === 1;
        }

        // Fortify already refuses an authenticator code that was used before.
        return $this->fromApp($signer, $code) ? fn (): bool => true : null;
    }

    private function fromApp(User $signer, string $code): bool
    {
        if (! $this->settings->bool('ememo.signing.allow_totp') || ! $signer->hasEnabledTwoFactorAuthentication()) {
            return false;
        }

        try {
            return $this->totp->verify(Fortify::currentEncrypter()->decrypt($signer->two_factor_secret), $code);
        } catch (Throwable) {
            return false;
        }
    }
}
