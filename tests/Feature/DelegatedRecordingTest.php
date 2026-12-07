<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CorrespondenceUpdate;
use App\Models\MailRecord;
use App\Models\PrincipalDelegate;
use App\Models\User;
use App\Services\DelegatedRecordingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DelegatedRecordingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $ps;

    private User $gloria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->role(Role::Sysadmin)->create();
        $this->ps = User::factory()->role(Role::Ps)->create(['full_name' => 'Jane Principal']);
        $this->gloria = User::factory()->role(Role::Officer)->create(['full_name' => 'Gloria Delegate']);
    }

    private function assignGloria(): PrincipalDelegate
    {
        $this->actingAs($this->admin)
            ->post(route('admin.users.delegates.store', $this->ps), ['delegate_user_id' => $this->gloria->id])
            ->assertSessionHasNoErrors();

        return PrincipalDelegate::firstOrFail();
    }

    private function actAsGloriaForPs(): void
    {
        $this->actingAs($this->gloria)->post(route('acting-for.start', $this->ps))->assertRedirect(route('home'));
        $this->assertSame($this->ps->id, auth()->id());
    }

    public function test_admin_assigns_a_delegate_with_start_date_and_assigner(): void
    {
        $assignment = $this->assignGloria();

        $this->assertTrue($assignment->active);
        $this->assertSame($this->admin->id, $assignment->assigned_by_user_id);
        $this->assertSame(today()->toDateString(), $assignment->starts_on->toDateString());
        $this->actingAs($this->admin)->get(route('admin.users.show', $this->ps->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('delegates.0.name', 'Gloria Delegate')
                ->where('delegates.0.active', true));
    }

    public function test_entry_made_by_a_delegate_is_attributed_to_the_principal_and_traceable_to_the_delegate(): void
    {
        $this->assignGloria();
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $this->ps->id]);
        $this->actAsGloriaForPs();

        $this->get(route('home'))->assertInertia(fn (Assert $page) => $page
            ->where('acting.principal_name', 'Jane Principal')
            ->where('acting.delegate_name', 'Gloria Delegate'));

        $this->post(route('mail.updates.store', $mail), ['type' => 'annotation', 'body' => 'Approved. Proceed.'])
            ->assertSessionHasNoErrors();

        $entry = CorrespondenceUpdate::where('body', 'Approved. Proceed.')->firstOrFail();
        $this->assertSame($this->ps->id, $entry->performed_by_user_id);
        $this->assertSame($this->gloria->id, $entry->recorded_by_user_id);

        $label = app(DelegatedRecordingService::class)->label('Gloria Delegate', $this->ps->id);
        $this->assertStringStartsWith('Recorded by Gloria Delegate for ', $label);
        $this->assertStringEndsWith('Jane Principal', $label);

        $detail = $this->get(route('mail.show', [$mail, 'mode' => 'basic']))->assertOk()->inertiaProps('selectedMail');
        $shown = collect($detail['basic_correspondences'])->firstWhere('text', 'Approved. Proceed.');
        $this->assertSame($label, $shown['recorded_by']);
        $activity = collect($detail['activity_history'])->firstWhere('message', 'Approved. Proceed.');
        $this->assertSame('Jane Principal', $activity['author_name']);
        $this->assertSame($label, $activity['recorded_by']);

        $this->get(route('mail.print', $mail))->assertOk()->assertSee($label)->assertSee('class="event-recorded-by"', false);

        $audit = AuditLog::where('target_type', 'MailRecord')->where('target_id', $mail->id)->latest('id')->firstOrFail();
        $this->assertSame($this->gloria->id, $audit->actor_user_id);
        $this->assertSame('Gloria Delegate', $audit->actor_name_snapshot);
        $this->assertSame($this->ps->id, $audit->on_behalf_of_user_id);
    }

    public function test_actions_performed_personally_show_no_recorded_by_line(): void
    {
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $this->ps->id]);
        $this->actingAs($this->ps)->post(route('mail.updates.store', $mail), ['type' => 'annotation', 'body' => 'Seen.'])
            ->assertSessionHasNoErrors();

        $this->assertNull(CorrespondenceUpdate::where('body', 'Seen.')->value('recorded_by_user_id'));
        $detail = $this->get(route('mail.show', [$mail, 'mode' => 'basic']))->inertiaProps('selectedMail');
        $this->assertNull(collect($detail['basic_correspondences'])->firstWhere('text', 'Seen.')['recorded_by']);
        $this->get(route('mail.print', $mail))->assertDontSee('class="event-recorded-by"', false);
    }

    public function test_delegate_cannot_change_principal_account_or_admin_settings_and_can_switch_back(): void
    {
        $this->assignGloria();
        $this->actAsGloriaForPs();

        $this->get(route('security.show'))->assertForbidden();
        $this->post(route('password.change.store'), ['password' => 'x'])->assertForbidden();
        $this->put(route('notifications.preferences.update'), [])->assertForbidden();
        $this->post(route('admin.users.delegates.store', $this->ps), ['delegate_user_id' => $this->admin->id])->assertForbidden();

        $this->post(route('acting-for.stop'))->assertRedirect(route('home'));
        $this->assertSame($this->gloria->id, auth()->id());
    }

    public function test_only_active_delegates_can_act_and_deactivation_ends_the_session(): void
    {
        $this->actingAs($this->gloria)->post(route('acting-for.start', $this->ps))->assertForbidden();

        $assignment = $this->assignGloria();
        $this->actAsGloriaForPs();
        $assignment->update(['active' => false, 'deactivated_at' => now()]);

        $this->get(route('home'))->assertRedirect(route('home'));
        $this->assertSame($this->gloria->id, auth()->id());
        $this->assertNull(app(DelegatedRecordingService::class)->session());
    }

    public function test_principal_with_a_pending_password_change_can_still_be_acted_for(): void
    {
        $this->ps->update(['force_password_change' => true]);
        $this->assignGloria();
        $this->actAsGloriaForPs();

        $this->get(route('home'))->assertOk();
    }

    public function test_acting_for_a_principal_shows_no_mode_prompts_and_does_not_count_as_their_login(): void
    {
        // The principal has never been through mail onboarding.
        $this->ps->forceFill(['mail_onboarded_at' => null, 'mail_default_mode' => 'ask', 'mail_login_count' => 3])->save();
        $this->assignGloria();
        $this->actAsGloriaForPs();

        $this->get(route('home'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('modePreferences', null)
            ->where('mailMode', 'basic'));
        $this->get(route('mail.outgoing.index'))->assertOk();
        $this->assertSame(3, $this->ps->fresh()->mail_login_count);
        $this->assertNull($this->ps->fresh()->mail_onboarded_at);

        // Legacy Full is still reachable and carried forward while acting.
        $this->get(route('mail.incoming.index', ['mode' => 'full']))->assertOk();
        $this->get(route('mail.outgoing.index'))->assertInertia(fn (Assert $page) => $page->where('mailMode', 'full'));
    }

    public function test_returning_to_own_account_restores_the_delegates_mode_session(): void
    {
        $secretary = User::factory()->role(Role::Secretary)->create(['full_name' => 'Sam Secretary']);
        $this->actingAs($this->admin)->post(route('admin.users.delegates.store', $this->ps), ['delegate_user_id' => $secretary->id])
            ->assertSessionHasNoErrors();

        $this->actingAs($secretary)->get(route('mail.incoming.index', ['mode' => 'full']))->assertOk();
        $count = $secretary->fresh()->mail_login_count;
        $this->post(route('acting-for.start', $this->ps))->assertRedirect(route('home'));
        // The delegate's current mode is carried into the acting session.
        $this->get(route('mail.outgoing.index'))->assertInertia(fn (Assert $page) => $page->where('mailMode', 'full'));
        $this->post(route('acting-for.stop'))->assertRedirect(route('home'));

        $this->get(route('mail.outgoing.index'))->assertInertia(fn (Assert $page) => $page->where('mailMode', 'full'));
        $this->assertSame($count, $secretary->fresh()->mail_login_count);
    }

    public function test_principal_session_change_returns_the_delegate_to_their_own_account(): void
    {
        $this->assignGloria();
        $this->actAsGloriaForPs();
        // Changed from another session (e.g. an admin password reset), so update it directly.
        User::whereKey($this->ps->id)->increment('auth_session_version');

        $this->get(route('home'))->assertRedirect(route('home'));
        $this->assertSame($this->gloria->id, auth()->id());
        $this->get(route('home'))->assertOk();
    }

    public function test_a_delegate_promoted_to_administrator_can_no_longer_act_or_be_reactivated(): void
    {
        $assignment = $this->assignGloria();
        $this->actAsGloriaForPs();
        $this->gloria->forceFill(['role' => Role::Sysadmin])->save();

        $this->get(route('home'))->assertRedirect(route('home'));
        $this->assertSame($this->gloria->id, auth()->id());
        $this->post(route('acting-for.start', $this->ps))->assertForbidden();

        $assignment->update(['active' => false, 'deactivated_at' => now()]);
        $this->actingAs($this->admin)->post(route('admin.principal-delegates.reactivate', $assignment))
            ->assertSessionHasErrors('delegate_user_id');
        $this->assertFalse($assignment->fresh()->active);
    }

    public function test_audit_log_filters_by_principal_and_delegated_actions(): void
    {
        $this->assignGloria();
        $mail = MailRecord::factory()->incoming()->create(['captured_by_user_id' => $this->ps->id]);
        $this->actAsGloriaForPs();
        $this->post(route('mail.updates.store', $mail), ['type' => 'note', 'body' => 'Noted for file.']);
        $this->post(route('acting-for.stop'));

        $superAdmin = User::factory()->role(Role::Sysadmin)->create();
        $superAdmin->roles()->attach(\App\Models\Role::firstOrCreate(['name' => 'super_admin'], ['display_name' => 'Super Admin', 'guard_name' => 'web']));
        $this->actingAs($superAdmin)->get(route('admin.audit.index', ['tab' => 'activity', 'on_behalf_of' => $this->ps->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('principals.0.name', 'Jane Principal')
                ->where('logs.data', fn ($rows) => collect($rows)->isNotEmpty()
                    && collect($rows)->every(fn ($row) => $row['on_behalf_of'] === 'Jane Principal' && $row['actor'] === 'Gloria Delegate')));
    }
}
