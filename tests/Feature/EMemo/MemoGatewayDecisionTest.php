<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoDecision;
use App\Models\PrincipalDelegate;
use App\Models\SecretaryOfficeAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Phase 4: gateway triage, advice, decisions (BR-07), BR-15, closing, reopening (BR-10), circulars and submissions. */
class MemoGatewayDecisionTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private User $pa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        Storage::fake(config('ememo.disk', 'local'));

        // The PA in the Office of the PS works the gateway as themselves.
        $this->pa = User::factory()->role(Role::Secretary)->create();
        SecretaryOfficeAttachment::query()->create([
            'secretary_user_id' => $this->pa->id, 'supervisor_user_id' => $this->ps->id, 'organizational_unit_id' => $this->ops->id,
            'official_job_title' => 'Personal Assistant to the PS', 'starts_at' => now()->subYear(), 'active' => true,
        ]);
    }

    private function toPs(array $overrides = []): Memo
    {
        return $this->sendAs($this->commissioner, $this->cLeit, [$this->psOffice], ['action_required' => 'for_approval', ...$overrides]);
    }

    private function placed(array $overrides = []): Memo
    {
        $memo = $this->toPs($overrides);
        $this->actingAs($this->pa)->post(route('ememo.gateway.place', $memo))->assertSessionHasNoErrors();

        return $memo->refresh();
    }

    private function events(Memo $memo): array
    {
        return $memo->history()->orderBy('sequence')->get()->map(fn ($entry) => $entry->event)->all();
    }

    public function test_the_gateway_places_a_memo_before_the_principal_on_their_behalf(): void
    {
        $memo = $this->toPs();
        $this->assertSame(MemoStatus::AtGateway, $memo->status);

        $this->actingAs($this->pa)->get(route('ememo.folders.show', 'gateway'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1)->where('rows.0.uuid', $memo->uuid));
        // The PS cannot act on it, or decide, until it is placed.
        $this->actingAs($this->ps)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved'])->assertForbidden();
        $this->actingAs($this->commissioner)->post(route('ememo.gateway.place', $memo))->assertForbidden();

        $this->actingAs($this->pa)->post(route('ememo.gateway.place', $memo), ['note' => 'Brief attached.'])
            ->assertRedirect(route('ememo.folders.show', 'gateway'));
        $memo->refresh();
        $this->assertSame(MemoStatus::ForDecision, $memo->status);
        $this->assertNotNull(MemoClock::query()->where('memo_id', $memo->id)->where('kind', MemoClockKind::Gateway->value)->value('completed_at'));
        $placed = $memo->history()->where('event', MemoEventType::PlacedBeforePrincipal->value)->firstOrFail();
        $this->assertSame($this->pa->full_name, $placed->actor_name_snapshot);
        $this->assertSame($this->ops->name, $placed->metadata['on_behalf_of']);

        $this->actingAs($this->ps)->get(route('ememo.folders.show', 'decision'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1)->where('ememoRail.folders.0.key', 'decision'));
        $this->actingAs($this->pa)->get(route('ememo.folders.show', 'gateway'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0));
    }

    public function test_advice_is_sought_and_the_brief_comes_back_through_the_thread(): void
    {
        $memo = $this->toPs();
        $this->actingAs($this->pa)->post(route('ememo.gateway.advice', $memo), ['position_id' => $this->cHrm->id, 'question' => 'Staffing implications?'])
            ->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::AtGateway, $memo->refresh()->status);
        $clock = MemoClock::query()->where('memo_id', $memo->id)->where('kind', MemoClockKind::Adviser->value)->firstOrFail();
        $this->assertSame($this->cHrm->id, $clock->position_id);

        // The adviser sees an "Advice brief" option and returns it.
        $this->actingAs($this->hrmHead)->get(route('ememo.show', $memo))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memo.thread.kinds.0.value', 'advice_brief'));
        $this->actingAs($this->hrmHead)->post(route('ememo.actions.message', $memo), ['kind' => 'advice_brief', 'body' => 'Two posts are vacant; no new staff needed.'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($clock->refresh()->completed_at);
        $this->assertSame(MemoPartyState::Done, $memo->parties()->where('role', MemoPartyRole::Adviser->value)->first()->state);
        $this->assertContains(MemoEventType::AdviceSought, $this->events($memo));
        $this->assertContains(MemoEventType::AdviceReturned, $this->events($memo));

        // A second brief is refused, and nobody else may post one.
        $this->actingAs($this->hrmHead)->post(route('ememo.actions.message', $memo), ['kind' => 'advice_brief', 'body' => 'Again.'])->assertSessionHasErrors('kind');
    }

    public function test_the_gateway_may_return_a_memo_to_the_sender(): void
    {
        $memo = $this->toPs();
        $this->actingAs($this->pa)->post(route('ememo.gateway.return', $memo), ['reason' => 'Attach the budget.'])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::Returned, $memo->refresh()->status);
        $this->actingAs($this->pa)->post(route('ememo.gateway.place', $memo))->assertForbidden();
    }

    public function test_br15_a_confidential_memo_skips_the_gateway_and_the_pa_cannot_see_it(): void
    {
        $memo = $this->toPs(['confidential' => true]);
        $this->assertSame(MemoStatus::ForDecision, $memo->status);
        $this->assertFalse(MemoClock::query()->where('memo_id', $memo->id)->where('kind', MemoClockKind::Gateway->value)->exists());
        $this->actingAs($this->pa)->get(route('ememo.show', $memo))->assertForbidden();
        $this->actingAs($this->pa)->get(route('ememo.folders.show', 'gateway'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0));
    }

    public function test_br07_only_the_office_holder_in_person_records_the_decision_and_it_locks(): void
    {
        $memo = $this->placed();

        // The gateway PA cannot decide.
        $this->actingAs($this->pa)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved'])->assertForbidden();

        // Nor can a delegate acting for the PS with every memo scope.
        $delegate = User::factory()->role(Role::Secretary)->create();
        PrincipalDelegate::query()->create([
            'principal_user_id' => $this->ps->id, 'delegate_user_id' => $delegate->id, 'active' => true, 'starts_on' => today(),
            'memo_scopes' => PrincipalDelegate::MEMO_SCOPES,
        ]);
        $this->actingAs($delegate)->post(route('acting-for.start', $this->ps))->assertRedirect();
        $this->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved'])->assertForbidden();
        $this->get(route('ememo.folders.show', 'decision'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0));
        $this->post(route('acting-for.stop'));

        // Conditions need a note.
        $this->actingAs($this->ps)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved_with_conditions'])->assertSessionHasErrors('note');

        $this->actingAs($this->ps)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved', 'note' => 'Forward to PDU.'])->assertSessionHasNoErrors();
        $decision = MemoDecision::query()->where('memo_id', $memo->id)->firstOrFail();
        $this->assertSame($this->ps->id, $decision->decided_by_user_id);
        $this->assertSame($this->psOffice->id, $decision->decided_by_position_id);
        $this->assertSame(MemoStatus::ClosedReturned, $memo->refresh()->status);

        // One decision; it cannot be recorded again or changed.
        $this->actingAs($this->ps)->post(route('ememo.actions.decision', $memo), ['outcome' => 'not_approved', 'note' => 'Changed my mind.'])->assertForbidden();
        $this->expectException(LogicException::class);
        $decision->update(['outcome' => 'not_approved']);
    }

    public function test_a_for_approval_memo_cannot_close_without_a_decision_and_closing_locks_the_thread(): void
    {
        $memo = $this->placed();
        $this->actingAs($this->ps)->post(route('ememo.actions.close', $memo))->assertSessionHasErrors('memo');
        $this->assertSame(MemoStatus::ForDecision, $memo->refresh()->status);

        // The decision itself closes the memo and sends it back to the originator.
        $this->actingAs($this->ps)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved'])->assertSessionHasNoErrors();
        $this->actingAs($this->ps)->post(route('ememo.actions.close', $memo), ['note' => 'Done.'])->assertForbidden();
        $memo->refresh();
        $this->assertSame(MemoStatus::ClosedReturned, $memo->status);
        $this->assertSame($this->psOffice->id, $memo->closed_by_position_id);
        $this->assertFalse(MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')->exists());
        $this->actingAs($this->ps)->post(route('ememo.actions.message', $memo), ['kind' => 'comment', 'body' => 'Late note.'])->assertForbidden();
        $this->actingAs($this->ps)->get(route('ememo.folders.show', 'closed'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1));
    }

    public function test_br10_the_closing_office_reopens_within_the_window_and_records_after_it(): void
    {
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit]);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo))->assertSessionHasNoErrors();

        $this->actingAs($this->hrmHead)->post(route('ememo.actions.reopen', $memo), ['reason' => 'Not mine.'])->assertForbidden();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.reopen', $memo), ['reason' => 'Further information received.'])->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertSame(MemoStatus::WithHolder, $memo->status);
        $this->assertSame(1, $memo->reopen_count);
        $this->assertTrue(MemoClock::query()->where('memo_id', $memo->id)->where('kind', MemoClockKind::Holder->value)->whereNull('completed_at')->exists());

        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo))->assertSessionHasNoErrors();
        $this->travel(91)->days();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.reopen', $memo), ['reason' => 'Too late.'])->assertForbidden();
        $records = User::factory()->role(Role::Clerk)->create();
        $this->actingAs($records)->post(route('ememo.actions.reopen', $memo), ['reason' => 'Court request.'])->assertSessionHasNoErrors();
        $this->assertSame(2, $memo->refresh()->reopen_count);
    }

    public function test_circular_acknowledgements_and_coverage(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm, $this->ito], ['type' => 'circular', 'action_required' => 'for_information']);
        $this->assertSame(MemoStatus::Acknowledging, $memo->status);
        $this->assertFalse(MemoClock::query()->where('memo_id', $memo->id)->exists(), 'An information circular has no clocks.');

        $this->actingAs($this->hrmHead)->post(route('ememo.actions.acknowledge', $memo))->assertSessionHasNoErrors();
        $this->actingAs($this->hrmHead)->post(route('ememo.actions.acknowledge', $memo))->assertForbidden();
        $this->assertNotNull($memo->parties()->where('position_id', $this->cHrm->id)->value('acknowledged_at'));

        $this->actingAs($this->commissioner)->get(route('ememo.circulars.coverage', $memo))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ememo/circular-coverage')
                ->where('coverage.addressed', 2)->where('coverage.acknowledged', 1)->where('coverage.percent', 50)
                ->where('canAcknowledge', false));
        $this->actingAs($this->hrmHead)->get(route('ememo.circulars.coverage', $memo))->assertForbidden();

        // The sending office closes a circular.
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo))->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::Closed, $memo->refresh()->status);
    }

    public function test_the_office_of_the_ps_records_the_ministers_decision_on_a_submission(): void
    {
        $minister = $this->position($this->ops, 'Hon. Minister of Education and Sports', 1);
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$minister], ['type' => 'submission', 'action_required' => 'for_approval', 'thru' => [$this->psOffice->id]]);
        $this->assertSame(MemoStatus::AtThru, $memo->status, 'PS/ES is a mandatory Thru stop');
        $this->actingAs($this->ps)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for your consideration.'])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::ForDecision, $memo->refresh()->status);

        $this->actingAs($this->commissioner)->post(route('ememo.actions.minister-decision', $memo), ['outcome' => 'approved', 'decided_by' => 'Hon. Minister'])->assertForbidden();
        $this->actingAs($this->ps)->post(route('ememo.actions.close', $memo))->assertForbidden();

        $this->actingAs($this->pa)->get(route('ememo.folders.show', 'gateway'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1));
        // Nor from a Super Admin "Login As" session on the PS office.
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin)->post(route('admin.users.impersonate', $this->pa))->assertRedirect(route('home'));
        $this->post(route('ememo.actions.minister-decision', $memo), ['outcome' => 'approved', 'decided_by' => 'Hon. Minister'])->assertSessionHasErrors('signature');
        $this->assertDatabaseCount('memo_decisions', 0);
        $this->post(route('impersonation.stop'));
        $this->flushSession();

        $this->actingAs($this->pa)->post(route('ememo.actions.minister-decision', $memo), [
            'outcome' => 'approved', 'decided_by' => 'Hon. Minister of Education and Sports', 'note' => 'Approved as submitted.',
        ])->assertSessionHasNoErrors();
        $decision = MemoDecision::query()->where('memo_id', $memo->id)->firstOrFail();
        $this->assertSame('minister', $decision->decision_for);
        $this->assertNull($decision->decided_by_user_id);
        $this->assertSame($this->pa->id, $decision->recorded_by_user_id);

        $this->actingAs($this->ps)->post(route('ememo.actions.minister-decision', $memo), ['outcome' => 'deferred', 'decided_by' => 'x', 'note' => 'x'])->assertForbidden();
        $this->actingAs($this->ps)->post(route('ememo.actions.close', $memo))->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::ClosedReturned, $memo->refresh()->status);
    }

    public function test_a_pa_without_an_office_does_not_originate_memos_for_the_ps(): void
    {
        // FROM is always the person writing; a PA writes for the PS only in a delegate session.
        $this->actingAs($this->pa)->get(route('ememo.create'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('options.from', [])
                ->where('author.name', $this->pa->full_name)->where('author.position', 'Personal Assistant to the PS')->where('author.office', $this->ops->name));
        $this->actingAs($this->pa)->postJson(route('ememo.drafts.store'), $this->payload($this->psOffice, [$this->cLeit]))
            ->assertJsonValidationErrors('from_position_id');
    }

    public function test_the_memo_page_offers_the_right_actions(): void
    {
        $memo = $this->toPs();
        $this->actingAs($this->pa)->get(route('ememo.show', $memo))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memo.can.gateway', true)->where('memo.can.decide', false)->where('memo.gateway.unit', $this->ops->name));
        $this->actingAs($this->pa)->post(route('ememo.gateway.place', $memo));
        $this->actingAs($this->ps)->get(route('ememo.show', $memo))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memo.can.decide', true)->where('memo.can.close', true)
                ->where('memo.close_blockers.0', 'This memo is For approval. Record a decision before closing it.'));
        $this->assertSame(MemoMessageKind::AdviceBrief->value, 'advice_brief');
    }
}
