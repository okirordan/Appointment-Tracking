<?php

namespace Tests\Feature\Auth;

use App\Mail\ContactCodeMail;
use App\Mail\MemoSigningCodeMail;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserContact;
use App\Services\CodeContacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Officers choose where their one-time codes go, and each place is confirmed before it is used. */
class ContactDetailsTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        Mail::fake();
        Http::preventStrayRequests();
        config(['ememo.show_signing_code' => false]);
        foreach (['email_notifications_enabled' => '1', 'mail_smtp_host' => 'smtp.test', 'mail_smtp_port' => '587', 'mail_from_address' => 'ats@example.test'] as $key => $value) {
            Setting::put($key, $value);
        }
        $this->user = $this->itoUser;
        $this->user->forceFill(['email' => 'daniel@example.test'])->save();
        $this->signIn($this->user);
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function textMessages(int $status = 101): void
    {
        config(['services.africastalking' => ['username' => 'ministry', 'key' => 'test-key', 'sender_id' => null]]);
        Http::fake(['api.africastalking.com/*' => Http::response(['SMSMessageData' => ['Recipients' => [['statusCode' => $status]]]], 201)]);
    }

    private function add(string $channel, string $value): TestResponse
    {
        return $this->post(route('contact-details.store'), ['channel' => $channel, 'value' => $value]);
    }

    private function confirmed(string $channel, string $value): UserContact
    {
        return UserContact::query()->create(['user_id' => $this->user->id, 'channel' => $channel, 'value' => $value, 'confirmed_at' => now()]);
    }

    public function test_the_page_asks_for_the_password_first(): void
    {
        $this->withSession(['auth.password_confirmed_at' => 0])->get(route('contact-details.show'))->assertRedirect(route('password.confirm'));
        $this->add('email', 'other@example.test')->assertRedirect(route('password.confirm'));
        $this->assertSame(0, UserContact::query()->count());
    }

    public function test_an_added_email_receives_codes_only_after_it_is_confirmed(): void
    {
        $this->add('email', ' Personal@Example.test ')->assertSessionHasNoErrors()->assertRedirect(route('contact-details.show'));
        $contact = UserContact::query()->sole();
        $this->assertSame('personal@example.test', $contact->value);
        $this->assertSame(['account'], app(CodeContacts::class)->destinations($this->user)->pluck('id')->all());

        $code = Mail::sent(ContactCodeMail::class, fn (ContactCodeMail $mail) => $mail->hasTo('personal@example.test'))->sole()->code;
        $this->assertStringNotContainsString($code, $contact->code_hash);
        $this->post(route('contact-details.confirm', $contact), ['code' => $code === '111111' ? '222222' : '111111'])->assertSessionHasErrors('code');
        $this->post(route('contact-details.confirm', $contact), ['code' => $code])->assertSessionHasNoErrors();
        $this->assertNotNull($contact->refresh()->confirmed_at);
        $this->assertNull($contact->code_hash);
        $this->assertSame(['account', (string) $contact->id], app(CodeContacts::class)->destinations($this->user)->pluck('id')->all());

        $log = AuditLog::query()->get()->toJson();
        $this->assertStringContainsString('Code contact confirmed', $log);
        $this->assertStringNotContainsString($code, $log);
        $this->assertStringNotContainsString('personal@example.test', $log);
    }

    public function test_a_confirmation_code_expires_and_stops_after_five_wrong_tries(): void
    {
        $this->add('email', 'personal@example.test');
        $contact = UserContact::query()->sole();
        $code = Mail::sent(ContactCodeMail::class)->last()->code;
        $this->post(route('contact-details.code', $contact))->assertSessionHasErrors('code');
        foreach (range(1, 5) as $_) {
            $this->post(route('contact-details.confirm', $contact), ['code' => $code === '111111' ? '222222' : '111111'])->assertSessionHasErrors('code');
        }
        $this->post(route('contact-details.confirm', $contact), ['code' => $code])->assertSessionHasErrors('code');

        $this->travel(2)->minutes();
        $this->signIn($this->user);
        $this->post(route('contact-details.code', $contact))->assertSessionHasNoErrors();
        $code = Mail::sent(ContactCodeMail::class)->last()->code;
        $this->travel(11)->minutes();
        $this->signIn($this->user);
        $this->post(route('contact-details.confirm', $contact), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertNull($contact->refresh()->confirmed_at);
    }

    /** @return array<string, array{0: string, 1: ?string}> */
    public static function numbers(): array
    {
        return [
            'local' => ['0772 123456', '+256772123456'],
            'international' => ['+256 (772) 123-456', '+256772123456'],
            'without the plus' => ['256772123456', '+256772123456'],
            'with 00' => ['00256772123456', '+256772123456'],
            'another country' => ['+44 20 7946 0958', '+442079460958'],
            'too short' => ['0772', null],
            'not a number' => ['call me', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_phone_numbers_are_stored_in_one_form(string $typed, ?string $stored): void
    {
        $response = $this->add('phone', $typed);
        $stored === null ? $response->assertSessionHasErrors('value') : $response->assertSessionHasNoErrors();
        $this->assertSame($stored, UserContact::query()->value('value'));
    }

    public function test_a_number_is_saved_but_not_used_until_text_messages_are_set_up(): void
    {
        $this->add('phone', '0772123456')->assertSessionHasNoErrors()->assertSessionHas('success', 'Phone number saved. You can confirm it once text messages are set up in ATS.');
        Http::assertNothingSent();
        $this->get(route('contact-details.show'))->assertInertia(fn (AssertableInertia $page) => $page->component('auth/contact-details')
            ->where('available', ['email' => true, 'phone' => false])->where('contacts.0.confirmed', false)->where('contacts.0.code', null));

        $this->textMessages();
        $contact = UserContact::query()->sole();
        $this->post(route('contact-details.code', $contact))->assertSessionHasNoErrors();
        preg_match('/\d{6}/', (string) Http::recorded()->last()[0]['message'], $code);
        $this->post(route('contact-details.confirm', $contact), ['code' => $code[0]])->assertSessionHasNoErrors();
        Http::assertSent(fn ($request) => $request['to'] === '+256772123456' && $request->hasHeader('apiKey', 'test-key'));
        $this->assertNotNull($contact->refresh()->confirmed_at);
    }

    public function test_a_refused_text_message_is_reported(): void
    {
        $this->textMessages(403);
        $this->add('phone', '0772123456')->assertSessionHas('error', 'The code could not be sent. Try again in a moment.');
        $this->assertNull(UserContact::query()->sole()->code_sent_at);
    }

    public function test_the_signing_code_goes_to_the_preferred_contact_or_the_one_picked(): void
    {
        $this->textMessages();
        $email = $this->confirmed('email', 'personal@example.test');
        $phone = $this->confirmed('phone', '+256772123456');
        $memo = $this->draftAs($this->user, $this->ito, [$this->cHrm]);
        $this->signIn($this->user);
        $this->put(route('contact-details.prefer'), ['contact' => (string) $email->id])->assertSessionHasNoErrors();

        $this->postJson(route('ememo.signing-code', $memo))->assertOk()->assertJsonPath('sent_to', 'p•••••@example.test');
        Mail::assertSent(MemoSigningCodeMail::class, fn (MemoSigningCodeMail $mail) => $mail->hasTo('personal@example.test') && ! $mail->hasTo('daniel@example.test'));

        $this->travel(31)->seconds();
        $this->postJson(route('ememo.signing-code', $memo), ['to' => (string) $phone->id])->assertOk()->assertJsonPath('sent_to', '+256•••••456');
        preg_match('/\d{6}/', (string) Http::recorded()->last()[0]['message'], $code);
        $this->signAs($this->user, $memo, $code[0])->assertSessionHasNoErrors();
        $this->assertTrue($memo->refresh()->isDispatched());
    }

    public function test_nobody_can_use_or_change_someone_elses_contact(): void
    {
        $contact = $this->confirmed('email', 'personal@example.test');
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $this->signIn($this->pitoUser);
        $this->postJson(route('ememo.signing-code', $memo), ['to' => (string) $contact->id])->assertJsonValidationErrors('credential');
        $this->delete(route('contact-details.destroy', $contact))->assertNotFound();
        $this->post(route('contact-details.code', $contact))->assertNotFound();
        $this->post(route('contact-details.confirm', $contact), ['code' => '123456'])->assertNotFound();
        $this->put(route('contact-details.prefer'), ['contact' => (string) $contact->id])->assertNotFound();
        $this->assertModelExists($contact);
        Mail::assertNotSent(MemoSigningCodeMail::class);
    }

    public function test_contacts_are_limited_unique_and_removable(): void
    {
        $this->add('email', 'DANIEL@example.test')->assertSessionHasErrors(['value' => 'This is already on your list.']);
        $first = $this->confirmed('email', 'one@example.test');
        $this->add('email', 'one@example.test')->assertSessionHasErrors('value');
        foreach (range(2, CodeContacts::LIMIT) as $number) {
            $this->confirmed('email', "{$number}@example.test");
        }
        $this->add('email', 'more@example.test')->assertSessionHasErrors('value');
        $this->delete(route('contact-details.destroy', $first))->assertSessionHasNoErrors();
        $this->assertModelMissing($first);
    }
}
