<?php

namespace App\Services\EMemo\Signing;

use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoSigningCode;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\EmailNotificationService;
use App\Services\EMemo\EMemoSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * One-time codes for signing a memo. A code is emailed to the person signing,
 * works once, for that person and that memo, and expires after ten minutes.
 * Asking for another cancels the one before.
 *
 * In development the code is also shown on the page (see showsCode()).
 */
class MemoSigningCodes
{
    public const MINUTES = 10;

    public const RESEND_SECONDS = 30;

    public function __construct(
        private EmailNotificationService $email,
        private EMemoSettings $settings,
        private AuditLogger $audit,
    ) {}

    /**
     * Codes are shown on the page only where memos are not real: development
     * and test environments, or one that asks for it. Never in production,
     * whatever the configuration says.
     */
    public function showsCode(): bool
    {
        if (app()->isProduction()) {
            return false;
        }

        return (bool) (config('ememo.show_signing_code') ?? app()->environment(['local', 'development', 'dev', 'testing']));
    }

    /**
     * How this person can confirm a signature, for the sign dialog.
     *
     * @return array{email: ?string, app: bool, shown: bool, setup_url: string}
     */
    public function options(User $signer): array
    {
        $email = $this->email->isConfigured() && filled($signer->email) ? $this->mask((string) $signer->email) : null;

        return [
            'email' => $email,
            'app' => $this->settings->bool('ememo.signing.allow_totp') && $signer->hasEnabledTwoFactorAuthentication(),
            'shown' => $this->showsCode(),
            'setup_url' => route('security.show'),
        ];
    }

    /**
     * Make a code and email it.
     *
     * @return array{sent_to: ?string, minutes: int, resend_seconds: int, code?: string}
     *
     * @throws ValidationException
     */
    public function send(User $signer, Memo $memo): array
    {
        $shown = $this->showsCode();
        $sentTo = $this->options($signer)['email'];
        if ($sentTo === null && ! $shown) {
            $this->refuse(blank($signer->email)
                ? 'Your account has no email address. Use your authenticator app, or ask an administrator to add your email.'
                : 'Codes cannot be emailed at the moment. Use your authenticator app, or ask an administrator to set up email.');
        }
        $latest = MemoSigningCode::query()->where('user_id', $signer->id)->where('memo_id', $memo->id)->latest('id')->first();
        $wait = $latest === null || $latest->used_at !== null || $shown ? 0 : self::RESEND_SECONDS - (int) $latest->created_at->diffInSeconds(now());
        if ($wait > 0) {
            $this->refuse("A code was sent a moment ago. Enter it, or ask for another in {$wait} seconds.");
        }

        $code = $this->issue($signer, $memo);
        if ($sentTo !== null && ! $this->email->sendSigningCode($signer, $code, self::MINUTES)) {
            if (! $shown) {
                MemoSigningCode::query()->where('user_id', $signer->id)->where('memo_id', $memo->id)->delete();
                $this->refuse('The code could not be emailed. Try again, or use your authenticator app.');
            }
            $sentTo = null;
        }
        $this->audit->log('ememo', 'e-Memo signing code issued', $signer, 'Memo', $memo->id, ['emailed' => $sentTo !== null]);

        return [
            'sent_to' => $sentTo,
            'minutes' => self::MINUTES,
            'resend_seconds' => $shown ? 0 : self::RESEND_SECONDS,
            ...($shown ? ['code' => $code] : []),
        ];
    }

    /** A new code, replacing any other this person has for the memo. */
    public function issue(User $signer, Memo $memo): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::transaction(function () use ($signer, $memo, $code) {
            MemoSigningCode::query()->where('user_id', $signer->id)
                ->where(fn ($old) => $old->where('memo_id', $memo->id)->orWhere('expires_at', '<', now()))
                ->delete();
            MemoSigningCode::query()->create([
                'user_id' => $signer->id,
                'memo_id' => $memo->id,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(self::MINUTES),
            ]);
        });

        return $code;
    }

    /** The unused, unexpired code this matches, if any. */
    public function match(User $signer, Memo $memo, string $code): ?MemoSigningCode
    {
        $issued = MemoSigningCode::query()->where('user_id', $signer->id)->where('memo_id', $memo->id)
            ->whereNull('used_at')->where('expires_at', '>', now())->latest('id')->first();

        return $issued !== null && Hash::check($code, $issued->code_hash) ? $issued : null;
    }

    /** d•••••@education.go.ug: enough to recognise the mailbox. */
    private function mask(string $email): string
    {
        [$name, $domain] = [...explode('@', $email, 2), ''];

        return mb_substr($name, 0, 1).'•••••@'.$domain;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['credential' => $message]);
    }
}
