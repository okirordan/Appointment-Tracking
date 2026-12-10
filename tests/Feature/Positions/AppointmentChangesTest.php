<?php

namespace Tests\Feature\Positions;

use App\Enums\Role;
use App\Models\User;
use App\Models\UserPosition;
use App\Models\UserPositionChange;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoOfficeDirectory;
use App\Services\PositionDirectory;
use App\Services\UserPositionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Appointments, transfers and departures keep the account, the post and the history in step. */
class AppointmentChangesTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private UserPositionService $service;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        $this->service = app(UserPositionService::class);
        $this->admin = User::factory()->role(Role::Sysadmin)->create();
        $this->itoUser->forceFill(['title' => 'IT Officer', 'organizational_unit_id' => $this->leit->id])->save();
    }

    public function test_a_transfer_with_a_later_date_waits_for_its_day(): void
    {
        $this->service->change($this->itoUser, $this->cHrm, $this->admin, ['effective_date' => now()->addDays(5)->toDateString(), 'reason' => 'Promotion']);

        $this->itoUser->refresh();
        $this->assertSame('IT Officer', $this->itoUser->title);
        $this->assertSame(Role::Officer, $this->itoUser->role);
        $this->assertSame([$this->ito->id], $this->heldBy($this->itoUser));
        $this->assertSame($this->ito->id, $this->itoUser->currentPositionAssignment()->first()?->position_id);
        $this->assertSame($this->ito->id, User::query()->with('currentPositionAssignment')->find($this->itoUser->id)->currentPositionAssignment?->position_id);

        $this->artisan('ats:apply-appointments')->assertSuccessful();
        $this->assertSame('IT Officer', $this->itoUser->refresh()->title);

        $this->travelTo(now()->addDays(5)->startOfDay()->addMinute());
        $this->artisan('ats:apply-appointments')->assertSuccessful();
        $this->itoUser->refresh();
        $this->assertSame('Commissioner – HRM', $this->itoUser->title);
        $this->assertSame(Role::Commissioner, $this->itoUser->role);
        $this->assertSame($this->cHrm->organizational_unit_id, $this->itoUser->organizational_unit_id);
        $this->assertSame([$this->cHrm->id], $this->heldBy($this->itoUser));
        $this->assertSame(1, UserPositionChange::query()->where('user_id', $this->itoUser->id)->count());
    }

    public function test_cancelling_a_planned_transfer_leaves_the_officer_in_post(): void
    {
        $planned = $this->service->change($this->itoUser, $this->pito, $this->admin, ['effective_date' => now()->addDays(5)->toDateString()]);
        $this->service->cancelPlanned($planned, $this->admin, 'Deferred');

        $this->travelTo(now()->addDays(10));
        $this->artisan('ats:apply-appointments');
        $this->assertSame([$this->ito->id], $this->heldBy($this->itoUser));
        $this->assertNull(UserPosition::query()->where('user_id', $this->itoUser->id)->where('position_id', $this->ito->id)->value('ends_at'));
    }

    public function test_an_immediate_move_replaces_a_planned_one(): void
    {
        $this->service->change($this->itoUser, $this->cHrm, $this->admin, ['effective_date' => now()->addDays(5)->toDateString()]);
        $this->service->change($this->itoUser, $this->pito, $this->admin);

        $this->assertSame([$this->pito->id], $this->heldBy($this->itoUser));
        $this->travelTo(now()->addDays(10));
        $this->artisan('ats:apply-appointments');
        $this->assertSame([$this->pito->id], $this->heldBy($this->itoUser));
        $this->assertSame('Principal IT Officer', $this->itoUser->refresh()->title);
    }

    public function test_an_officer_can_return_to_a_post_on_the_same_day(): void
    {
        $this->service->change($this->itoUser, $this->pito, $this->admin, ['effective_date' => now()->toDateString()]);
        $this->service->change($this->itoUser, $this->ito, $this->admin, ['effective_date' => now()->toDateString()]);
        $this->service->change($this->itoUser, $this->pito, $this->admin, ['effective_date' => now()->toDateString()]);

        $this->assertSame([$this->pito->id], $this->heldBy($this->itoUser));
        $this->assertSame(2, UserPosition::query()->where('user_id', $this->itoUser->id)->where('position_id', $this->pito->id)->count());
    }

    public function test_ending_an_appointment_leaves_the_post_vacant_and_is_recorded(): void
    {
        $appointment = $this->itoUser->currentPositionAssignment()->firstOrFail();
        $this->service->end($appointment, $this->admin, null, 'Retired');

        $this->assertCount(0, app(PositionDirectory::class)->holders($this->ito));
        $change = UserPositionChange::query()->where('user_id', $this->itoUser->id)->sole();
        $this->assertSame([$this->ito->id, null, 'Retired'], [$change->previous_position_id, $change->new_position_id, $change->reason]);
    }

    public function test_an_end_date_after_a_planned_move_is_refused(): void
    {
        $appointment = $this->itoUser->currentPositionAssignment()->firstOrFail();
        $this->service->change($this->itoUser, $this->pito, $this->admin, ['effective_date' => now()->addDays(5)->toDateString()]);

        $this->expectException(ValidationException::class);
        $this->service->end($appointment->refresh(), $this->admin, now()->addDays(6));
    }

    public function test_deactivating_an_account_frees_every_post_it_holds(): void
    {
        $this->holder($this->pito, $this->itoUser, acting: true, to: now()->addMonth());
        $this->actingAs($this->admin)->post(route('admin.users.toggle-active', $this->itoUser))
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $message) => str_contains($message, 'Now vacant: IT Officer'));

        $this->assertSame(0, UserPosition::query()->current()->where('user_id', $this->itoUser->id)->count());
        $this->assertSame('Account deactivated', UserPositionChange::query()->where('user_id', $this->itoUser->id)->sole()->reason);

        // Switching the account on again does not take the post back from whoever has it by then.
        $this->actingAs($this->admin)->post(route('admin.users.toggle-active', $this->itoUser));
        $this->assertSame([], $this->heldBy($this->itoUser));
    }

    public function test_deleting_an_account_frees_its_post(): void
    {
        $this->actingAs($this->admin)->delete(route('admin.users.destroy', $this->itoUser), ['reason' => 'Left the ministry'])->assertSessionHasNoErrors();

        $this->assertSoftDeleted($this->itoUser);
        $this->assertSame(0, UserPosition::query()->current()->where('user_id', $this->itoUser->id)->count());
    }

    public function test_a_new_account_starts_its_position_history(): void
    {
        $this->actingAs($this->admin)->post(route('admin.users.store'), [
            'full_name' => 'New Officer', 'username' => 'nofficer', 'role_id' => $this->ito->role_id,
            'organizational_unit_id' => $this->leit->id, 'position_id' => $this->ito->id,
        ])->assertSessionHasNoErrors();

        $user = User::query()->where('username', 'nofficer')->firstOrFail();
        $this->assertSame('IT Officer', $user->title);
        $change = UserPositionChange::query()->where('user_id', $user->id)->sole();
        $this->assertSame([$this->ito->id, 'Account created'], [$change->new_position_id, $change->reason]);
    }

    public function test_an_officer_is_described_by_their_post(): void
    {
        $this->pito->update(['abbreviation' => 'PITO', 'official_title' => 'Principal Information Technology Officer']);
        $directory = app(PositionDirectory::class);

        $own = $directory->snapshot($this->pitoUser->refresh());
        $this->assertSame(['Principal Information Technology Officer', 'PITO'], [$own['title'], $own['abbreviation']]);

        $acting = $directory->snapshot($this->itoUser, $this->pito);
        $this->assertSame(['Ag. Principal Information Technology Officer', 'Ag. PITO'], [$acting['title'], $acting['abbreviation']]);
        $this->assertSame('PITO', app(MemoOfficeDirectory::class)->label($this->pito));
    }

    /** @return list<int> */
    private function heldBy(User $user): array
    {
        app(MemoActorResolver::class)->flush();

        return app(MemoActorResolver::class)->for($user->fresh())->positionIds();
    }
}
