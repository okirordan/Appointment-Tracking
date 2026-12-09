<?php

namespace Tests\Feature\EMemo;

use App\Contracts\EMemo\ActingAppointmentFeed;
use App\Enums\EMemo\MemoEventType;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\EMemo\Memo;
use App\Models\PrincipalDelegate;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\ActingAppointmentService;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoFolders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Phase 5: acting appointments, the Acting for folder, delegation scopes, coverage gaps and the ISACS seam (E7). */
class MemoActingTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offices();
    }

    private function appoint(User $by, array $overrides = [])
    {
        return $this->actingAs($by)->post(route('ememo.acting.store'), [
            'position_id' => $this->acIct->id,
            'user_id' => $this->pitoUser->id,
            'starts_on' => '2026-12-09',
            'ends_on' => '2026-12-18',
            'reason' => 'Annual leave',
            ...$overrides,
        ]);
    }

    public function test_the_supervisor_appoints_an_acting_officer_whose_actions_say_acting(): void
    {
        // The PITO is not the AC/ICT's supervisor and may not appoint.
        $this->appoint($this->pitoUser)->assertForbidden();

        $this->appoint($this->commissioner)->assertSessionHasNoErrors();
        $appointment = UserPosition::query()->where('is_acting', true)->firstOrFail();
        $this->assertSame($this->pitoUser->id, $appointment->user_id);
        $this->assertFalse($appointment->is_primary, 'An acting appointment never replaces the officer’s own post.');
        $this->assertSame($this->ac->id, $appointment->acting_for_user_id);
        $this->assertSame($this->commissioner->id, $appointment->appointed_by_user_id);
        $this->assertSame('Annual leave', $appointment->acting_reason);
        $this->assertTrue(UserPosition::query()->where('user_id', $this->pitoUser->id)->where('position_id', $this->pito->id)->current()->exists());
        $this->assertTrue(AuditLog::query()->where('category', 'ememo')->where('action', 'like', 'Appointed % acting %')->exists());

        // An overlapping appointment to the same office is refused.
        $this->appoint($this->commissioner, ['user_id' => $this->itoUser->id])->assertSessionHasErrors('starts_on');

        // Acting, the PITO sends from the AC/ICT's office and the history says so.
        $memo = $this->sendAs($this->pitoUser, $this->acIct, [$this->cHrm]);
        $entry = $memo->history()->where('event', MemoEventType::Dispatched->value)->firstOrFail();
        $this->assertStringContainsString('acting', (string) $entry->acting_label);
        $this->assertStringContainsString($this->pitoUser->full_name, (string) $entry->acting_label);
    }

    public function test_an_ended_acting_appointment_carries_no_authority(): void
    {
        $this->appoint($this->commissioner)->assertSessionHasNoErrors();
        $appointment = UserPosition::query()->where('is_acting', true)->firstOrFail();
        $this->assertContains($this->acIct->id, app(MemoActorResolver::class)->for($this->pitoUser)->actingPositionIds);

        // SEC-05: past the end date the office is gone.
        $this->travelTo(now()->setDate(2026, 12, 19));
        app(MemoActorResolver::class)->flush();
        $this->assertNotContains($this->acIct->id, app(MemoActorResolver::class)->for($this->pitoUser)->positionIds());

        // Ending early takes effect at once.
        $this->travelTo(now()->setDate(2026, 12, 10));
        app(MemoActorResolver::class)->flush();
        $this->actingAs($this->pitoUser)->post(route('ememo.acting.end', $appointment))->assertForbidden();
        $this->actingAs($this->commissioner)->post(route('ememo.acting.end', $appointment))->assertSessionHasNoErrors();
        app(MemoActorResolver::class)->flush();
        $this->assertNotContains($this->acIct->id, app(MemoActorResolver::class)->for($this->pitoUser)->positionIds());
    }

    public function test_the_acting_for_folder_holds_the_acting_offices_memos_and_the_rail_shows_it(): void
    {
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct]);
        $folders = app(MemoFolders::class);
        $this->assertSame([], array_values(array_filter($folders->rail(app(MemoActorResolver::class)->for($this->pitoUser)), fn ($f) => $f['key'] === 'acting')));

        $this->appoint($this->commissioner)->assertSessionHasNoErrors();
        $actor = app(MemoActorResolver::class)->for($this->pitoUser);
        $this->assertSame([$memo->id], $folders->query('acting', $actor)->pluck('memos.id')->all());
        $this->assertNotEmpty(array_filter($folders->rail($actor), fn ($f) => $f['key'] === 'acting'));

        $this->actingAs($this->pitoUser)->get(route('ememo.acting.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ememo/acting')
                ->where('myActing.0.until', '18 Dec')
                ->where('appointments.0.state', 'live')
                ->has('appointments', 1));
    }

    public function test_coverage_gaps_list_offices_with_open_memos_and_no_holder(): void
    {
        $vacant = $this->position($this->leit, 'Senior IT Officer', 50, supervisor: $this->acIct);
        $this->sendAs($this->hrmHead, $this->cHrm, [$vacant]);

        $this->actingAs($this->ac)->get(route('ememo.acting.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('gaps.0.position_id', $vacant->id)
                ->where('gaps.0.open', 1)
                ->where('offices', fn ($offices) => collect($offices)->pluck('value')->contains($vacant->id)));
        // Someone who does not supervise it does not see it.
        $this->actingAs($this->hrmHead)->get(route('ememo.acting.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('gaps', []));

        $this->actingAs($this->ac)->post(route('ememo.acting.store'), [
            'position_id' => $vacant->id, 'user_id' => $this->itoUser->id, 'starts_on' => '2026-12-09', 'ends_on' => '2026-12-31', 'reason' => 'Vacant post',
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->ac)->get(route('ememo.acting.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('gaps', []));
    }

    public function test_the_principal_sets_delegation_scopes_and_confidential_stays_off_by_default(): void
    {
        $pa = User::factory()->role(Role::Secretary)->create();
        $delegation = PrincipalDelegate::query()->create(['principal_user_id' => $this->commissioner->id, 'delegate_user_id' => $pa->id, 'active' => true, 'starts_on' => today()]);

        $this->actingAs($this->hrmHead)->put(route('ememo.delegations.scopes', $delegation), ['scopes' => ['view']])->assertForbidden();
        $this->actingAs($pa)->put(route('ememo.delegations.scopes', $delegation), ['scopes' => ['view']])->assertForbidden();

        // Draft without view gets view added; confidential is not added.
        $this->actingAs($this->commissioner)->put(route('ememo.delegations.scopes', $delegation), ['scopes' => ['draft']])->assertSessionHasNoErrors();
        $this->assertSame(['view', 'draft'], $delegation->fresh()->memo_scopes);
        $this->assertTrue(AuditLog::query()->where('category', 'delegation')->where('action', 'like', 'Changed e-Memo scopes%')->exists());

        $this->actingAs($this->commissioner)->get(route('ememo.acting.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('delegations.0.scopes', ['view', 'draft']));

        $this->actingAs($this->commissioner)->put(route('ememo.delegations.scopes', $delegation), ['scopes' => []])->assertSessionHasNoErrors();
        $this->assertNull($delegation->fresh()->memo_scopes);
    }

    public function test_isacs_appointments_are_created_and_updated_by_reference(): void
    {
        $row = ['external_reference' => 'ISACS-77', 'position_id' => $this->acIct->id, 'user_id' => $this->pitoUser->id, 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-12', 'reason' => 'Training'];
        $service = app(ActingAppointmentService::class);

        $this->assertSame(1, $service->importFromIsacs([$row, ['external_reference' => 'X', 'position_id' => 999999, 'user_id' => 1]]));
        $appointment = UserPosition::query()->where('external_reference', 'ISACS-77')->firstOrFail();
        $this->assertSame('isacs', $appointment->source);
        $this->assertNull($appointment->appointed_by_user_id);

        $this->assertSame(1, $service->importFromIsacs([[...$row, 'ends_on' => '2026-12-15']]));
        $this->assertSame(1, UserPosition::query()->where('external_reference', 'ISACS-77')->count());
        $this->assertSame('2026-12-15', $appointment->fresh()->ends_at->timezone(config('ememo.timezone'))->toDateString());

        // The command reads the bound feed; with none configured it applies nothing.
        $this->app->instance(ActingAppointmentFeed::class, new class implements ActingAppointmentFeed
        {
            public function appointments(): iterable
            {
                return [];
            }
        });
        $this->artisan('ememo:sync-acting')->assertSuccessful();
    }

    public function test_the_circulars_page_lists_circulars_with_coverage(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm, $this->ito], ['type' => 'circular', 'action_required' => 'for_information']);
        $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm]);

        $this->actingAs($this->hrmHead)->get(route('ememo.circulars.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ememo/circulars')
                ->has('rows', 1)
                ->where('rows.0.uuid', $memo->uuid)
                ->where('rows.0.addressed', 2)
                ->where('rows.0.mine_pending', true)
                ->where('rows.0.coverage_url', null));

        $this->actingAs($this->commissioner)->get(route('ememo.circulars.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.0.mine_pending', false)
                ->where('rows.0.coverage_url', route('ememo.circulars.coverage', $memo)));
        $this->assertTrue(Memo::query()->whereKey($memo->id)->exists());
    }
}
