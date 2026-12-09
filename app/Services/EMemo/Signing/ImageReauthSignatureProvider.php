<?php

namespace App\Services\EMemo\Signing;

use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Throwable;

/**
 * Signature image plus re-authentication: the signer re-enters their
 * password, or a current code from their authenticator app when two-factor
 * sign-in is set up and the setting allows it.
 */
class ImageReauthSignatureProvider implements SignatureProvider
{
    public function __construct(private EMemoSettings $settings, private TwoFactorAuthenticationProvider $totp) {}

    public function method(): string
    {
        return 'image_reauth';
    }

    public function authenticate(User $signer, string $credential): bool
    {
        if ($credential === '') {
            return false;
        }

        if (Hash::check($credential, (string) $signer->password)) {
            return true;
        }

        if (! $this->settings->bool('ememo.signing.allow_totp') || ! preg_match('/^\d{6}$/', $credential) || ! $signer->hasEnabledTwoFactorAuthentication()) {
            return false;
        }

        try {
            return $this->totp->verify(Fortify::currentEncrypter()->decrypt($signer->two_factor_secret), $credential);
        } catch (Throwable) {
            return false;
        }
    }
}
