<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\MailRecord;
use App\Models\User;
use App\Services\Mail\CorrespondenceForwardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NovemberSystemImprovementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_forwarding_annotation_from_a_secretary_is_shown_to_the_ps_in_basic_mode(): void
    {
        $secretary = User::factory()->role(Role::Secretary)->create(['full_name' => 'Minister Office Secretary']);
        $ps = User::factory()->role(Role::Ps)->create();
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $secretary->id]);

        app(CorrespondenceForwardingService::class)->forward($secretary, $mail, [
            'action_required' => false,
            'target_type' => 'individual',
            'assigned_to_user_ids' => [$ps->id],
            'instructions' => 'PS: please advise on this request.',
        ]);

        $detail = $this->actingAs($ps)
            ->get(route('mail.show', [$mail, 'mode' => 'basic']))
            ->assertOk()
            ->inertiaProps('selectedMail');

        $annotation = collect($detail['basic_correspondences'])->firstWhere('text', 'PS: please advise on this request.');
        $this->assertNotNull($annotation, 'The forwarding annotation must be visible in Basic Mode.');
        $this->assertNotNull($annotation['destination_office']);
    }

    public function test_print_record_binds_its_print_button_without_an_inline_handler(): void
    {
        $ps = User::factory()->role(Role::Ps)->create();
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $ps->id]);

        $html = $this->actingAs($ps)->get(route('mail.print', $mail))->assertOk()->getContent();

        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertStringContainsString('id="print-record"', $html);
        $this->assertMatchesRegularExpression('/<script nonce="[^"]+">/', $html);
    }

    public function test_basic_search_lists_the_newest_mail_first(): void
    {
        $ps = User::factory()->role(Role::Ps)->create();
        foreach (['2024-01-10', '2026-03-05', '2025-06-20'] as $date) {
            MailRecord::factory()->incoming()->create([
                'captured_by_user_id' => $ps->id,
                'subject' => "Budget review {$date}",
                'received_date' => $date,
            ]);
        }

        $results = $this->actingAs($ps)
            ->get('/home?type=mail&q=Budget&mode=basic')
            ->assertOk()
            ->inertiaProps('results');

        $this->assertSame(
            ['Budget review 2026-03-05', 'Budget review 2025-06-20', 'Budget review 2024-01-10'],
            collect($results['mails'])->pluck('subject')->all(),
        );
        $this->assertArrayHasKey('correspondence_reference', $results['mails'][0]);
    }

    public function test_admin_dashboard_reports_account_health_and_hides_sign_in_noise(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create(['last_login_at' => now()]);
        User::factory()->role(Role::Officer)->create(['locked' => true, 'last_login_at' => now()]);
        User::factory()->role(Role::Commissioner)->create(['force_password_change' => true, 'last_login_at' => null]);
        AuditLog::create(['category' => 'login', 'action' => 'Signed in', 'actor_user_id' => $admin->id, 'actor_name_snapshot' => $admin->full_name, 'outcome' => 'success', 'created_at' => now()]);
        AuditLog::create(['category' => 'user', 'action' => 'Created user account', 'actor_user_id' => $admin->id, 'actor_name_snapshot' => $admin->full_name, 'outcome' => 'success', 'created_at' => now()]);

        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboards/admin')
                ->where('stats.total_users', 3)
                ->where('stats.active_users', 3)
                ->where('stats.locked_users', 1)
                ->where('stats.password_pending', 1)
                ->where('stats.never_signed_in', 1)
                ->has('roles', 3)
                ->has('recent_activity.data', 1)
                ->where('recent_activity.data.0.text', 'Created user account'));
    }

    public function test_user_list_can_be_filtered_by_account_status(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create(['full_name' => 'Admin Person']);
        User::factory()->role(Role::Officer)->create(['full_name' => 'Locked Person', 'locked' => true]);
        User::factory()->role(Role::Officer)->create(['full_name' => 'Open Person', 'locked' => false]);

        $this->actingAs($admin)->get(route('admin.users.index', ['status' => 'locked']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('status', 'locked')
                ->has('users.data', 1)
                ->where('users.data.0.full_name', 'Locked Person'));
    }

    public function test_annotations_are_visible_to_recipients_in_any_office_not_only_the_ps_office(): void
    {
        $department = \App\Models\Department::factory()->create();
        $commissioner = User::factory()->role(Role::Commissioner)->create(['department_id' => $department->id]);
        $officer = User::factory()->role(Role::Officer)->create(['department_id' => $department->id]);
        $departmentSecretary = User::factory()->role(Role::Secretary)->create(['department_id' => $department->id]);
        $clerk = User::factory()->role(Role::Clerk)->create();
        $forwarding = app(CorrespondenceForwardingService::class);

        $direct = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $clerk->id]);
        $forwarding->forward($clerk, $direct, ['action_required' => false, 'target_type' => 'individual', 'assigned_to_user_ids' => [$commissioner->id], 'instructions' => 'Commissioner: please review.']);
        $forwarding->forward($commissioner, $direct->fresh(), ['action_required' => true, 'priority' => 'medium', 'target_type' => 'individual', 'assigned_to_user_ids' => [$officer->id], 'instructions' => 'Officer: draft a response.']);

        $toDepartment = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $clerk->id]);
        $forwarding->forward($clerk, $toDepartment, ['action_required' => false, 'target_type' => 'department', 'target_department_id' => $department->id, 'instructions' => 'Department: for your action.']);

        $texts = fn (User $viewer, MailRecord $mail) => collect($this->actingAs($viewer)
            ->get(route('mail.show', [$mail, 'mode' => 'basic']))->assertOk()
            ->inertiaProps('selectedMail')['basic_correspondences'])->pluck('text')->all();

        $this->assertContains('Commissioner: please review.', $texts($commissioner, $direct));
        $this->assertContains('Officer: draft a response.', $texts($officer, $direct));
        $this->assertContains('Commissioner: please review.', $texts($officer, $direct));
        $this->assertContains('Department: for your action.', $texts($commissioner, $toDepartment));
        $this->assertContains('Department: for your action.', $texts($departmentSecretary, $toDepartment));
    }
}
