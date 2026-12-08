<?php

namespace Tests\Feature;

use App\Enums\AssignmentLevel;
use App\Enums\Role;
use App\Models\MailRecord;
use App\Models\Notification;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * One sign-in, one experience: access follows roles and policies, while the
 * "current interface" only decides navigation for users who hold several.
 */
class MultiRoleInterfaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_admin_officer_opens_a_received_assignment_from_the_admin_interface(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $ps = User::factory()->role(Role::Ps)->create();
        $task = Task::factory()->level(AssignmentLevel::Ps)->create([
            'assigned_by_user_id' => $ps->id,
            'assigned_to_user_id' => $admin->id,
            'current_assignee_user_id' => $admin->id,
        ]);
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $ps->id, 'task_id' => $task->id]);
        Notification::create([
            'user_id' => $admin->id,
            'type' => 'assignment',
            'message' => 'You have a new assignment',
            'related_task_id' => $task->id,
        ]);

        // Working in the System Admin Dashboard: both interfaces are offered,
        // the admin one is current, and the assignment notification shows.
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.work_mode', 'administration')
                ->where('auth.user.can_switch_work_mode', true)
                ->has('auth.user.interfaces', 2)
                ->where('auth.user.interfaces.0.label', 'Officer Workspace')
                ->where('auth.user.interfaces.0.current', false)
                ->where('auth.user.interfaces.1.label', 'System Admin Dashboard')
                ->where('auth.user.interfaces.1.current', true)
                ->where('notifications.unread_count', 1)
                ->where('notifications.items.0.task_id', $task->id));

        // The deep link opens directly, with no mode message, and the user
        // lands in the Officer Workspace navigation.
        $this->actingAs($admin)->withSession(['work_mode' => 'administration'])
            ->get(route('tasks.show', $task))
            ->assertOk()
            ->assertDontSee('Switch to Officer Mode')
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.work_mode', 'officer')
                ->where('nav', fn ($nav) => collect($nav)->pluck('key')->contains('tasks')));
        $this->assertSame('officer', $admin->refresh()->last_interface);

        $this->actingAs($admin)->withSession(['work_mode' => 'administration'])
            ->get(route('mail.show', $mail))->assertOk();

        // Admin pages stay reachable from the Officer Workspace without a toggle.
        $this->actingAs($admin)->withSession(['work_mode' => 'officer'])
            ->get(route('admin.users.index'))->assertOk();
        $this->assertSame('administration', $admin->refresh()->last_interface);

        // Switching is one request, keeps the session, and is remembered.
        $this->actingAs($admin)->post(route('work-mode.update'), ['mode' => 'officer'])
            ->assertRedirect(route('officer.dashboard'));
        $this->assertSame('officer', $admin->refresh()->last_interface);
    }

    public function test_admin_officer_still_cannot_open_someone_elses_assignment(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $ps = User::factory()->role(Role::Ps)->create();
        $officer = User::factory()->role(Role::Officer)->create();
        $task = Task::factory()->level(AssignmentLevel::Ps)->create([
            'assigned_by_user_id' => $ps->id,
            'assigned_to_user_id' => $officer->id,
        ]);

        $this->actingAs($admin)->withSession(['work_mode' => 'officer'])
            ->get(route('tasks.show', $task))->assertForbidden();
    }

    public function test_sign_in_returns_admin_officer_to_their_last_interface(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->post('/login', ['username' => $admin->username, 'password' => 'Password@123'])
            ->assertRedirect(route('officer.dashboard', absolute: false));
        $this->post('/logout');

        $admin->forceFill(['last_interface' => 'administration'])->save();
        $this->post('/login', ['username' => $admin->username, 'password' => 'Password@123'])
            ->assertRedirect(route('admin.dashboard', absolute: false));
        $this->assertSame('administration', session('work_mode'));
        $this->post('/logout');

        // A deep link (e.g. from an email) wins over the remembered interface.
        $task = Task::factory()->create(['assigned_to_user_id' => $admin->id]);
        $this->get(route('tasks.show', $task))->assertRedirect('/login');
        $this->post('/login', ['username' => $admin->username, 'password' => 'Password@123'])
            ->assertRedirect(route('tasks.show', $task));
    }

    public function test_officer_only_user_sees_no_switcher_and_keeps_their_navigation(): void
    {
        $officer = User::factory()->role(Role::Officer)->create();
        $ps = User::factory()->role(Role::Ps)->create();
        $task = Task::factory()->level(AssignmentLevel::Ps)->create([
            'assigned_by_user_id' => $ps->id,
            'assigned_to_user_id' => $officer->id,
        ]);

        $this->actingAs($officer)->get(route('tasks.show', $task))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.can_switch_work_mode', false)
                ->has('auth.user.interfaces', 0)
                ->where('nav', fn ($nav) => collect($nav)->pluck('key')->values()->all() === ['search', 'officer', 'tasks', 'reports', 'correspondence']));
        $this->assertNull($officer->refresh()->last_interface);

        $this->post('/logout');
        $this->post('/login', ['username' => $officer->username, 'password' => 'Password@123'])
            ->assertRedirect(route('home', absolute: false));

        $this->actingAs($officer)->post(route('work-mode.update'), ['mode' => 'administration'])->assertForbidden();
    }

    public function test_admin_only_user_is_denied_officer_pages(): void
    {
        // Admin access granted by permission to a non-officer role.
        $ps = User::factory()->role(Role::Ps)->create();
        $ps->givePermissionTo('admin.access');

        $this->actingAs($ps)->get(route('admin.dashboard'))->assertOk();
        $this->actingAs($ps)->get(route('officer.dashboard'))->assertForbidden();
        $this->actingAs($ps)->post(route('work-mode.update'), ['mode' => 'officer'])->assertForbidden();
    }

    public function test_non_admin_users_are_denied_admin_routes(): void
    {
        foreach ([Role::Officer, Role::Ps, Role::Clerk, Role::Commissioner] as $role) {
            $user = User::factory()->role($role)->create();

            $this->actingAs($user)->get(route('admin.dashboard'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.users.index'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.users.store'), [])->assertForbidden();
            $this->actingAs($user)->withSession(['work_mode' => 'administration'])
                ->get(route('admin.settings.index'))->assertForbidden();
        }
    }
}
