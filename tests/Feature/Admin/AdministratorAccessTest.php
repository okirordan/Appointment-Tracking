<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\Role as PermissionRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\EMemo\Concerns\BuildsEMemoFixtures;
use Tests\TestCase;

/** Administrator access belongs to the person: a position never takes it away, and only Super Admins change it. */
class AdministratorAccessTest extends TestCase
{
    use BuildsEMemoFixtures;
    use RefreshDatabase;

    private OrganizationalUnit $leit;

    private OrganizationalUnit $hrm;

    private Position $programmer;

    private Position $personnel;

    private User $super;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->bootEMemo();
        $this->leit = $this->unit('Division of IT Services', 'T-LEIT', department: $this->department('LEIT', 'Libraries, E-Learning and IT'), type: 'division');
        $this->hrm = $this->unit('Division of Personnel', 'T-HRM', department: $this->department('HRM', 'Human Resource Management'), type: 'division');
        $this->programmer = $this->position($this->leit, 'IT Officer – Computer Programming', 60);
        $this->personnel = $this->position($this->hrm, 'Personnel Officer', 60);
        $this->super = User::factory()->role(Role::Sysadmin)->create(['username' => 'super']);
        $this->super->assignRole('super_admin');
        $this->admin = User::factory()->role(Role::Sysadmin)->create(['username' => 'plain-admin']);
    }

    private function roleId(Role $role): int
    {
        return (int) PermissionRole::query()->where('name', $role->value)->value('id');
    }

    private function save(User $by, User $user, Role $role, ?Position $position = null, ?OrganizationalUnit $unit = null)
    {
        return $this->actingAs($by->fresh())->withSession(['work_mode' => 'administration'])->from(route('admin.users.show', $user))
            ->put(route('admin.users.update', $user), [
                'full_name' => $user->full_name, 'title' => $user->title, 'role_id' => $this->roleId($role),
                'organizational_unit_id' => $position?->organizational_unit_id ?? $unit?->id, 'position_id' => $position?->id,
            ]);
    }

    public function test_a_super_admin_who_takes_a_position_keeps_all_their_access(): void
    {
        $this->save($this->super, $this->super, Role::Sysadmin, $this->programmer)->assertSessionHasNoErrors()->assertRedirect();

        $this->super->refresh();
        $this->assertSame(Role::Sysadmin, $this->super->role);
        $this->assertTrue($this->super->isSuperAdmin());
        $this->assertSame('IT Officer – Computer Programming', $this->super->title);
        $this->assertSame($this->programmer->id, $this->super->currentPositionAssignment()->value('position_id'));
        $this->actingAs($this->super)->get(route('admin.users.show', $this->super))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('userRecord.role_label', 'Super Admin')->where('userRecord.role_id', $this->roleId(Role::Sysadmin)));

        // What the old form sent: the position's own role. It can no longer strip the access.
        $this->save($this->super, $this->super, Role::Officer, $this->programmer)->assertSessionHasErrors('role_id');
        $this->assertTrue($this->super->fresh()->isSuperAdmin());
    }

    public function test_a_super_admin_makes_leit_staff_administrators_and_can_undo_it(): void
    {
        $officer = User::factory()->create(['organizational_unit_id' => $this->leit->id]);
        $this->save($this->super, $officer, Role::Officer, $this->programmer)->assertSessionHasNoErrors();
        $this->actingAs($officer->fresh())->get(route('admin.users.index'))->assertForbidden();

        $this->save($this->super, $officer, Role::Sysadmin, $this->programmer)->assertSessionHasNoErrors()->assertRedirect();
        $officer->refresh();
        $this->assertSame(Role::Sysadmin, $officer->role);
        $this->assertSame('sysadmin', $officer->roleName());
        $this->assertFalse($officer->isSuperAdmin());
        $this->assertSame($this->programmer->id, $officer->currentPositionAssignment()->value('position_id'));
        $this->actingAs($officer)->withSession(['work_mode' => 'administration'])->get(route('admin.users.index'))->assertOk();

        $this->save($this->super, $officer, Role::Officer, $this->programmer)->assertSessionHasNoErrors();
        $this->assertSame(Role::Officer, $officer->fresh()->role);
        $this->assertSame('officer', $officer->fresh()->roleName());
    }

    public function test_administrator_access_is_for_leit_staff_only(): void
    {
        $outsider = User::factory()->create(['organizational_unit_id' => $this->hrm->id]);
        $this->save($this->super, $outsider, Role::Sysadmin, $this->personnel)->assertSessionHasErrors('role_id');
        $this->save($this->super, $outsider, Role::Sysadmin, unit: $this->hrm)->assertSessionHasErrors('role_id');
        $this->save($this->super, $outsider, Role::Sysadmin)->assertSessionHasErrors('role_id');
        $this->assertSame(Role::Officer, $outsider->fresh()->role);
    }

    public function test_an_ordinary_administrator_cannot_give_or_remove_administrator_access(): void
    {
        $officer = User::factory()->create(['organizational_unit_id' => $this->leit->id]);
        $other = User::factory()->role(Role::Sysadmin)->create();
        $this->save($this->admin, $officer, Role::Sysadmin, $this->programmer)->assertSessionHasErrors('role_id');
        $this->save($this->admin, $other, Role::Officer, $this->programmer)->assertSessionHasErrors('role_id');
        $this->actingAs($this->admin)->post(route('admin.users.store'), [
            'full_name' => 'New Admin', 'username' => 'new.admin', 'role_id' => $this->roleId(Role::Sysadmin), 'organizational_unit_id' => $this->leit->id,
        ])->assertSessionHasErrors('role_id');
        $this->assertFalse(User::query()->where('username', 'new.admin')->exists());

        // Placing an administrator is ordinary work, and leaves their access alone.
        $this->save($this->admin, $other, Role::Sysadmin, $this->programmer)->assertSessionHasNoErrors();
        $this->assertSame(Role::Sysadmin, $other->fresh()->role);
        $this->actingAs($this->admin)->get(route('admin.users.show', $officer))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canManageAdministrators', false)
                ->where('roleOptions', fn ($roles) => collect($roles)->pluck('name')->intersect(['sysadmin', 'super_admin'])->isEmpty()));
    }

    public function test_a_new_leit_administrator_can_be_created_with_a_position(): void
    {
        $this->actingAs($this->super)->withSession(['work_mode' => 'administration'])->post(route('admin.users.store'), [
            'full_name' => 'New Admin', 'username' => 'new.admin', 'role_id' => $this->roleId(Role::Sysadmin),
            'organizational_unit_id' => $this->leit->id, 'position_id' => $this->programmer->id,
        ])->assertSessionHasNoErrors();
        $user = User::query()->where('username', 'new.admin')->firstOrFail();
        $this->assertSame(Role::Sysadmin, $user->role);
        $this->assertSame('IT Officer – Computer Programming', $user->title);
    }

    public function test_a_secretary_attachment_cannot_strip_administrator_access(): void
    {
        $officer = User::factory()->create();
        $this->actingAs($this->super)->withSession(['work_mode' => 'administration'])->post(route('admin.hierarchy.secretary-attachments.store'), [
            'secretary_user_id' => $this->admin->id, 'supervisor_user_id' => $officer->id, 'organizational_unit_id' => $this->leit->id,
            'official_job_title' => 'Secretary', 'starts_at' => now()->subMinute()->toDateTimeString(), 'reason' => 'Test',
        ])->assertSessionHasErrors('secretary_user_id');
        $this->assertSame(Role::Sysadmin, $this->admin->fresh()->role);
    }

    public function test_the_server_command_restores_an_administrator_who_lost_their_role(): void
    {
        // As the old position form left the account: an officer still carrying the Super Admin tag.
        $this->holder($this->programmer, $this->super);
        $this->super->forceFill(['role' => Role::Officer->value])->save();
        $this->super->syncRoles(['officer']);
        $this->assertFalse($this->super->fresh()->isSuperAdmin());

        $this->artisan('ats:super-admin', ['username' => 'super'])->assertSuccessful();
        $restored = $this->super->fresh();
        $this->assertTrue($restored->isSuperAdmin());
        $this->assertSame('sysadmin', $restored->roleName());
        $this->assertSame($this->programmer->id, $restored->currentPositionAssignment()->value('position_id'));
        $this->assertTrue(AuditLog::query()->where('action', 'like', 'Granted Super Admin%')->exists());

        $this->artisan('ats:super-admin', ['username' => 'super', '--revoke' => true])->assertSuccessful();
        $this->assertFalse($this->super->fresh()->isSuperAdmin());
        $this->assertSame(Role::Sysadmin, $this->super->fresh()->role);
    }

    public function test_the_server_command_creates_a_general_super_admin_whose_password_nobody_knows(): void
    {
        $this->artisan('ats:super-admin', ['username' => 'superadmin'])->assertFailed();
        $this->artisan('ats:super-admin', ['username' => 'superadmin', '--create' => true])->assertSuccessful();
        $general = User::query()->where('username', 'superadmin')->firstOrFail();
        $this->assertTrue($general->isSuperAdmin());
        $this->assertTrue($general->force_password_change);

        // A Super Admin issues the first password; an ordinary administrator cannot.
        $this->actingAs($this->admin)->withSession(['work_mode' => 'administration'])->post(route('admin.users.reset-password', $general))->assertForbidden();
        $this->actingAs($this->super)->withSession(['work_mode' => 'administration'])->post(route('admin.users.reset-password', $general))->assertRedirect();
        $this->assertTrue(Hash::check(session('temp_credential')['password'], $general->fresh()->password));
    }
}
