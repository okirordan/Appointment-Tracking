<?php

namespace App\Services\EMemo\Signing;

use App\Mail\MemoSigningCodeMail;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoSigningCode;
use App\Models\User;
use App\Models\UserContact;
use App\Services\AuditLogger;
use App\Services\CodeContacts;
use App\Services\EmailNotificationService;
use App\Services\EMemo\EMemoSettings;
use App\Services\SmsGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * One-time codes for signing a memo. A code is emailed or texted to the person
 * signing, at one of their own contacts (CodeContacts). It works once, for that
 * person and that memo, and expires after ten minutes.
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
        private SmsGateway $sms,
        private CodeContacts $contacts,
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
     * @return array{destinations: list<array{id: string, channel: string, label: string}>, app: bool, shown: bool, setup_url: string, contacts_url: string}
     */
    public function options(User $signer): array
    {
        return [
            // The preferred one first.
            'destinations' => $this->contacts->destinations($signer)->map(fn (array $to) => ['id' => $to['id'], 'channel' => $to['channel'], 'label' => $to['label']])->all(),
            'app' => $this->settings->bool('ememo.signing.allow_totp') && $signer->hasEnabledTwoFactorAuthentication(),
            'shown' => $this->showsCode(),
            'setup_url' => route('security.show'),
            'contacts_url' => route('contact-details.show'),
        ];
    }

    /**
     * Make a code and send it to the contact asked for, or the preferred one.
     *
     * @return array{sent_to: ?string, minutes: int, resend_seconds: int, code?: string}
     *
     * @throws ValidationException
     */
    public function send(User $signer, Memo $memo, ?string $contact = null): array
    {
        $shown = $this->showsCode();
        $places = $this->contacts->destinations($signer);
        $to = $contact === null ? $places->first() : $places->firstWhere('id', $contact);
        if ($to === null && $contact !== null) {
            $this->refuse('That contact cannot receive codes. Choose another.');
        }
        if ($to === null && ! $shown) {
            $this->refuse($this->email->isConfigured()
                ? 'There is nowhere to send your code. Add an email address under Contact details, or use your authenticator app.'
                : 'Codes cannot be emailed at the moment. Use your authenticator app, or ask an administrator to set up email.');
        }
        $sentTo = $to['label'] ?? null;
        $latest = MemoSigningCode::query()->where('user_id', $signer->id)->where('memo_id', $memo->id)->latest('id')->first();
        $wait = $latest === null || $latest->used_at !== null || $shown ? 0 : self::RESEND_SECONDS - (int) $latest->created_at->diffInSeconds(now());
        if ($wait > 0) {
            $this->refuse("A code was sent a moment ago. Enter it, or ask for another in {$wait} seconds.");
        }

        $code = $this->issue($signer, $memo);
        if ($to !== null && ! $this->deliver($to, $code)) {
            if (! $shown) {
                MemoSigningCode::query()->where('user_id', $signer->id)->where('memo_id', $memo->id)->delete();
                $this->refuse('The code could not be sent. Try again, choose another contact, or use your authenticator app.');
            }
            $sentTo = null;
        }
        $this->audit->log('ememo', 'e-Memo signing code issued', $signer, 'Memo', $memo->id, ['sent' => $sentTo !== null, 'channel' => $sentTo === null ? null : $to['channel']]);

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

    /** @param array{channel: string, value: string} $to */
    private function deliver(array $to, #[\SensitiveParameter] string $code): bool
    {
        return $to['channel'] === UserContact::PHONE
            ? $this->sms->send($to['value'], CodeContacts::text($code))
            : $this->email->sendCode($to['value'], new MemoSigningCodeMail($code, self::MINUTES));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['credential' => $message]);
    }
}
