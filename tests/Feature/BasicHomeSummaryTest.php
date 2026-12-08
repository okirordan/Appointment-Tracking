<?php

namespace Tests\Feature;

use App\Enums\CorrespondenceStatus;
use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Models\MailRecord;
use App\Models\Task;
use App\Models\User;
use App\Services\BasicHomeSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BasicHomeSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_defers_the_summary_for_mail_and_non_mail_users(): void
    {
        $this->withoutVite();
        foreach ([Role::Secretary, Role::Officer] as $role) {
            $page = $this->actingAs(User::factory()->role($role)->create())->get('/home')->assertOk()->viewData('page');
            $this->assertContains('homeSummary', $page['deferredProps']['home-summary'] ?? [], "{$role->value} home");
            $this->assertArrayNotHasKey('homeSummary', $page['props']);
        }
    }

    public function test_officer_summary_counts_only_their_own_open_assignments(): void
    {
        $officer = User::factory()->role(Role::Officer)->create();
        $other = User::factory()->role(Role::Officer)->create();
        Task::factory()->create(['title' => 'Mine overdue', 'assigned_to_user_id' => $officer->id, 'current_assignee_user_id' => $officer->id, 'due_date' => today()->subDay()]);
        Task::factory()->create(['title' => 'Mine due soon', 'assigned_to_user_id' => $officer->id, 'current_assignee_user_id' => $officer->id, 'due_date' => today()]);
        Task::factory()->create(['title' => 'Mine done', 'assigned_to_user_id' => $officer->id, 'current_assignee_user_id' => $officer->id, 'workflow_status' => TaskStatus::Completed->value]);
        Task::factory()->create(['title' => 'Someone else', 'assigned_to_user_id' => $other->id, 'current_assignee_user_id' => $other->id]);

        $summary = app(BasicHomeSummary::class)->for($officer);

        $this->assertNull($summary['mail']);
        $this->assertSame(2, $summary['assignments']['active']);
        $this->assertSame(1, $summary['assignments']['overdue']);
        $this->assertGreaterThanOrEqual(1, $summary['assignments']['due_this_week']);
    }

    public function test_summary_tiles_report_new_next_due_and_oldest_overdue_without_inventing_memo_figures(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-09 10:00')); // a Wednesday
        $officer = User::factory()->role(Role::Officer)->create();
        $mine = ['assigned_to_user_id' => $officer->id, 'current_assignee_user_id' => $officer->id];
        Task::factory()->create([...$mine, 'due_date' => today()->subDays(6), 'created_at' => today()->subWeeks(3)]);
        Task::factory()->create([...$mine, 'due_date' => today()->subDays(2), 'created_at' => today()->subWeeks(2)]);
        Task::factory()->create([...$mine, 'due_date' => today()->addDays(2), 'created_at' => today()->startOfWeek()->addHour()]);
        Task::factory()->create([...$mine, 'due_date' => today()->addDays(20), 'created_at' => today()]);
        // Finished work counts for none of the tiles.
        Task::factory()->create([...$mine, 'due_date' => today()->subDays(30), 'created_at' => today(), 'workflow_status' => TaskStatus::Completed->value]);

        $summary = app(BasicHomeSummary::class)->for($officer);

        $this->assertSame(4, $summary['assignments']['active']);
        $this->assertSame(2, $summary['assignments']['overdue']);
        $this->assertSame(1, $summary['assignments']['due_this_week']);
        $this->assertSame(2, $summary['assignments']['new_this_week']);
        $this->assertSame('2026-12-11', $summary['assignments']['next_due']);
        $this->assertSame(6, $summary['assignments']['oldest_overdue_days']);
        $this->assertNull($summary['memos']);
    }

    public function test_summary_tiles_are_empty_rather_than_zero_dates_when_nothing_is_due(): void
    {
        $officer = User::factory()->role(Role::Officer)->create();

        $assignments = app(BasicHomeSummary::class)->for($officer)['assignments'];

        $this->assertSame(0, $assignments['active']);
        $this->assertNull($assignments['next_due']);
        $this->assertNull($assignments['oldest_overdue_days']);
    }

    public function test_mail_summary_uses_real_scoped_counts(): void
    {
        $ps = User::factory()->role(Role::Ps)->create();
        MailRecord::factory()->incoming()->create(['captured_by_user_id' => $ps->id, 'received_date' => today(), 'subject' => 'Arrived today']);
        MailRecord::factory()->incoming()->create(['captured_by_user_id' => $ps->id, 'received_date' => today()->subDays(3), 'subject' => 'Arrived earlier']);
        MailRecord::factory()->outgoing()->create(['captured_by_user_id' => $ps->id, 'prepared_on_behalf_of_user_id' => $ps->id, 'status' => CorrespondenceStatus::Draft->value, 'subject' => 'Draft reply']);
        MailRecord::factory()->outgoing()->create(['captured_by_user_id' => $ps->id, 'prepared_on_behalf_of_user_id' => $ps->id, 'status' => CorrespondenceStatus::Dispatched->value, 'subject' => 'Already sent']);

        $summary = app(BasicHomeSummary::class)->for($ps);

        $this->assertSame(1, $summary['mail']['incoming_today']);
        $this->assertSame(2, $summary['mail']['awaiting_assignment']);
        $this->assertSame(1, $summary['mail']['outgoing_queue']);
        $this->assertSame(0, $summary['mail']['assigned_to_you']);
    }
}
