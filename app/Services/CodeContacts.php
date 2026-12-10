<?php

namespace App\Services;

use App\Mail\ContactCodeMail;
use App\Models\User;
use App\Models\UserContact;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Where an officer's one-time codes go: their account email, set by an
 * administrator, and any email address or phone number they add themselves.
 * An added one is used only after they enter the code sent to it, so a
 * mistyped address never receives anyone's signing codes.
 */
class CodeContacts
{
    public const ACCOUNT = 'account';

    public const LIMIT = 5;

    public const MINUTES = 10;

    private const RESEND_SECONDS = 30;

    private const ATTEMPTS = 5;

    public function __construct(private EmailNotificationService $email, private SmsGateway $sms, private AuditLogger $audit) {}

    public function available(string $channel): bool
    {
        return $channel === UserContact::PHONE ? $this->sms->isConfigured() : $this->email->isConfigured();
    }

    /**
     * Places a code can be sent now, the preferred one first. The value is for
     * sending only; show the label.
     *
     * @return Collection<int, array{id: string, channel: string, value: string, label: string}>
     */
    public function destinations(User $user): Collection
    {
        $row = fn (string $id, string $channel, string $value) => ['id' => $id, 'channel' => $channel, 'value' => $value, 'label' => UserContact::mask($channel, $value)];
        $added = UserContact::query()->where('user_id', $user->id)->whereNotNull('confirmed_at')->orderBy('id')->get();
        $rows = fn (bool $preferred) => $added->where('preferred', $preferred)->map(fn (UserContact $contact) => $row((string) $contact->id, $contact->channel, $contact->value))->values()->all();

        return collect([
            ...$rows(true),
            ...(filled($user->email) ? [$row(self::ACCOUNT, UserContact::EMAIL, (string) $user->email)] : []),
            ...$rows(false),
        ])->filter(fn (array $destination) => $this->available($destination['channel']))->values();
    }

    /** @throws ValidationException */
    public function add(User $user, string $channel, string $value): UserContact
    {
        $value = $channel === UserContact::PHONE ? UserContact::phone($value) : mb_strtolower(trim($value));
        if ($value === null) {
            $this->refuse('value', 'Enter a phone number such as 0772 123456 or +256 772 123456.');
        }

        return DB::transaction(function () use ($user, $channel, $value) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $mine = UserContact::query()->where('user_id', $user->id)->get();
            if ($mine->where('channel', $channel)->contains('value', $value) || ($channel === UserContact::EMAIL && $value === mb_strtolower((string) $user->email))) {
                $this->refuse('value', 'This is already on your list.');
            }
            if ($mine->count() >= self::LIMIT) {
                $this->refuse('value', 'You can add up to '.self::LIMIT.' contacts. Remove one first.');
            }
            $contact = UserContact::query()->create(['user_id' => $user->id, 'channel' => $channel, 'value' => $value]);
            $this->log('Code contact added', $contact);

            return $contact;
        });
    }

    /**
     * Send the code that confirms a contact. The code itself is returned for a
     * test environment to show; callers must not show it anywhere else.
     *
     * @return array{sent: bool, code: string}
     *
     * @throws ValidationException
     */
    public function sendConfirmation(UserContact $contact): array
    {
        $wait = $contact->code_sent_at === null ? 0 : self::RESEND_SECONDS - (int) $contact->code_sent_at->diffInSeconds(now());
        if ($wait > 0) {
            $this->refuse('code', "A code was sent a moment ago. Enter it, or ask for another in {$wait} seconds.");
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $contact->update(['code_hash' => Hash::make($code), 'code_expires_at' => now()->addMinutes(self::MINUTES), 'code_attempts' => 0]);
        $sent = $this->available($contact->channel) && ($contact->channel === UserContact::PHONE
            ? $this->sms->send($contact->value, self::text($code))
            : $this->email->sendCode($contact->value, new ContactCodeMail($code, self::MINUTES)));
        $contact->update(['code_sent_at' => $sent ? now() : null]);

        return ['sent' => $sent, 'code' => $code];
    }

    /** @throws ValidationException */
    public function confirm(UserContact $contact, #[\SensitiveParameter] string $code): void
    {
        $correct = DB::transaction(function () use ($contact, $code) {
            $row = UserContact::query()->lockForUpdate()->findOrFail($contact->id);
            if ($row->code_hash === null || $row->code_attempts >= self::ATTEMPTS || ! $row->code_expires_at?->isFuture()) {
                return false;
            }
            if (! Hash::check($code, $row->code_hash)) {
                $row->increment('code_attempts');

                return false;
            }
            $row->update(['confirmed_at' => now(), 'code_hash' => null, 'code_sent_at' => null, 'code_expires_at' => null, 'code_attempts' => 0]);

            return true;
        });
        if (! $correct) {
            $this->refuse('code', 'That code is not correct or has expired. Check it, or ask for a new one.');
        }

        $this->log('Code contact confirmed', $contact);
        // Tell the address already on the account, in case it was not them.
        $this->email->sendSummary(
            $contact->user,
            'A new contact can receive your ATS codes',
            UserContact::mask($contact->channel, $contact->value).' was added to your account. If this was not you, change your password and tell your system administrator.',
            route('contact-details.show'),
            'Review contact details',
        );
    }

    /** Where codes go unless the officer picks another place. Null for the account email. */
    public function prefer(User $user, ?UserContact $contact): void
    {
        if ($contact !== null && $contact->confirmed_at === null) {
            $this->refuse('contact', 'Confirm this contact first.');
        }
        DB::transaction(function () use ($user, $contact) {
            UserContact::query()->where('user_id', $user->id)->update(['preferred' => false]);
            UserContact::query()->whereKey($contact?->id)->update(['preferred' => true]);
        });
        $this->audit->log('security', 'Preferred code contact changed', $user, 'User', $user->id, [
            'contact' => $contact === null ? 'account email' : UserContact::mask($contact->channel, $contact->value),
        ]);
    }

    public function remove(UserContact $contact): void
    {
        $contact->delete();
        $this->log('Code contact removed', $contact);
    }

    public static function text(#[\SensitiveParameter] string $code): string
    {
        return "{$code} is your ATS code. It expires in ".self::MINUTES.' minutes. Do not share it.';
    }

    private function log(string $action, UserContact $contact): void
    {
        $this->audit->log('security', $action, $contact->user, 'User', $contact->user_id, [
            'channel' => $contact->channel,
            'contact' => UserContact::mask($contact->channel, $contact->value),
        ]);
    }

    private function refuse(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
