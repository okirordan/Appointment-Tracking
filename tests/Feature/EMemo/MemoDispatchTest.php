<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoCategory;
use App\Models\PrincipalDelegate;
use App\Models\SubjectFile;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Fortify;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** E2: sign and dispatch; E3: Thru routing, gateway entry, return, forward and recall. */
class MemoDispatchTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        RateLimiter::clear('ememo-sign:'.$this->pitoUser->id);
    }

    private function events(Memo $memo): array
    {
        return $memo->history()->orderBy('sequence')->get()->map(fn ($entry) => $entry->event->value)->all();
    }

    public function test_the_reference_is_issued_only_on_dispatch(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm], ['thru' => [$this->acIct->id]]);
        $this->assertNull($memo->reference);

        $this->signAs($this->pitoUser, $memo)->assertRedirect(route('ememo.show', $memo))->assertSessionHasNoErrors();
        $memo->refresh();

        $this->assertNotNull($memo->reference);
        $this->assertNotNull($memo->dispatched_at);
        $this->assertSame($this->pitoUser->id, $memo->signed_by_user_id);
        $this->assertNull($memo->signed_for_user_id);
        $this->assertSame(MemoStatus::AtThru, $memo->status);
        $this->assertSame(['created', 'signed', 'dispatched'], $this->events($memo));
        $this->assertSame(1, $memo->clocks()->whereNull('completed_at')->where('kind', MemoClockKind::Thru->value)->where('position_id', $this->acIct->id)->count());
    }

    public function test_removing_a_suggested_thru_office_needs_a_reason_br_02(): void
    {
        // PITO → C/HRM: the reporting line suggests AC/ICT as a Thru stop.
        $suggested = $this->actingAs($this->pitoUser)->getJson(route('ememo.routing.suggest', ['from' => $this->pito->id, 'to' => [$this->cHrm->id]]))
            ->assertOk()->json('thru');
        $this->assertSame([$this->acIct->id], array_column($suggested, 'id'));

        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);
        $this->signAs($this->pitoUser, $memo)->assertSessionHasErrors('thru_skips');
        $this->assertNull($memo->refresh()->reference);

        $this->actingAs($this->pitoUser)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->pito, [$this->cHrm], [
            'thru_skips' => [['position_id' => $this->acIct->id, 'reason' => 'AC/ICT is on leave and agreed by phone.']],
            'lock_version' => $memo->lock_version,
        ]))->assertOk();
        $this->signAs($this->pitoUser, $memo)->assertSessionHasNoErrors();
        $memo->refresh();

        $this->assertSame(MemoStatus::WithHolder, $memo->status);
        $skipped = $memo->parties()->where('role', MemoPartyRole::Thru->value)->firstOrFail();
        $this->assertSame(MemoPartyState::Skipped, $skipped->state);
        $this->assertSame('AC/ICT is on leave and agreed by phone.', $skipped->skip_reason);
        $this->assertContains('thru_skipped', $this->events($memo));
    }

    public function test_a_submission_must_pass_through_the_ps(): void
    {
        $minister = $this->position($this->ops, 'Minister of Education and Sports', 5);
        $this->holder($minister);

        $suggested = $this->actingAs($this->pitoUser)->getJson(route('ememo.routing.suggest', ['from' => $this->pito->id, 'to' => [$minister->id], 'type' => 'submission']))
            ->assertOk()->json('thru');
        $this->assertSame([$this->acIct->id, $this->cLeit->id, $this->psOffice->id], array_column($suggested, 'id'));
        $this->assertSame('submission', end($suggested)['source']);
        $this->assertTrue(end($suggested)['required']);

        $memo = $this->draftAs($this->pitoUser, $this->pito, [$minister], ['type' => 'submission', 'thru' => [$this->acIct->id, $this->cLeit->id]]);
        $this->signAs($this->pitoUser, $memo)->assertSessionHasErrors('thru');
        $this->assertNull($memo->refresh()->dispatched_at);
    }

    public function test_category_thru_offices_cannot_be_removed(): void
    {
        $category = MemoCategory::query()->create(['name' => 'Procurement requisition', 'extra_thru_position_ids' => [$this->cHrm->id], 'active' => true]);

        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->psOffice], ['category_id' => $category->id, 'thru' => [$this->acIct->id, $this->cLeit->id]]);
        $this->signAs($this->pitoUser, $memo)->assertSessionHasErrors('thru');
    }

    public function test_a_wrong_password_is_refused_audited_and_throttled(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm], ['thru' => [$this->acIct->id]]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->signAs($this->pitoUser, $memo, 'wrong-password')->assertSessionHasErrors(['credential' => 'That password or code is not correct.']);
        }
        $this->assertSame(5, AuditLog::query()->where('action', 'Failed e-Memo signing re-authentication')->where('actor_user_id', $this->pitoUser->id)->count());

        // The sixth attempt is locked out, even with the right password.
        $this->signAs($this->pitoUser, $memo)->assertSessionHasErrors('credential');
        $this->assertStringStartsWith('Too many failed attempts', session('errors')->first('credential'));
        $this->assertNull($memo->refresh()->reference);
        $this->assertSame(MemoStatus::Draft, $memo->status);
    }

    public function test_an_authenticator_code_can_confirm_the_signature(): void
    {
        $google = app(Google2FA::class);
        $secret = $google->generateSecretKey();
        $this->pitoUser->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm], ['thru' => [$this->acIct->id]]);
        $this->signAs($this->pitoUser, $memo, $google->getCurrentOtp($secret))->assertSessionHasNoErrors();

        $this->assertNotNull($memo->refresh()->reference);
    }

    public function test_an_officer_below_the_signing_level_drafts_for_a_signing_office_and_cannot_dispatch(): void
    {
        // Their own office, which cannot sign, is not a valid From office.
        $this->actingAs($this->itoUser)->postJson(route('ememo.drafts.store'), $this->payload($this->ito, [$this->cHrm]))
            ->assertJsonValidationErrors('from_position_id');

        // From the PITO's office they draft, and the PITO reviews and signs.
        $memo = $this->draftAs($this->itoUser, $this->pito, [$this->cHrm]);
        $this->signAs($this->itoUser, $memo)->assertForbidden();
        $this->assertNull($memo->refresh()->reference);
    }

    public function test_a_delegate_needs_the_dispatch_for_scope_and_then_signs_for_the_principal(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm], ['thru' => [$this->acIct->id]]);
        $pa = User::factory()->role(Role::Secretary)->create();

        $assignment = PrincipalDelegate::query()->create(['principal_user_id' => $this->pitoUser->id, 'delegate_user_id' => $pa->id, 'active' => true, 'starts_on' => today(), 'memo_scopes' => ['view', 'draft']]);
        $this->actingAs($pa)->post(route('acting-for.start', $this->pitoUser))->assertRedirect();
        $this->assertSame($this->pitoUser->id, auth()->id());
        $this->post(route('ememo.dispatch', $memo), ['credential' => self::PASSWORD, 'confirm' => '1'])->assertForbidden();

        $assignment->update(['memo_scopes' => ['view', 'draft', 'dispatch_for']]);
        // The delegate confirms with their own password, never the principal's.
        $this->post(route('ememo.dispatch', $memo), ['credential' => self::PASSWORD, 'confirm' => '1'])->assertSessionHasNoErrors();
        $memo->refresh();

        $this->assertNotNull($memo->reference);
        $this->assertSame($pa->id, $memo->signed_by_user_id);
        $this->assertSame($this->pitoUser->id, $memo->signed_for_user_id);
        $this->assertSame('for', $memo->signature_mode);
    }

    public function test_the_thru_chain_and_gateway_are_followed_in_order(): void
    {
        $memo = $this->sendAs($this->pitoUser, $this->pito, [$this->psOffice], ['thru' => [$this->acIct->id, $this->cLeit->id]]);
        $this->assertSame(MemoStatus::AtThru, $memo->status);

        // Only the current Thru office may endorse.
        $this->actingAs($this->commissioner)->post(route('ememo.actions.endorse', $memo))->assertForbidden();
        $this->actingAs($this->ac)->post(route('ememo.actions.endorse', $memo), ['note' => 'Supported.'])->assertRedirect(route('ememo.show', $memo));
        $this->assertSame(MemoStatus::AtThru, $memo->refresh()->status);

        $this->actingAs($this->commissioner)->post(route('ememo.actions.endorse', $memo))->assertSessionHasNoErrors();
        $memo->refresh();

        $this->assertSame(MemoStatus::AtGateway, $memo->status);
        $gatewayClock = $memo->clocks()->whereNull('completed_at')->firstOrFail();
        $this->assertSame(MemoClockKind::Gateway, $gatewayClock->kind);
        $this->assertSame($this->ops->id, $gatewayClock->organizational_unit_id);
        $this->assertSame(['created', 'signed', 'dispatched', 'endorsed', 'endorsed', 'entered_gateway'], $this->events($memo));
    }

    public function test_confidential_memos_bypass_the_gateway_and_cannot_be_copied(): void
    {
        $this->actingAs($this->commissioner)->postJson(route('ememo.drafts.store'), $this->payload($this->cLeit, [$this->psOffice], ['confidential' => true, 'cc' => [$this->cHrm->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('cc');

        $open = $this->sendAs($this->commissioner, $this->cLeit, [$this->psOffice]);
        $this->assertSame(MemoStatus::AtGateway, $open->status);

        $confidential = $this->sendAs($this->commissioner, $this->cLeit, [$this->psOffice], ['confidential' => true]);
        $this->assertSame(MemoStatus::WithHolder, $confidential->status);
        $this->assertSame(1, $confidential->clocks()->whereNull('completed_at')->where('kind', MemoClockKind::Holder->value)->where('position_id', $this->psOffice->id)->count());
    }

    public function test_recall_is_refused_once_a_recipient_has_opened_the_memo(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm]);

        $this->actingAs($this->hrmHead)->get(route('ememo.show', $memo))->assertOk();
        $this->assertNotNull($memo->parties()->where('role', MemoPartyRole::To->value)->value('first_opened_at'));

        $this->actingAs($this->commissioner)->post(route('ememo.actions.recall', $memo), ['reason' => 'Wrong figures.'])
            ->assertSessionHasErrors(['memo' => 'Recall is no longer possible: Commissioner – HRM opened the memo on 9 Dec 2026, 10:00.']);
        $this->assertSame(MemoStatus::WithHolder, $memo->refresh()->status);
    }

    public function test_an_unopened_memo_can_be_recalled_and_copied_to_a_new_draft(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm]);

        // The sender opening their own memo does not block recall.
        $this->actingAs($this->commissioner)->get(route('ememo.show', $memo))->assertOk();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.recall', $memo), ['reason' => 'Wrong figures.'])->assertSessionHasNoErrors();
        $memo->refresh();

        $this->assertSame(MemoStatus::Recalled, $memo->status);
        $this->assertSame(0, $memo->clocks()->whereNull('completed_at')->count());

        $this->actingAs($this->commissioner)->post(route('ememo.actions.copy', $memo))->assertRedirect();
        $copy = Memo::query()->where('parent_memo_id', $memo->id)->firstOrFail();
        $this->assertSame(MemoStatus::Draft, $copy->status);
        $this->assertNull($copy->reference);
        $this->assertSame($memo->subject, $copy->subject);
        $this->assertSame(MemoStatus::Recalled, $memo->refresh()->status, 'the original is unchanged');
    }

    public function test_the_senders_due_date_sets_the_addressees_deadline_and_the_subject_file_is_kept(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00', config('ememo.timezone')));
        $file = SubjectFile::query()->create(['code' => 'LEIT/TMIS/01', 'title' => 'TMIS', 'status' => 'open']);

        // A past date and a closed or confidential file are refused.
        $this->actingAs($this->hrmHead)->postJson(route('ememo.drafts.store'), $this->payload($this->cHrm, [$this->cLeit], ['requested_due_on' => '2026-12-01']))
            ->assertJsonValidationErrors('requested_due_on');

        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit], ['requested_due_on' => '2026-12-09', 'subject_file_id' => $file->id]);
        $this->assertSame($file->id, $memo->subject_file_id);
        $clock = $memo->clocks()->where('kind', MemoClockKind::Holder->value)->firstOrFail();
        [, $end] = app(EMemoSettings::class)->officeHours();
        $this->assertTrue(
            CarbonImmutable::parse('2026-12-09', config('ememo.timezone'))->startOfDay()->addMinutes($end)->equalTo($clock->due_at),
            'the clock runs to close of business on the chosen day',
        );

        // Without a date the priority's turnaround applies.
        $plain = $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit]);
        $this->assertNotEquals($clock->due_at, $plain->clocks()->where('kind', MemoClockKind::Holder->value)->value('due_at'));
    }

    public function test_a_folder_exports_to_excel_with_subjects_only_and_is_logged(): void
    {
        $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit]);

        $response = $this->actingAs($this->commissioner)->get(route('ememo.folders.export', ['folder' => 'inbox']));
        $response->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'ememo').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        @unlink($path);

        $this->assertSame('Subject', $sheet->getCell('B1')->getValue());
        $this->assertSame('Requisition for two biometric attendance systems', $sheet->getCell('B2')->getValue());
        $cells = collect($sheet->toArray())->flatten()->implode(' ');
        $this->assertStringNotContainsString('face recognition', $cells, 'An export never carries the memo body.');
        $this->assertSame(1, AuditLog::query()->where('category', 'ememo')->where('action', 'Exported the Inbox folder to Excel')
            ->where('actor_user_id', $this->commissioner->id)->count());

        $this->actingAs($this->commissioner)->get(route('ememo.folders.export', ['folder' => 'nonsense']))->assertNotFound();
    }

    public function test_the_holder_links_a_subject_file_and_it_is_in_the_history(): void
    {
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit]);
        $open = SubjectFile::query()->create(['code' => 'LEIT/TMIS/01', 'title' => 'TMIS', 'status' => 'open']);
        $secret = SubjectFile::query()->create(['code' => 'HRM/DISC/01', 'title' => 'Discipline', 'status' => 'open', 'confidential' => true]);

        // Only the holder may link; the sender cannot.
        $this->actingAs($this->hrmHead)->post(route('ememo.actions.subject-file', $memo), ['subject_file_id' => $open->id])->assertForbidden();
        // A confidential file takes only a confidential memo.
        $this->actingAs($this->commissioner)->post(route('ememo.actions.subject-file', $memo), ['subject_file_id' => $secret->id])
            ->assertSessionHasErrors('subject_file_id');

        $this->actingAs($this->commissioner)->post(route('ememo.actions.subject-file', $memo), ['subject_file_id' => $open->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($open->id, $memo->fresh()->subject_file_id);
        $this->assertSame(1, $memo->fresh()->folio_number, 'the memo takes the next folio on the file');
        $this->assertSame(2, $open->fresh()->next_folio);
        $this->assertTrue($memo->history()->where('event', MemoEventType::Filed->value)->exists());
        // Once it has a folio, only Records may move it.
        $this->actingAs($this->commissioner)->post(route('ememo.actions.subject-file', $memo), ['subject_file_id' => $open->id])->assertForbidden();

        // A file chosen in the draft gives the folio at dispatch.
        $drafted = $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit], ['subject_file_id' => $open->id]);
        $this->assertSame(2, $drafted->fresh()->folio_number);
    }

    public function test_the_addressee_can_return_or_forward(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm]);

        $this->actingAs($this->commissioner)->post(route('ememo.actions.forward', $memo), ['position_id' => $this->psOffice->id])->assertForbidden();
        $this->actingAs($this->hrmHead)->post(route('ememo.actions.forward', $memo), ['position_id' => $this->psOffice->id, 'note' => 'For your information.'])->assertSessionHasNoErrors();
        $forwardee = $memo->parties()->where('role', MemoPartyRole::Forwardee->value)->firstOrFail();
        $this->assertSame($this->psOffice->id, $forwardee->position_id);
        $this->assertSame(1, $memo->clocks()->whereNull('completed_at')->where('position_id', $this->psOffice->id)->count());

        $this->actingAs($this->hrmHead)->post(route('ememo.actions.return', $memo), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->hrmHead)->post(route('ememo.actions.return', $memo), ['reason' => 'Attach the quotations.'])->assertSessionHasNoErrors();
        $memo->refresh();

        $this->assertSame(MemoStatus::Returned, $memo->status);
        $this->assertSame(0, $memo->clocks()->whereNull('completed_at')->count());
        $this->assertContains(MemoEventType::Returned->value, $this->events($memo));
    }
}
