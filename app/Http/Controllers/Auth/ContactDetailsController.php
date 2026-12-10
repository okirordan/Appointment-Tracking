<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\UserContact;
use App\Services\CodeContacts;
use App\Services\EMemo\Signing\MemoSigningCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Contact details: the email addresses and phone numbers an officer's one-time codes are sent to. */
class ContactDetailsController extends Controller
{
    public function __construct(private CodeContacts $contacts, private MemoSigningCodes $codes) {}

    public function show(Request $request): Response
    {
        $user = $request->user();
        $added = UserContact::query()->where('user_id', $user->id)->orderBy('id')->get();
        $shown = $this->codes->showsCode() ? $request->session()->get('contact_code') : null;

        return Inertia::render('auth/contact-details', [
            'account' => ['email' => $user->email, 'preferred' => $added->where('preferred', true)->isEmpty()],
            'contacts' => $added->map(fn (UserContact $contact) => [
                'id' => $contact->id,
                'channel' => $contact->channel,
                'value' => $contact->value,
                'confirmed' => $contact->confirmed_at !== null,
                'preferred' => $contact->preferred,
                'code_sent' => $contact->confirmed_at === null && $contact->code_sent_at !== null,
                // Test environments only, as in the sign dialog.
                'code' => is_array($shown) && $shown['id'] === $contact->id ? $shown['code'] : null,
            ])->all(),
            'available' => ['email' => $this->contacts->available(UserContact::EMAIL), 'phone' => $this->contacts->available(UserContact::PHONE)],
            'limit' => CodeContacts::LIMIT,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $channel = $request->validate(['channel' => ['required', Rule::in([UserContact::EMAIL, UserContact::PHONE])]])['channel'];
        $email = $channel === UserContact::EMAIL;
        $value = $request->validate(
            ['value' => $email ? ['required', 'string', 'email', 'max:190'] : ['required', 'string', 'max:30']],
            ['value.required' => $email ? 'Enter an email address.' : 'Enter a phone number.', 'value.email' => 'Enter a valid email address.'],
        )['value'];

        return $this->confirmation($this->contacts->add($request->user(), $channel, $value));
    }

    public function code(Request $request, UserContact $contact): RedirectResponse
    {
        $this->mine($request, $contact);
        abort_if($contact->confirmed_at !== null, 409, 'This contact is already confirmed.');

        return $this->confirmation($contact);
    }

    public function confirm(Request $request, UserContact $contact): RedirectResponse
    {
        $this->mine($request, $contact);
        $code = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']], ['code.required' => 'Enter the 6-digit code.', 'code.regex' => 'Enter the 6-digit code.'])['code'];
        $this->contacts->confirm($contact, $code);

        return to_route('contact-details.show')->with('success', 'Confirmed. Your one-time codes can be sent there.');
    }

    /** Where codes go first: one of the officer's contacts, or "account" for the account email. */
    public function prefer(Request $request): RedirectResponse
    {
        $id = $request->validate(['contact' => ['required', 'string', 'max:20']])['contact'];
        $contact = $id === CodeContacts::ACCOUNT ? null : UserContact::query()->where('user_id', $request->user()->id)->findOrFail((int) $id);
        $this->contacts->prefer($request->user(), $contact);

        return to_route('contact-details.show')->with('success', 'Your codes will be sent there first.');
    }

    public function destroy(Request $request, UserContact $contact): RedirectResponse
    {
        $this->mine($request, $contact);
        $this->contacts->remove($contact);

        return to_route('contact-details.show')->with('success', 'Contact removed.');
    }

    private function confirmation(UserContact $contact): RedirectResponse
    {
        ['sent' => $sent, 'code' => $code] = $this->contacts->sendConfirmation($contact);
        $back = to_route('contact-details.show');
        if ($this->codes->showsCode()) {
            $back->with('contact_code', ['id' => $contact->id, 'code' => $code]);
        }

        return match (true) {
            $sent => $back->with('success', 'Code sent to '.UserContact::mask($contact->channel, $contact->value).'. Enter it to confirm.'),
            $this->codes->showsCode() => $back,
            ! $this->contacts->available($contact->channel) => $back->with('success', $contact->channel === UserContact::PHONE
                ? 'Phone number saved. You can confirm it once text messages are set up in ATS.'
                : 'Email address saved. You can confirm it once email is set up in ATS.'),
            default => $back->with('error', 'The code could not be sent. Try again in a moment.'),
        };
    }

    private function mine(Request $request, UserContact $contact): void
    {
        abort_unless($contact->user_id === $request->user()->id, 404);
    }
}
