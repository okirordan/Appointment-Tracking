<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HomeRegistryShortcutsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function assertShortcuts(User $user, bool $shown, bool $logIncoming, string $who): void
    {
        $this->actingAs($user)->get('/home')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('basicFeatures.registryShortcuts', $shown, "{$who}: shortcuts")
                ->where('basicFeatures.logIncoming', $logIncoming, "{$who}: log incoming"));
    }

    public function test_registry_clerks_get_all_three_buttons(): void
    {
        $this->assertShortcuts(User::factory()->role(Role::Clerk)->create(), true, true, 'clerk');
    }

    public function test_secretaries_get_the_register_buttons_and_log_incoming_only_when_allowed_to_record_mail(): void
    {
        $this->assertShortcuts(User::factory()->role(Role::Secretary)->create(), true, false, 'secretary');

        $recording = User::factory()->role(Role::Secretary)->create();
        $recording->givePermissionTo('mail.manage');
        $this->assertShortcuts($recording, true, true, 'secretary with mail.manage');
    }

    public function test_data_entry_staff_are_recognised_by_permission_to_record_mail(): void
    {
        $dataEntry = User::factory()->role(Role::Officer)->create();
        $dataEntry->givePermissionTo(['mail.view', 'mail.manage']);

        $this->assertShortcuts($dataEntry, true, true, 'data entry officer');
    }

    public function test_other_roles_do_not_get_the_buttons(): void
    {
        $this->assertShortcuts(User::factory()->role(Role::Ps)->create(), false, false, 'ps');
        $this->assertShortcuts(User::factory()->role(Role::Commissioner)->create(), false, false, 'commissioner');
        $this->assertShortcuts(User::factory()->role(Role::Officer)->create(), false, false, 'officer');
        $this->assertShortcuts(User::factory()->role(Role::Sysadmin)->create(), false, false, 'sysadmin');
    }
}
