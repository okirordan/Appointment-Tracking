<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Models\EMemo\Memo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** E1: compose, drafts, autosave, review; E9: attachments; E11: official view and print. */
class MemoComposeTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        Storage::fake(config('ememo.disk'));
    }

    public function test_the_compose_page_offers_my_offices_and_their_supervisors(): void
    {
        $this->actingAs($this->itoUser)->get(route('ememo.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('ememo/compose')
                ->where('draft', null)
                // The IT Officer's own office is below the signing level, so it is not offered:
                // the three signing offices above it are, for review and signature.
                ->where('options.from', fn ($from) => collect($from)->pluck('mine', 'value')->sortKeys()->all() === collect([
                    $this->pito->id => false, $this->acIct->id => false, $this->cLeit->id => false,
                ])->sortKeys()->all())
                // From shows who is writing and their post; each signing office shows its holder.
                ->where('author.name', $this->itoUser->full_name)
                ->where('author.position', 'IT Officer')
                // The nearest senior office comes first: it receives the draft and signs it.
                ->where('options.from.0.value', $this->pito->id)
                ->where('options.from', fn ($from) => collect($from)->firstWhere('value', $this->acIct->id)['holder'] === $this->ac->full_name)
                ->where('limits.subject', 250));
    }

    public function test_a_memo_addressed_to_the_nearest_senior_office_is_signed_further_up(): void
    {
        $memo = $this->draftAs($this->itoUser, $this->acIct, [$this->pito]);
        $this->assertSame($this->acIct->id, $memo->origin_position_id);
        $this->assertSame([$this->pito->id], $memo->parties()->where('role', 'to')->pluck('position_id')->all());
    }

    public function test_someone_with_no_office_drafts_for_the_head_of_their_unit(): void
    {
        $officer = User::factory()->role(Role::Officer)->create(['organizational_unit_id' => $this->leit->id]);
        $this->assertTrue($officer->can('create', Memo::class));

        $this->actingAs($officer)->get(route('ememo.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('options.from.0.value', $this->cLeit->id)
                ->where('options.from.0.mine', false)
                ->where('author.position', null));

        // They cannot sign it; the head reviews and signs.
        $memo = $this->draftAs($officer, $this->cLeit, [$this->cHrm]);
        $this->actingAs($officer)->post(route('ememo.drafts.review', $memo))->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::UnderReview, $memo->refresh()->status);
    }

    public function test_autosave_creates_then_updates_the_draft_and_detects_conflicts(): void
    {
        $response = $this->actingAs($this->pitoUser)->postJson(route('ememo.drafts.store'), $this->payload($this->pito, [$this->cHrm]))->assertOk();
        $memo = Memo::query()->where('uuid', $response->json('uuid'))->firstOrFail();
        $this->assertSame(MemoStatus::Draft, $memo->status);
        $this->assertSame($this->pitoUser->id, $memo->created_by_user_id);
        $this->assertSame([$this->cHrm->id], $memo->parties()->where('role', MemoPartyRole::To->value)->pluck('position_id')->all());

        $version = $response->json('lock_version');
        $this->actingAs($this->pitoUser)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->pito, [$this->cHrm], ['subject' => 'Updated subject', 'lock_version' => $version]))
            ->assertOk()->assertJsonPath('lock_version', $version + 1);
        $this->assertSame('Updated subject', $memo->refresh()->subject);

        // A second tab still holding the old version is refused, not silently overwritten.
        $this->actingAs($this->pitoUser)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->pito, [$this->cHrm], ['subject' => 'Stale tab', 'lock_version' => $version]))
            ->assertStatus(409);
        $this->assertSame('Updated subject', $memo->refresh()->subject);

        // Autosaves add at most one history entry per 15 minutes, not one per save.
        $events = fn () => $memo->history()->orderBy('sequence')->get()->map(fn ($entry) => $entry->event->value)->all();
        $this->assertSame(['created'], $events());

        $this->travel(16)->minutes();
        foreach ([$version + 1, $version + 2] as $current) {
            $this->actingAs($this->pitoUser)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->pito, [$this->cHrm], ['subject' => "Edit {$current}", 'lock_version' => $current]))->assertOk();
        }
        $this->assertSame(['created', 'draft_edited'], $events());
    }

    public function test_the_body_is_sanitised_when_saved(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm], [
            'body_html' => '<p onclick="steal()">Kindly approve.<script>alert(1)</script></p><img src=x onerror=alert(1)><p><a href="javascript:alert(1)">here</a></p>',
        ]);

        $this->assertSame('<p>Kindly approve.</p><p>here</p>', $memo->body_html);
        $this->assertSame("Kindly approve.\nhere", $memo->body_text);
    }

    public function test_drafts_validate_the_from_office_and_subject_length(): void
    {
        $this->actingAs($this->itoUser)->postJson(route('ememo.drafts.store'), $this->payload($this->cHrm, [$this->pito]))
            ->assertUnprocessable()->assertJsonValidationErrors('from_position_id');
        $this->actingAs($this->pitoUser)->postJson(route('ememo.drafts.store'), $this->payload($this->pito, [$this->cHrm], ['subject' => str_repeat('a', 251)]))
            ->assertUnprocessable()->assertJsonValidationErrors('subject');
    }

    public function test_only_the_drafter_can_see_or_change_a_draft(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm]);

        $this->actingAs($this->hrmHead)->get(route('ememo.show', $memo))->assertForbidden();
        $this->actingAs($this->hrmHead)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->pito, [$this->cHrm]))->assertForbidden();
        $this->actingAs($this->hrmHead)->delete(route('ememo.drafts.destroy', $memo))->assertForbidden();

        $this->actingAs($this->pitoUser)->delete(route('ememo.drafts.destroy', $memo))->assertRedirect(route('ememo.dashboard'));
        $this->assertSoftDeleted($memo);
    }

    public function test_a_drafter_sends_to_the_signatory_who_can_edit_sign_or_return_it(): void
    {
        $memo = $this->draftAs($this->itoUser, $this->pito, [$this->cHrm], ['thru' => [$this->acIct->id]]);

        $this->actingAs($this->itoUser)->post(route('ememo.drafts.review', $memo))->assertRedirect(route('ememo.show', $memo));
        $memo->refresh();
        $this->assertSame(MemoStatus::UnderReview, $memo->status);
        $this->assertSame(1, $memo->clocks()->whereNull('completed_at')->where('kind', MemoClockKind::Review->value)->count());

        // The drafter can no longer edit; the signatory office can.
        $this->actingAs($this->itoUser)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->pito, [$this->cHrm], ['lock_version' => $memo->lock_version]))->assertForbidden();
        $this->actingAs($this->pitoUser)->get(route('ememo.drafts.edit', $memo))->assertOk();

        $this->actingAs($this->pitoUser)->post(route('ememo.drafts.return', $memo), ['note' => ''])->assertSessionHasErrors('note');
        $this->actingAs($this->pitoUser)->post(route('ememo.drafts.return', $memo), ['note' => 'Add the cost estimate.'])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::Draft, $memo->refresh()->status);

        $this->actingAs($this->itoUser)->post(route('ememo.drafts.review', $memo))->assertSessionHasNoErrors();
        $this->signAs($this->pitoUser, $memo->refresh())->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertNotNull($memo->reference);
        $this->assertSame($this->pitoUser->id, $memo->signed_by_user_id);
        $this->assertSame($this->itoUser->id, $memo->created_by_user_id);
    }

    public function test_attachments_are_typed_authorised_and_every_download_is_logged(): void
    {
        $memo = $this->draftAs($this->pitoUser, $this->pito, [$this->cHrm], ['thru' => [$this->acIct->id]]);

        $this->actingAs($this->pitoUser)->post(route('ememo.drafts.attachments.store', $memo), ['file' => UploadedFile::fake()->create('script.html', 4, 'text/html')])
            ->assertSessionHasErrors('file');
        $this->actingAs($this->hrmHead)->post(route('ememo.drafts.attachments.store', $memo), ['file' => UploadedFile::fake()->create('quotation.pdf', 40, 'application/pdf')])
            ->assertForbidden();
        $this->actingAs($this->pitoUser)->post(route('ememo.drafts.attachments.store', $memo), ['file' => UploadedFile::fake()->create('quotation.pdf', 40, 'application/pdf')])
            ->assertSessionHasNoErrors();

        $attachment = $memo->attachments()->firstOrFail();
        Storage::disk(config('ememo.disk'))->assertExists($attachment->path);
        $this->assertSame(64, strlen((string) $attachment->sha256));

        $this->signAs($this->pitoUser, $memo)->assertSessionHasNoErrors();
        $outsider = $this->holder($this->position($this->leit, 'Records Officer', 70));

        $this->actingAs($outsider)->get(route('ememo.attachments.download', [$memo, $attachment]))->assertForbidden();
        $this->actingAs($this->ac)->get(route('ememo.attachments.download', [$memo, $attachment]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertDownload('quotation.pdf');

        $downloads = $memo->history()->where('event', 'attachment_downloaded')->get();
        $this->assertCount(1, $downloads);
        $this->assertSame($this->ac->id, $downloads->first()->actor_user_id);
    }

    public function test_attachments_cannot_be_changed_after_dispatch(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm]);

        $this->actingAs($this->commissioner)->post(route('ememo.drafts.attachments.store', $memo), ['file' => UploadedFile::fake()->create('late.pdf', 10, 'application/pdf')])
            ->assertForbidden();
    }

    public function test_the_official_view_print_and_pdf_are_authorised_and_logged(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm]);

        $this->actingAs($this->hrmHead)->get(route('ememo.show', $memo))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('ememo/show')
                ->where('memo.reference', $memo->reference)
                ->where('memo.can.recall', false)
                ->where('memo.can.forward', true)
                ->where('memo.signature.statement', 'Signed electronically after re-authentication'));

        $this->actingAs($this->hrmHead)->get(route('ememo.print', $memo))
            ->assertOk()
            ->assertSee($memo->reference)
            ->assertSee('INTERNAL MEMO');
        $this->actingAs($this->hrmHead)->get(route('ememo.print', [$memo, 'format' => 'pdf']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->holder($this->position($this->leit, 'Records Officer', 70)))->get(route('ememo.print', $memo))->assertForbidden();

        $this->assertSame(2, $memo->history()->where('event', 'printed')->count());
    }

    public function test_routes_are_hidden_while_the_switch_is_off_but_menu_pages_still_answer(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm]);
        config(['ememo.enabled' => false]);

        $this->actingAs($this->commissioner)->postJson(route('ememo.drafts.store'), $this->payload($this->cLeit, [$this->cHrm]))->assertNotFound();
        $this->actingAs($this->hrmHead)->get(route('ememo.show', $memo))->assertNotFound();
        $this->actingAs($this->hrmHead)->get(route('ememo.print', $memo))->assertNotFound();

        // The existing menu entries keep their "coming soon" pages.
        $this->actingAs($this->commissioner)->get(route('ememo.create'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('ememo/coming-soon'));
        $this->actingAs($this->commissioner)->get(route('ememo.dashboard'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('ememo/coming-soon'));
    }

    public function test_the_dashboard_lists_memos_needing_action_and_drafts_live_in_their_folder(): void
    {
        $this->draftAs($this->commissioner, $this->cLeit, [$this->cHrm], ['subject' => 'A draft']);
        $sent = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm], ['subject' => 'A dispatched memo']);

        $this->actingAs($this->hrmHead)->get(route('ememo.dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('ememo/dashboard')
                ->has('needsAction', 1)
                ->where('needsAction.0.uuid', $sent->uuid)
                ->where('cards.on_track', 1)
                ->where('ememoRail.folders.3.key', 'sent'));

        $this->actingAs($this->commissioner)->get(route('ememo.folders.show', 'drafts'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ememo/folder')->has('rows', 1)->where('rows.0.subject', 'A draft'));
        $this->actingAs($this->commissioner)->get(route('ememo.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('waiting', 1)->where('waiting.0.uuid', $sent->uuid));
    }
}
