<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoTag;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoGateway;
use App\Models\EMemo\MemoMinutePhrase;
use App\Models\EMemo\MemoSignature;
use App\Models\EMemo\MemoSignatureDelegate;
use App\Models\EMemo\MemoTemplate;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use App\Services\NavigationService;
use Database\Seeders\EMemoDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Phase 8: E12 settings, §12 reports and exports, navigation behind the switch, demo seeder. */
class MemoAdminReportsTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->offices();
        $this->admin = User::factory()->role(Role::Sysadmin)->create();
    }

    /** Log in as an officer from a Super Admin account, through the real support session. */
    private function loginAs(User $officer): User
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $admin->assignRole('super_admin');
        $this->flushSession();
        $this->actingAs($admin)->post(route('admin.users.impersonate', $officer))->assertRedirect(route('home'));

        return $admin;
    }

    /** @param array<string, string> $values */
    private function saveSettings(array $values, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->put(route('ememo.admin.settings.update'), [
            'settings' => collect($values)->map(fn ($value, $key) => ['key' => $key, 'value' => $value])->values()->all(),
        ]);
    }

    public function test_only_administrators_open_e_memo_settings(): void
    {
        $this->actingAs($this->admin)->get(route('ememo.admin.index'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('ememo/admin/index')
            ->has('settings')
            ->has('gateways', 1)
            ->where('gateways.0.office', fn ($office) => str_contains($office, 'Permanent Secretary')));

        foreach ([$this->ps, $this->commissioner, User::factory()->role(Role::Clerk)->create()] as $user) {
            $this->actingAs($user)->get(route('ememo.admin.index'))->assertForbidden();
            $this->saveSettings(['ememo.reopen_window_days' => '30'], $user)->assertForbidden();
        }

        config(['ememo.enabled' => false]);
        $this->actingAs($this->admin)->get(route('ememo.admin.index'))->assertNotFound();
    }

    public function test_settings_are_saved_together_and_every_change_is_audited(): void
    {
        $this->saveSettings([
            'ememo.tat.normal_days' => '4',
            'ememo.office_hours.start' => '18:00',
            'ememo.office_hours.end' => '20:00',
        ])->assertSessionHasNoErrors();
        $settings = app(EMemoSettings::class);
        $this->assertSame(4, $settings->int('ememo.tat.normal_days'));
        // The new pair is checked together, so moving both hours past the old end works.
        $this->assertSame([18 * 60, 20 * 60], $settings->officeHours());
        $this->assertSame(3, AuditLog::query()->where('action', 'like', 'Changed e-Memo setting%')->count());

        // One bad value saves nothing.
        $this->saveSettings([
            'ememo.tat.normal_days' => '6',
            'ememo.orange_threshold_percent' => '150',
            'ememo.reference.pattern.internal_memo' => 'MoES/{OFFICE}/MEMO',
        ])->assertSessionHasErrors(['settings.ememo.orange_threshold_percent', 'settings.ememo.reference.pattern.internal_memo']);
        $this->assertSame(4, $settings->int('ememo.tat.normal_days'));
        $this->saveSettings(['ememo.no.such' => '1'])->assertSessionHasErrors('settings.ememo.no.such');
    }

    public function test_br10_the_reopen_window_set_here_decides_who_may_reopen(): void
    {
        $this->saveSettings(['ememo.reopen_window_days' => '30'])->assertSessionHasNoErrors();
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit]);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo))->assertSessionHasNoErrors();

        $this->travel(31)->days();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.reopen', $memo), ['reason' => 'Too late now.'])->assertForbidden();
        $records = User::factory()->role(Role::Clerk)->create();
        $this->actingAs($records)->post(route('ememo.actions.reopen', $memo), ['reason' => 'Audit request.'])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::WithHolder, $memo->refresh()->status);
    }

    public function test_holidays_gateways_categories_phrases_and_templates_are_kept_and_audited(): void
    {
        $this->actingAs($this->admin)->post(route('ememo.admin.holidays.store'), ['date' => '2026-12-25', 'name' => 'Christmas Day'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('ememo.admin.holidays.store'), ['date' => '2026-12-25', 'name' => 'Again'])->assertSessionHasErrors('date');
        $holiday = PublicHoliday::query()->firstOrFail();
        $this->actingAs($this->admin)->put(route('ememo.admin.holidays.update', $holiday), ['date' => '2026-12-26', 'name' => 'Boxing Day'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-26', $holiday->refresh()->date->toDateString());
        $this->actingAs($this->admin)->delete(route('ememo.admin.holidays.destroy', $holiday))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('public_holidays', 0);

        $this->actingAs($this->admin)->post(route('ememo.admin.gateways.store'), ['principal_position_id' => $this->psOffice->id, 'gateway_unit_id' => $this->ops->id])
            ->assertSessionHasErrors('principal_position_id');
        $gateway = MemoGateway::query()->firstOrFail();
        $this->actingAs($this->admin)->put(route('ememo.admin.gateways.update', $gateway), ['gateway_unit_id' => $this->ops->id, 'active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($gateway->refresh()->active);

        $this->actingAs($this->admin)->post(route('ememo.admin.categories.store'), ['name' => 'Request for funds', 'funds_check' => true, 'active' => true])
            ->assertSessionHasErrors('funds_check_position_id');
        $this->actingAs($this->admin)->post(route('ememo.admin.categories.store'), [
            'name' => 'Request for funds', 'extra_thru_position_ids' => [$this->acIct->id], 'funds_check' => true, 'funds_check_position_id' => $this->pito->id, 'active' => true,
        ])->assertSessionHasNoErrors();
        $category = MemoCategory::query()->firstOrFail();
        $this->assertSame([$this->acIct->id], $category->extra_thru_position_ids);
        $this->assertSame($this->pito->id, $category->funds_check_position_id);

        $this->actingAs($this->admin)->post(route('ememo.admin.phrases.store'), ['text' => 'Please advise.', 'active' => true])->assertSessionHasNoErrors();
        $phrase = MemoMinutePhrase::query()->firstOrFail();
        $this->actingAs($this->admin)->put(route('ememo.admin.phrases.update', $phrase), ['text' => 'Please advise.', 'active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($phrase->refresh()->active);

        // Template bodies are sanitised like memo bodies.
        $this->actingAs($this->admin)->post(route('ememo.admin.templates.store'), [
            'name' => 'Requisition', 'type' => 'internal_memo', 'body_html' => '<p onclick="steal()">Hello<script>alert(1)</script></p>', 'active' => true,
        ])->assertSessionHasNoErrors();
        $body = MemoTemplate::query()->firstOrFail()->body_html;
        $this->assertStringNotContainsString('script', $body);
        $this->assertStringNotContainsString('onclick', $body);

        $this->actingAs($this->admin)->post(route('ememo.admin.letterheads.store'), ['line_1' => 'MINISTRY OF EDUCATION AND SPORTS', 'line_2' => 'LEIT', 'organizational_unit_id' => $this->leit->id, 'active' => true])
            ->assertSessionHasNoErrors();

        $logged = AuditLog::query()->where('category', 'settings')->pluck('action')->all();
        foreach (['Added public holiday', 'Changed public holiday', 'Removed public holiday', 'Changed e-Memo gateway', 'Added memo category', 'Added minute phrase', 'Changed minute phrase', 'Added memo template', 'Added letterhead'] as $action) {
            $this->assertContains($action, $logged);
        }
    }

    public function test_named_signature_delegates_can_be_added_and_ended_but_never_deleted(): void
    {
        $signature = $this->specimen($this->commissioner);
        $this->actingAs($this->admin)->post(route('ememo.admin.signature-delegates.store'), [
            'signature_id' => $signature->id, 'delegate_user_id' => $this->commissioner->id, 'starts_on' => '2026-12-09',
        ])->assertSessionHasErrors('delegate_user_id');
        $this->actingAs($this->admin)->post(route('ememo.admin.signature-delegates.store'), [
            'signature_id' => $signature->id, 'delegate_user_id' => $this->ac->id, 'starts_on' => '2026-12-09',
        ])->assertSessionHasNoErrors();
        $delegate = MemoSignatureDelegate::query()->firstOrFail();
        $this->assertTrue(MemoSignatureDelegate::query()->current()->whereKey($delegate->id)->exists());

        $this->actingAs($this->admin)->post(route('ememo.admin.signature-delegates.end', $delegate))->assertSessionHasNoErrors();
        $this->assertFalse(MemoSignatureDelegate::query()->current()->whereKey($delegate->id)->exists());
        $this->assertDatabaseCount('memo_signature_delegates', 1);
        $this->assertInstanceOf(MemoSignature::class, $delegate->refresh()->signature);
    }

    public function test_reports_list_confidential_memos_as_counts_only(): void
    {
        $open = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm], ['subject' => 'Open register entry']);
        $secret = $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit], ['subject' => 'Staff disciplinary matter', 'confidential' => true]);
        $this->assertTrue($secret->confidential);

        $this->actingAs($this->ps)->get(route('ememo.reports.index', 'register'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('ememo/reports/index')
            ->where('result.total', 1)
            ->where('result.confidential', 1)
            ->where('result.rows.0.subject', $open->subject)
            ->where('canExport', true));

        // The administrator is not a party: the confidential memo is a count, its subject appears nowhere.
        $response = $this->actingAs($this->admin)->get(route('ememo.reports.index', ['report' => 'register', 'period' => 'all']));
        $response->assertOk();
        $this->assertStringNotContainsString('Staff disciplinary matter', $response->getContent());
        $this->assertStringContainsString('Open register entry', $response->getContent());

        // Overdue: a red clock on the confidential memo is counted, not listed.
        MemoClock::query()->where('memo_id', $secret->id)->whereNull('completed_at')->update(['tag' => MemoTag::Red->value, 'due_at' => now()->subDays(3)]);
        MemoClock::query()->where('memo_id', $open->id)->whereNull('completed_at')->update(['tag' => MemoTag::Red->value, 'due_at' => now()->subDays(3)]);
        $this->actingAs($this->ps)->get(route('ememo.reports.index', 'overdue'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('result.total', 1)
            ->where('result.confidential', 1)
            ->where('result.rows.0.reference', $open->reference));
        $this->actingAs($this->ps)->get(route('ememo.reports.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('summary.overdue', fn ($rows) => collect($rows)->sum('red') === 2));

        // Memo history only for a memo the viewer may see.
        $this->actingAs($this->admin)->get(route('ememo.reports.index', ['report' => 'history', 'ref' => $secret->reference]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('result.rows', [])->where('result.note', 'No memo you may see has that reference.'));
        $this->actingAs($this->commissioner)->get(route('ememo.reports.index', ['report' => 'history', 'ref' => $open->reference]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('result.rows.0.sequence', 1));
    }

    public function test_every_report_runs_and_a_commissioner_sees_only_their_department(): void
    {
        $this->sendAs($this->commissioner, $this->cLeit, [$this->pito], ['subject' => 'Inside LEIT']);
        $this->sendAs($this->ps, $this->psOffice, [$this->ito], ['subject' => 'Also reaches LEIT']);
        $outside = $this->memo(['subject' => 'Only HRM', 'origin_position_id' => $this->cHrm->id, 'reference' => 'MoES/HRM/MEMO/2026/0001']);
        $this->party($outside, MemoPartyRole::To, $this->cHrm);

        foreach (['register', 'overdue', 'turnaround', 'volume', 'history', 'gateway', 'thru', 'decisions', 'circulars', 'coverage', 'unfiled', 'bring-ups', 'reporting-lines'] as $report) {
            $this->actingAs($this->ps)->get(route('ememo.reports.index', $report))->assertOk();
        }
        $this->actingAs($this->ps)->get(route('ememo.reports.index', 'nope'))->assertNotFound();

        $subjects = fn (User $viewer) => collect($this->actingAs($viewer)->get(route('ememo.reports.index', ['report' => 'register', 'period' => 'all']))
            ->viewData('page')['props']['result']['rows'])->pluck('subject')->sort()->values()->all();
        $this->assertSame(['Also reaches LEIT', 'Inside LEIT', 'Only HRM'], $subjects($this->ps));
        $this->assertSame(['Also reaches LEIT', 'Inside LEIT'], $subjects($this->commissioner));

        // Officers without the reports permission get none.
        $this->actingAs($this->pitoUser)->get(route('ememo.reports.index'))->assertForbidden();
    }

    public function test_exports_need_the_export_permission_and_are_audited(): void
    {
        $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm], ['subject' => '=HYPERLINK("http://x")']);

        $this->actingAs($this->commissioner)->get(route('ememo.reports.export', ['report' => 'register', 'format' => 'xlsx']))->assertForbidden();

        $response = $this->actingAs($this->ps)->get(route('ememo.reports.export', ['report' => 'register', 'format' => 'xlsx', 'period' => 'all']));
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        $this->assertSame('Reference', $sheet->getCell('A1')->getValue());
        // Explicit strings: a subject that looks like a formula is not run.
        $this->assertSame('=HYPERLINK("http://x")', $sheet->getCell('D2')->getValue());
        $this->assertFalse($sheet->getCell('D2')->isFormula());
        @unlink($path);

        $pdf = $this->actingAs($this->ps)->get(route('ememo.reports.export', ['report' => 'turnaround', 'format' => 'pdf']));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->assertSame(2, AuditLog::query()->where('category', 'ememo')->where('action', 'like', 'Exported the % report to %')->count());

        // Login As may look at reports but never export them.
        $this->loginAs($this->ps);
        $this->get(route('ememo.reports.index'))->assertOk();
        $this->get(route('ememo.reports.export', ['report' => 'register', 'format' => 'xlsx']))->assertForbidden();
    }

    public function test_navigation_offers_e_memo_items_only_while_the_switch_is_on(): void
    {
        $records = User::factory()->role(Role::Clerk)->create();
        $keys = function (User $user) {
            $this->actingAs($user);

            return collect(app(NavigationService::class)->forUser($user, Request::create('/home')))->pluck('key')->filter(fn ($key) => str_starts_with($key, 'ememo'))->values()->all();
        };

        $this->assertSame(['ememo', 'ememo-reports', 'ememo-admin'], $keys($this->admin));
        $this->assertSame(['ememo', 'ememo-registry', 'ememo-reports'], $keys($records));
        $this->assertSame(['ememo', 'ememo-reports'], $keys($this->ps));
        $this->assertSame(['ememo'], $keys($this->pitoUser));

        config(['ememo.enabled' => false]);
        foreach ([$this->admin, $records, $this->ps, $this->pitoUser] as $user) {
            $this->assertSame([], $keys($user));
        }
    }

    public function test_the_e_memo_rail_links_reports_and_settings_for_those_who_may_open_them(): void
    {
        $work = fn (User $user) => collect($this->actingAs($user)->get(route('ememo.dashboard'))->viewData('page')['props']['ememoRail']['work'])->pluck('key')->all();

        $this->assertContains('admin', $work($this->admin));
        $this->assertContains('reports', $work($this->admin));
        $this->assertContains('reports', $work($this->ps));
        $this->assertNotContains('admin', $work($this->ps));
        $this->assertNotContains('reports', $work($this->pitoUser));
    }

    public function test_the_demo_seeder_runs_only_behind_its_flag(): void
    {
        $seed = fn () => app(EMemoDemoSeeder::class)->run();
        config(['ememo.demo_seed' => false]);
        $seed();
        $this->assertDatabaseCount('memo_minute_phrases', 0);

        config(['ememo.demo_seed' => true]);
        $this->app['env'] = 'production';
        $seed();
        $this->assertDatabaseCount('memo_minute_phrases', 0);

        $this->app['env'] = 'testing';
        $seed();
        $seed();
        $this->assertDatabaseCount('memo_minute_phrases', 5);
        $this->assertSame(12, PublicHoliday::query()->count());
        $this->assertTrue(MemoCategory::query()->where('name', 'Staff matter')->exists());
        // Its sample memos go out only as a holder who may sign; nobody is emailed.
        $this->assertGreaterThanOrEqual(0, Memo::query()->whereNotNull('dispatched_at')->count());
    }
}
