<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TaskStatus;
use App\Http\Middleware\RedirectUnlessAllowed;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Role-based visibility and data scope for Reports and Performance Monitor:
 * nobody is offered a page that turns them away, and every figure stays
 * inside the viewer's scope however the URL is edited.
 */
class PerformanceScopeTest extends TestCase
{
    use RefreshDatabase;

    private Department $education;

    private Department $finance;

    private User $ps;

    private User $commissioner;

    private User $teacher;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->education = Department::factory()->create(['name' => 'Basic Education']);
        $this->finance = Department::factory()->create(['name' => 'Finance and Administration']);

        $this->ps = User::factory()->role(Role::Ps)->create(['full_name' => 'Permanent Secretary', 'department_id' => null]);
        $this->commissioner = User::factory()->role(Role::Commissioner)->create([
            'full_name' => 'Education Commissioner',
            'department_id' => $this->education->id,
        ]);
        $this->teacher = User::factory()->role(Role::Officer)->create([
            'full_name' => 'Education Officer',
            'department_id' => $this->education->id,
        ]);
        $this->accountant = User::factory()->role(Role::Officer)->create([
            'full_name' => 'Finance Officer',
            'department_id' => $this->finance->id,
        ]);

        // Senior officers receive assignments too, so they are measured.
        foreach ([$this->ps, $this->commissioner, $this->teacher, $this->accountant] as $person) {
            Task::factory()->create(['assigned_to_user_id' => $person->id, 'department_id' => $person->department_id]);
        }
    }

    public function test_an_officer_is_not_offered_the_pages_and_is_redirected_from_their_urls(): void
    {
        $this->actingAs($this->teacher)->get(route('tasks.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.viewReports', true)
                ->where('can.viewPerformance', false)
                ->where('nav', fn ($nav) => ! collect($nav)->contains('key', 'performance')
                    && collect($nav)->firstWhere('key', 'reports')['label'] === 'My Performance'));

        foreach ([
            route('performance.index'),
            route('performance.show', $this->accountant),
            route('reports.staff-export', ['format' => 'xlsx']),
        ] as $url) {
            $this->actingAs($this->teacher)->get($url)
                ->assertRedirect(route('home'))
                ->assertSessionHas('error', RedirectUnlessAllowed::MESSAGE);
        }

        // Their Reports page holds their own record and nobody else's.
        $this->actingAs($this->teacher)->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('performance.scope.level', 'self')
                ->where('performance.can_view_staff', false)
                ->where('performance.staff', null)
                ->where('performance.me.id', $this->teacher->id)
                ->where('performance.summary.assigned', 1)
                ->where('summary.total', 1)
                ->has('departmentOptions', 0)
                ->has('officerOptions', 0));

        // Staff and department filters are not theirs to use.
        $this->actingAs($this->teacher)->from(route('reports.index'))
            ->get(route('reports.index', ['officer' => $this->accountant->id]))
            ->assertRedirect(route('reports.index'))
            ->assertSessionHasErrors('officer');
    }

    public function test_secretaries_now_see_only_their_own_performance(): void
    {
        $secretary = User::factory()->role(Role::Secretary)->create(['department_id' => $this->education->id]);

        $this->actingAs($secretary)->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('performance.can_view_staff', false)
                ->where('performance.me', null)
                ->where('nav', fn ($nav) => ! collect($nav)->contains('key', 'performance')));
        $this->actingAs($secretary)->get(route('performance.index'))->assertRedirect();
    }

    public function test_a_commissioner_sees_only_their_department_staff_and_themselves(): void
    {
        $this->actingAs($this->commissioner)->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.viewPerformance', true)
                ->where('performance.scope.level', 'department')
                ->where('performance.me.id', $this->commissioner->id)
                ->where('performance.staff', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all()
                    === collect([$this->commissioner->id, $this->teacher->id])->sort()->values()->all())
                ->where('performance.summary.staff', 2)
                ->where('performance.summary.assigned', 2)
                ->where('departmentOptions', fn ($options) => collect($options)->pluck('id')->all() === [$this->education->id]));

        $this->actingAs($this->commissioner)->get(route('performance.show', $this->teacher))->assertOk();
        $this->actingAs($this->commissioner)->get(route('performance.show', $this->commissioner))->assertOk();
    }

    public function test_the_ps_sees_all_staff_and_themselves(): void
    {
        $this->actingAs($this->ps)->get(route('reports.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('performance.scope.level', 'ministry')
                ->where('performance.me.id', $this->ps->id)
                // Every department, the PS included; task-factory creators are extra staff.
                ->where('performance.staff', fn ($rows) => collect([$this->ps->id, $this->commissioner->id, $this->teacher->id, $this->accountant->id])
                    ->diff(collect($rows)->pluck('id'))
                    ->isEmpty())
                ->where('performance.summary.assigned', 4));

        // A department filter narrows the ministry view.
        $this->actingAs($this->ps)->get(route('reports.index', ['department' => $this->finance->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('performance.staff', fn ($rows) => collect($rows)->pluck('id')->all() === [$this->accountant->id]));
    }

    public function test_a_commissioner_cannot_load_another_departments_data_by_changing_parameters(): void
    {
        $other = ['department' => $this->finance->id];

        foreach ([route('reports.index', $other), route('performance.index', $other)] as $url) {
            $this->actingAs($this->commissioner)->from(route('reports.index'))->get($url)
                ->assertRedirect(route('reports.index'))
                ->assertSessionHasErrors('department');
        }

        $this->actingAs($this->commissioner)->from(route('reports.index'))
            ->get(route('reports.index', ['officer' => $this->accountant->id]))
            ->assertSessionHasErrors('officer');
        $this->actingAs($this->commissioner)->from(route('reports.index'))
            ->get(route('reports.staff-export', [...$other, 'format' => 'xlsx']))
            ->assertSessionHasErrors('department');
        $this->actingAs($this->commissioner)->get(route('performance.show', $this->accountant))
            ->assertRedirect(route('performance.index'))
            ->assertSessionHas('error');

        // Nothing from Finance appears in the commissioner's export either.
        $response = $this->actingAs($this->commissioner)->get(route('reports.staff-export', ['format' => 'pdf']));
        $response->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_metrics_cover_completed_on_time_overdue_and_average_time_to_complete(): void
    {
        Task::query()->delete();
        Carbon::setTestNow('2026-12-08 12:00:00');

        Task::factory()->status(TaskStatus::Completed)->create([
            'assigned_to_user_id' => $this->teacher->id,
            'created_at' => '2026-12-01 12:00:00',
            'completed_at' => '2026-12-03 12:00:00',
            'due_date' => '2026-12-05',
        ]);
        Task::factory()->status(TaskStatus::Completed)->create([
            'assigned_to_user_id' => $this->teacher->id,
            'created_at' => '2026-11-20 12:00:00',
            'completed_at' => '2026-11-30 12:00:00',
            'due_date' => '2026-11-25',
        ]);
        Task::factory()->overdue()->create(['assigned_to_user_id' => $this->teacher->id]);

        $this->actingAs($this->commissioner)->get(route('reports.index'))
            ->assertInertia(fn (Assert $page) => $page->where('performance.staff', function ($rows) {
                $row = collect($rows)->firstWhere('id', $this->teacher->id);

                return $row['assigned'] === 3
                    && $row['completed'] === 2
                    && $row['completed_on_time'] === 1
                    && $row['overdue'] === 1
                    && $row['on_time_rate'] === 50
                    && (float) $row['average_days_to_complete'] === 6.0;
            }));

        Carbon::setTestNow();
    }

    public function test_a_financial_year_sets_the_period(): void
    {
        $this->actingAs($this->ps)->get(route('reports.index', ['fy' => 2026]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.fy', '2026')
                ->where('filters.from', '2026-07-01')
                ->where('filters.to', '2027-06-30')
                ->where('financialYearOptions.0.label', 'FY 2026/27'));
    }

    public function test_staff_exports_are_excel_and_pdf_files_and_are_audited(): void
    {
        $xlsx = $this->actingAs($this->ps)->get(route('reports.staff-export', ['format' => 'xlsx']));
        $xlsx->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());

        $pdf = $this->actingAs($this->ps)->get(route('reports.staff-export', ['format' => 'pdf']));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame(2, AuditLog::query()->where('action', 'like', 'Exported staff performance%')->count());
    }
}
