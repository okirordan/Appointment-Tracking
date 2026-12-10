<?php

namespace Tests\Feature\EMemo;

use App\Mail\MemoSigningCodeMail;
use App\Models\AuditLog;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoSigningCode;
use App\Models\PrincipalDelegate;
use App\Models\Setting;
use App\Models\User;
use App\Services\EMemo\Signing\MemoSigningCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** A memo is signed with a one-time code from email or an authenticator app, never with the password. */
class MemoSigningCodeTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private Memo $memo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        Mail::fake();
        config(['ememo.show_signing_code' => false]);
        foreach (['email_notifications_enabled' => '1', 'mail_smtp_host' => 'smtp.test', 'mail_smtp_port' => '587', 'mail_from_address' => 'ats@example.test'] as $key => $value) {
            Setting::put($key, $value);
        }
        $this->itoUser->forceFill(['email' => 'daniel@example.test'])->save();
        $this->memo = $this->draftAs($this->itoUser, $this->ito, [$this->cHrm]);
    }

    private function ask(?User $user = null, ?Memo $memo = null): TestResponse
    {
        return $this->actingAs($user ?? $this->itoUser)->postJson(route('ememo.signing-code', $memo ?? $this->memo));
    }

    private function emailed(): string
    {
        return Mail::sent(MemoSigningCodeMail::class)->last()->code;
    }

    public function test_the_code_is_emailed_to_the_signer_and_signs_the_memo_once(): void
    {
        $this->ask()->assertOk()->assertExactJson(['sent_to' => 'd•••••@example.test', 'minutes' => 10, 'resend_seconds' => 30]);
        Mail::assertSent(MemoSigningCodeMail::class, fn (MemoSigningCodeMail $mail) => $mail->hasTo('daniel@example.test')
            && str_contains($mail->render(), $mail->code) && ! str_contains((string) $mail->envelope()->subject, $mail->code));
        $code = $this->emailed();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertStringNotContainsString($code, MemoSigningCode::query()->sole()->code_hash);
        $this->assertStringNotContainsString($code, AuditLog::query()->get()->toJson());

        $this->signAs($this->itoUser, $this->memo, $code)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($this->memo->refresh()->isDispatched());
        $this->assertSame('image_otp', $this->memo->signature_method);
        $this->assertNotNull(MemoSigningCode::query()->sole()->used_at);
        $this->assertNull(app(MemoSigningCodes::class)->match($this->itoUser, $this->memo, $code));
    }

    public function test_the_password_no_longer_signs(): void
    {
        $this->signAs($this->itoUser, $this->memo, self::PASSWORD)->assertSessionHasErrors('credential');
        $this->assertFalse($this->memo->refresh()->isDispatched());
    }

    public function test_a_code_is_only_for_its_signer_and_memo_and_expires(): void
    {
        $other = $this->draftAs($this->itoUser, $this->ito, [$this->cHrm]);
        $this->ask()->assertOk();
        $code = $this->emailed();
        $this->signAs($this->itoUser, $other, $code)->assertSessionHasErrors('credential');
        $this->assertNull(app(MemoSigningCodes::class)->match($this->pitoUser, $this->memo, $code));
        $this->ask($this->pitoUser)->assertForbidden();

        $this->travel(11)->minutes();
        $this->signAs($this->itoUser, $this->memo, $code)->assertSessionHasErrors('credential');
        $this->assertFalse($this->memo->refresh()->isDispatched());
    }

    public function test_a_new_code_replaces_the_old_one_after_a_short_wait(): void
    {
        $this->ask()->assertOk();
        $first = $this->emailed();
        $this->ask()->assertJsonValidationErrors('credential');
        $this->travel(31)->seconds();
        $this->ask()->assertOk();
        $this->assertSame(1, MemoSigningCode::query()->count());
        $this->assertTrue($first === $this->emailed() || app(MemoSigningCodes::class)->match($this->itoUser, $this->memo, $first) === null);
        $this->signAs($this->itoUser, $this->memo, $this->emailed())->assertSessionHasNoErrors();
    }

    public function test_a_submission_that_fails_leaves_the_code_usable(): void
    {
        $this->ask()->assertOk();
        $code = $this->emailed();
        $to = $this->memo->parties()->where('role', 'to')->first();
        $this->memo->parties()->where('role', 'to')->delete();
        $this->signAs($this->itoUser, $this->memo, $code)->assertSessionHasErrors('to');
        $this->memo->parties()->create($to->only(['role', 'sequence', 'position_id', 'state', 'label_snapshot']));
        $this->signAs($this->itoUser, $this->memo, $code)->assertSessionHasNoErrors();
        $this->assertTrue($this->memo->refresh()->isDispatched());
    }

    public function test_no_code_is_sent_for_a_memo_that_is_not_ready(): void
    {
        $draft = $this->draftAs($this->itoUser, $this->ito, [], ['subject' => '']);
        $this->ask(memo: $draft)->assertJsonValidationErrors(['to', 'subject']);
        Mail::assertNothingSent();
    }

    public function test_someone_who_cannot_be_emailed_is_told_what_to_do(): void
    {
        $this->itoUser->forceFill(['email' => null])->save();
        $this->ask()->assertJsonValidationErrors(['credential' => 'There is nowhere to send your code. Add an email address under Contact details']);
        $this->itoUser->forceFill(['email' => 'daniel@example.test'])->save();
        Setting::put('email_notifications_enabled', '0');
        $this->ask()->assertJsonValidationErrors(['credential' => 'Codes cannot be emailed at the moment.']);
        $this->assertSame(0, MemoSigningCode::query()->count());

        $options = app(MemoSigningCodes::class)->options($this->itoUser->fresh());
        $this->assertSame([[], false, false], [$options['destinations'], $options['app'], $options['shown']]);
    }

    public function test_an_authenticator_code_signs_without_any_email(): void
    {
        $google = app(Google2FA::class);
        $secret = $google->generateSecretKey();
        $this->itoUser->forceFill(['email' => null, 'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret), 'two_factor_confirmed_at' => now()])->save();
        $this->assertTrue(app(MemoSigningCodes::class)->options($this->itoUser->fresh())['app']);
        $this->signAs($this->itoUser, $this->memo, $google->getCurrentOtp($secret))->assertSessionHasNoErrors();
        $this->assertTrue($this->memo->refresh()->isDispatched());
    }

    public function test_a_delegates_code_goes_to_the_delegate_not_the_principal(): void
    {
        $pa = User::factory()->create(['email' => 'pa@example.test']);
        $this->specimen($pa);
        PrincipalDelegate::query()->create(['principal_user_id' => $this->itoUser->id, 'delegate_user_id' => $pa->id, 'active' => true, 'starts_on' => today(), 'memo_scopes' => ['view', 'draft', 'dispatch_for']]);
        $this->actingAs($pa)->post(route('acting-for.start', $this->itoUser))->assertRedirect();
        $this->postJson(route('ememo.signing-code', $this->memo))->assertOk();
        Mail::assertSent(MemoSigningCodeMail::class, fn (MemoSigningCodeMail $mail) => $mail->hasTo('pa@example.test') && ! $mail->hasTo('daniel@example.test'));
        $this->post(route('ememo.dispatch', $this->memo), ['credential' => $this->emailed(), 'confirm' => '1'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($pa->id, $this->memo->refresh()->signed_by_user_id);
    }

    /** @return array<string, array{0: string, 1: ?bool, 2: bool}> */
    public static function environments(): array
    {
        return [
            'local' => ['local', null, true],
            'local, switched off' => ['local', false, false],
            'staging' => ['staging', null, false],
            'staging, switched on' => ['staging', true, true],
            'production' => ['production', null, false],
            'production, switched on by mistake' => ['production', true, false],
        ];
    }

    #[DataProvider('environments')]
    public function test_the_code_is_shown_on_the_page_only_outside_production(string $environment, ?bool $setting, bool $shown): void
    {
        $this->app['env'] = $environment;
        config(['ememo.show_signing_code' => $setting]);
        $codes = app(MemoSigningCodes::class);
        $this->assertSame($shown, $codes->showsCode());
        $this->assertSame($shown, $codes->options($this->itoUser)['shown']);
        $this->assertSame($shown, array_key_exists('code', $codes->send($this->itoUser, $this->memo)));
        $this->app['env'] = 'testing';
    }

    public function test_in_development_the_shown_code_works_without_an_email_address(): void
    {
        config(['ememo.show_signing_code' => true]);
        $this->itoUser->forceFill(['email' => null])->save();
        $code = $this->ask()->assertOk()->assertJsonPath('sent_to', null)->json('code');
        Mail::assertNothingSent();
        $this->signAs($this->itoUser, $this->memo, $code)->assertSessionHasNoErrors();
        $this->assertTrue($this->memo->refresh()->isDispatched());
    }
}
