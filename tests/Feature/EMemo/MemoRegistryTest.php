<?php

namespace Tests\Feature\EMemo;

use App\Contracts\EMemo\EdrmsExporter;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Exceptions\ImmutableRecordException;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoDisposalList;
use App\Models\RetentionClass;
use App\Models\SubjectFile;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** E8: filing, the register, scan-in, retention and disposal. */
class MemoRegistryTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private User $records;

    private User $secondRecords;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->offices();
        $this->records = User::factory()->role(Role::Clerk)->create();
        $this->secondRecords = User::factory()->role(Role::Clerk)->create();
    }

    private function subjectFile(string $code = 'ICT/01', array $attributes = []): SubjectFile
    {
        return SubjectFile::query()->create(['code' => $code, 'title' => "File {$code}", 'status' => 'open', ...$attributes])->refresh();
    }

    private function retention(int $years = 7, string $action = 'destroy', string $name = 'Routine'): RetentionClass
    {
        return RetentionClass::query()->create(['name' => $name, 'retention_years' => $years, 'disposal_action' => $action, 'active' => true]);
    }

    private function file(Memo $memo, SubjectFile $file, array $data = [], ?User $by = null)
    {
        return $this->actingAs($by ?? $this->records)->post(route('ememo.registry.file', $memo), ['subject_file_id' => $file->id, ...$data]);
    }

    /** A memo closed and filed long enough ago to be due. */
    private function dueMemo(SubjectFile $file, int $folio, array $attributes = []): Memo
    {
        return $this->memo([
            'status' => MemoStatus::Closed, 'dispatched_at' => now()->subYears(9), 'closed_at' => now()->subYears(8),
            'subject_file_id' => $file->id, 'folio_number' => $folio, 'filed_at' => now()->subYears(8), ...$attributes,
        ]);
    }

    /** @param list<Memo> $memos */
    private function prepare(array $memos, ?User $by = null): MemoDisposalList
    {
        $this->actingAs($by ?? $this->records)->post(route('ememo.registry.disposal.store'), [
            'title' => 'Routine memos 2017', 'memos' => array_map(fn (Memo $memo) => $memo->id, $memos),
        ])->assertSessionHasNoErrors();

        return MemoDisposalList::query()->latest('id')->firstOrFail();
    }

    public function test_only_records_reaches_the_registry(): void
    {
        $file = $this->subjectFile();
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $list = MemoDisposalList::query()->create(['title' => 'List', 'status' => 'draft', 'created_by_user_id' => $this->records->id]);
        $sysadmin = User::factory()->role(Role::Sysadmin)->create();

        foreach ([$this->itoUser, $this->commissioner, $this->ps, $sysadmin] as $user) {
            $this->actingAs($user);
            foreach (['index', 'register', 'register.export', 'files.index', 'disposal.index'] as $page) {
                $this->get(route("ememo.registry.{$page}"))->assertForbidden();
            }
            $this->post(route('ememo.registry.file', $memo), ['subject_file_id' => $file->id])->assertForbidden();
            $this->post(route('ememo.registry.scan'))->assertForbidden();
            $this->post(route('ememo.registry.files.store'))->assertForbidden();
            $this->put(route('ememo.registry.files.update', $file))->assertForbidden();
            $this->post(route('ememo.registry.retention.store'))->assertForbidden();
            $this->post(route('ememo.registry.disposal.store'))->assertForbidden();
            foreach (['approve', 'carry-out', 'cancel'] as $step) {
                $this->post(route("ememo.registry.disposal.{$step}", $list))->assertForbidden();
            }
        }
        $this->actingAs($this->records);
        foreach (['index', 'register', 'files.index', 'disposal.index'] as $page) {
            $this->get(route("ememo.registry.{$page}"))->assertOk();
        }
        config(['ememo.enabled' => false]);
        $this->get(route('ememo.registry.index'))->assertNotFound();
    }

    public function test_records_files_from_the_queue_and_each_memo_takes_the_next_folio(): void
    {
        $file = $this->subjectFile(attributes: ['organizational_unit_id' => $this->leit->id]);
        $first = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $second = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);

        $this->actingAs($this->records)->get(route('ememo.registry.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('ememo/registry/index')->has('unfiled', 2)->where('unfiled.0.suggested', $file->id)
            ->where('counts.unfiled', 2)->where('counts.issued', 2)->where('counts.gaps', 0)
            ->where('series.0.next', 'MoES/LEIT/MEMO/2026/0003')
            ->where('ememoRail.work.0.key', 'registry')->where('ememoRail.work.0.count', 2));

        $this->file($first, $file)->assertSessionHasNoErrors();
        $this->file($second, $file)->assertSessionHasNoErrors();

        $this->assertSame([1, 2], [$first->refresh()->folio_number, $second->refresh()->folio_number]);
        $this->assertSame($this->records->id, $first->filed_by_user_id);
        $this->assertNotNull($first->filed_at);
        $this->assertSame(3, $file->refresh()->next_folio);
        $this->get(route('ememo.registry.index'))->assertInertia(fn (AssertableInertia $page) => $page->has('unfiled', 0));
    }

    public function test_moving_a_filed_memo_needs_a_reason_and_never_reuses_its_folio(): void
    {
        [$old, $new] = [$this->subjectFile('ICT/01'), $this->subjectFile('ICT/02')];
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->file($memo, $old)->assertSessionHasNoErrors();

        $this->file($memo, $new)->assertSessionHasErrors('reason');
        $this->file($memo, $old, ['reason' => 'Again'])->assertSessionHasErrors('subject_file_id');
        $this->file($memo, $new, ['reason' => 'Filed on the wrong file'])->assertSessionHasNoErrors();
        $this->assertSame([$new->id, 1], [$memo->refresh()->subject_file_id, $memo->folio_number]);

        $next = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->file($next, $old);
        $this->assertSame(2, $next->refresh()->folio_number);
        $this->assertSame('ICT/01 · Folio 1', $memo->history()->reorder('sequence', 'desc')->where('event', MemoEventType::Filed->value)->first()->metadata['moved_from']);

        // The office holding it files once; moving it is for Records.
        $this->actingAs($this->commissioner)->post(route('ememo.actions.subject-file', $memo), ['subject_file_id' => $old->id])->assertForbidden();
    }

    public function test_closed_and_confidential_files_do_not_take_the_memo(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->file($memo, $this->subjectFile('C/1', ['status' => 'closed']))->assertSessionHasErrors('subject_file_id');
        $this->file($memo, $this->subjectFile('C/2', ['confidential' => true]))->assertSessionHasErrors('subject_file_id');
        $this->assertNull($memo->refresh()->folio_number);
    }

    public function test_confidential_memos_are_only_counted(): void
    {
        $retention = $this->retention();
        $file = $this->subjectFile(attributes: ['retention_class_id' => $retention->id]);
        $secret = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['confidential' => true, 'subject' => 'Disciplinary zebra case']);
        $this->assertTrue($secret->confidential);
        $oldSecret = $this->dueMemo($file, 1, ['confidential' => true, 'subject' => 'Disciplinary zebra appeal']);

        $this->file($secret, $file)->assertForbidden();
        $this->actingAs($this->records)->get(route('ememo.registry.index'))->assertDontSee('zebra')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('unfiled', 0)->where('counts.unfiled', 0)->where('counts.unfiled_confidential', 1));
        foreach ([[], ['q' => 'zebra'], ['q' => $secret->reference]] as $query) {
            $this->get(route('ememo.registry.register', $query))->assertDontSee('Disciplinary')
                ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0)->where('confidential', 2));
        }
        $this->get(route('ememo.registry.disposal.index'))->assertDontSee('zebra')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('due', 0)->where('dueConfidential', 1));
        $this->post(route('ememo.registry.disposal.store'), ['title' => 'List', 'memos' => [$oldSecret->id]])->assertSessionHasErrors('memos');
    }

    public function test_the_register_filters_and_exports_without_bodies(): void
    {
        $file = $this->subjectFile();
        $filed = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['subject' => '=1+1 budget']);
        $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['subject' => 'Workshop']);
        $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['subject' => 'Only a draft']);
        $this->file($filed, $file);

        $rows = fn (array $query, int $count) => $this->actingAs($this->records)->get(route('ememo.registry.register', $query))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ememo/registry/register')->has('rows', $count));
        $rows([], 2);
        $rows(['q' => 'Workshop'], 1);
        $rows(['show' => 'filed'], 1);
        $rows(['show' => 'paper'], 0);
        $rows(['since' => '2026-12-09', 'until' => '2026-12-09'], 2);
        $rows(['until' => '2026-12-08'], 0);

        $response = $this->get(route('ememo.registry.register.export', ['show' => 'filed']))->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'reg');
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet()->toArray(calculateFormulas: false);
        unlink($path);
        $this->assertCount(2, $sheet);
        $this->assertSame('=1+1 budget', $sheet[1][3]);
        $this->assertStringNotContainsString('face recognition', json_encode($sheet));
        $this->assertDatabaseHas('audit_logs', ['action' => 'Exported the memo register to Excel']);
    }

    public function test_a_paper_memo_is_registered_from_its_office_and_reaches_the_addressee(): void
    {
        $scan = ['scan' => UploadedFile::fake()->createWithContent('memo.pdf', "%PDF-1.4\n%%EOF"), 'original_reference' => 'HRM/55/2026', 'original_date' => '2026-12-01',
            'from_position_id' => $this->cHrm->id, 'to_position_id' => $this->cLeit->id, 'subject' => 'Staff list'];
        $this->actingAs($this->records)->post(route('ememo.registry.scan'), $scan)->assertSessionHasNoErrors();

        $memo = Memo::query()->where('paper_origin', true)->firstOrFail();
        $this->assertSame('MoES/PAPER/2026/0001', $memo->reference);
        $this->assertSame('2026-12-01', $memo->original_date->format('Y-m-d'));
        $this->assertSame(MemoStatus::WithHolder, $memo->status);
        $this->assertSame(MemoPartyState::Current, $memo->parties()->where('role', MemoPartyRole::To->value)->first()->state);
        $this->assertNull($memo->created_by_user_id);
        $this->assertSame(1, $memo->attachments()->count());
        $this->assertTrue(app(MemoHistory::class)->verify($memo)['valid']);

        foreach ([$this->commissioner, $this->hrmHead, $this->records] as $reader) {
            $this->actingAs($reader)->get(route('ememo.show', $memo))->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('memo.paper.reference', 'HRM/55/2026')->where('memo.signature', null));
            $this->get(route('ememo.print', $memo))->assertOk();
        }
        // Records registered it; the memo is not theirs to work on.
        $this->assertFalse($this->records->can('close', $memo) || $this->records->can('recall', $memo) || $this->records->can('forward', $memo));
        $this->actingAs($this->itoUser)->get(route('ememo.show', $memo))->assertForbidden();

        // The same paper memo is not registered twice, and the numbers have no gap.
        $again = ['scan' => UploadedFile::fake()->createWithContent('memo.pdf', "%PDF-1.4\n%%EOF"), 'original_reference' => 'hrm/55/2026'];
        $this->actingAs($this->records)->post(route('ememo.registry.scan'), [...$scan, ...$again])->assertSessionHasErrors('original_reference');
        $this->get(route('ememo.registry.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('counts.paper', 1)->where('counts.issued', 0)->where('counts.gaps', 0)->where('series.0.next', 'MoES/PAPER/2026/0002'));
    }

    public function test_scan_in_checks_the_file_date_and_offices(): void
    {
        $this->actingAs($this->records)->post(route('ememo.registry.scan'), [
            'scan' => UploadedFile::fake()->image('memo.png'), 'original_date' => '2026-12-31',
            'from_position_id' => $this->cHrm->id, 'to_position_id' => $this->cHrm->id, 'subject' => '',
        ])->assertSessionHasErrors(['scan', 'original_date', 'to_position_id', 'subject']);
        $this->assertSame(0, Memo::query()->count());
    }

    public function test_a_paper_memo_to_the_ps_goes_through_the_gateway(): void
    {
        $this->actingAs($this->records)->post(route('ememo.registry.scan'), [
            'scan' => UploadedFile::fake()->createWithContent('memo.pdf', "%PDF-1.4\n%%EOF"), 'original_date' => '2026-12-01',
            'from_position_id' => $this->cHrm->id, 'to_position_id' => $this->psOffice->id, 'subject' => 'Staff list',
        ])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::AtGateway, Memo::query()->firstOrFail()->status);
    }

    public function test_closing_an_unfiled_memo_warns_and_is_blocked_when_the_setting_is_on(): void
    {
        $warned = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->actingAs($this->commissioner)->get(route('ememo.show', $warned))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memo.close_blockers', [])->where('memo.unfiled_warning', fn ($text) => str_contains((string) $text, 'not on a subject file')));
        $this->post(route('ememo.actions.close', $warned), ['note' => 'Noted.'])->assertSessionHasNoErrors();
        $this->assertTrue($warned->refresh()->status->isClosed());

        app(EMemoSettings::class)->set('ememo.filing.block_close_unfiled', true);
        $blocked = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->actingAs($this->commissioner)->get(route('ememo.show', $blocked))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('memo.close_blockers', 1)->where('memo.unfiled_warning', null));
        $this->post(route('ememo.actions.close', $blocked), ['note' => 'Noted.']);
        $this->assertFalse($blocked->refresh()->status->isClosed());

        // A decision is recorded, but does not close the memo around the rule.
        $approval = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['action_required' => 'for_approval']);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.decision', $approval), ['outcome' => 'approved', 'confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(1, $approval->decisions()->count());
        $this->assertFalse($approval->refresh()->status->isClosed());

        $this->file($blocked, $this->subjectFile());
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $blocked), ['note' => 'Noted.'])->assertSessionHasNoErrors();
        $this->assertTrue($blocked->refresh()->status->isClosed());
    }

    public function test_only_closed_filed_memos_past_retention_are_due(): void
    {
        $file = $this->subjectFile('A', ['retention_class_id' => $this->retention()->id]);
        $kept = $this->subjectFile('B', ['retention_class_id' => RetentionClass::query()->create(['name' => 'Policy', 'disposal_action' => 'permanent', 'active' => true])->id]);
        $due = $this->dueMemo($file, 1);
        $this->dueMemo($file, 2, ['closed_at' => now()->subYears(6)]);
        $this->dueMemo($file, 3, ['status' => MemoStatus::WithHolder]);
        $this->dueMemo($file, 4, ['status' => MemoStatus::ClosedReturned]);
        $this->dueMemo($kept, 1);
        $this->dueMemo($this->subjectFile('C'), 1);

        $this->actingAs($this->records)->get(route('ememo.registry.disposal.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('due', 1)->where('due.0.id', $due->id)->where('due.0.rule', '7 years, then destroy'));
    }

    public function test_disposal_needs_a_list_approved_by_someone_else_and_deletes_nothing(): void
    {
        $file = $this->subjectFile(attributes: ['retention_class_id' => $this->retention()->id]);
        $memo = $this->dueMemo($file, 1);
        $list = $this->prepare([$memo]);

        // Not approved yet, and not by whoever prepared it.
        $this->actingAs($this->records)->post(route('ememo.registry.disposal.carry-out', $list))->assertForbidden();
        $this->post(route('ememo.registry.disposal.approve', $list), ['authority' => 'PS/1'])->assertForbidden();
        $this->assertNull($memo->refresh()->disposed_at);
        // While it is listed it can neither be listed twice nor moved.
        $this->post(route('ememo.registry.disposal.store'), ['title' => 'Again', 'memos' => [$memo->id]])->assertSessionHasErrors('memos');
        $this->file($memo, $this->subjectFile('X'), ['reason' => 'Move'])->assertForbidden();

        $this->actingAs($this->secondRecords)->post(route('ememo.registry.disposal.approve', $list), ['authority' => ''])->assertSessionHasErrors('authority');
        $this->post(route('ememo.registry.disposal.approve', $list), ['authority' => 'PS/DISP/2026/1'])->assertSessionHasNoErrors();
        $this->actingAs($this->records)->post(route('ememo.registry.disposal.carry-out', $list))->assertSessionHasNoErrors();

        $memo->refresh();
        $this->assertNotNull($memo->disposed_at);
        $this->assertSame($file->retention_class_id, $memo->retention_class_id);
        $this->assertSame('carried_out', $list->refresh()->status);
        $this->assertSame('<p>Body</p>', $memo->body_html);
        $this->assertSame(1, $memo->history()->where('event', MemoEventType::Disposed->value)->count());
        $this->assertTrue(app(MemoHistory::class)->verify($memo)['valid']);
        $this->post(route('ememo.registry.disposal.carry-out', $list))->assertForbidden();
        $this->post(route('ememo.registry.disposal.cancel', $list), ['reason' => 'Undo'])->assertForbidden();
        $this->get(route('ememo.show', $memo))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('memo.disposed_at', '9 December 2026'));
    }

    public function test_a_list_is_not_approved_once_a_retention_period_has_changed(): void
    {
        $retention = $this->retention();
        $memo = $this->dueMemo($this->subjectFile(attributes: ['retention_class_id' => $retention->id]), 1);
        $list = $this->prepare([$memo]);
        $retention->update(['retention_years' => 20]);

        $this->actingAs($this->secondRecords)->post(route('ememo.registry.disposal.approve', $list), ['authority' => 'PS/1'])->assertSessionHasErrors('list');
        $this->post(route('ememo.registry.disposal.cancel', $list), ['reason' => 'Kept for longer'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $list->refresh()->status);
        $this->assertNull($memo->refresh()->disposal_list_id);
        $this->assertSame(1, $list->items()->count());
    }

    public function test_nothing_in_the_registry_can_be_deleted(): void
    {
        $file = $this->subjectFile();
        $list = MemoDisposalList::query()->create(['title' => 'List', 'status' => 'draft']);
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'ememo.registry.')) {
                $this->assertNotContains('DELETE', $route->methods());
            }
        }
        foreach ([$file, $list] as $record) {
            try {
                $record->delete();
                $this->fail('The record was deleted.');
            } catch (ImmutableRecordException) {
                $this->assertModelExists($record);
            }
        }
        $this->assertFalse($this->records->can('delete', $list));
    }

    public function test_records_keeps_the_file_plan_and_retention_classes(): void
    {
        $this->actingAs($this->records)->post(route('ememo.registry.retention.store'), ['name' => 'Routine', 'disposal_action' => 'review', 'active' => true])
            ->assertSessionHasErrors('retention_years');
        $this->post(route('ememo.registry.retention.store'), ['name' => 'Routine', 'disposal_action' => 'review', 'retention_years' => 7, 'active' => true])->assertSessionHasNoErrors();
        $this->post(route('ememo.registry.retention.store'), ['name' => 'Policy', 'disposal_action' => 'permanent', 'active' => true])->assertSessionHasNoErrors();
        $class = RetentionClass::query()->where('name', 'Routine')->firstOrFail();

        $data = ['code' => 'ICT/01', 'title' => 'ICT equipment', 'organizational_unit_id' => $this->leit->id, 'retention_class_id' => $class->id, 'confidential' => false, 'open' => true];
        $this->post(route('ememo.registry.files.store'), $data)->assertSessionHasNoErrors();
        $this->post(route('ememo.registry.files.store'), $data)->assertSessionHasErrors('code');
        $file = SubjectFile::query()->where('code', 'ICT/01')->firstOrFail();

        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->file($memo, $file)->assertSessionHasNoErrors();
        $this->put(route('ememo.registry.files.update', $file), [...$data, 'confidential' => true])->assertSessionHasErrors('confidential');

        // A retired class stays on its files but is not offered for others.
        $this->put(route('ememo.registry.retention.update', $class), ['name' => 'Routine', 'disposal_action' => 'review', 'retention_years' => 7, 'active' => false])->assertSessionHasNoErrors();
        $this->put(route('ememo.registry.files.update', $file), [...$data, 'open' => false])->assertSessionHasNoErrors();
        $this->assertSame('closed', $file->refresh()->status);
        $this->assertSame(2, $file->next_folio);
        $this->post(route('ememo.registry.files.store'), [...$data, 'code' => 'ICT/02'])->assertSessionHasErrors('retention_class_id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'Changed a subject file']);
    }

    public function test_no_edrms_is_connected_by_default(): void
    {
        $this->assertFalse(app(EdrmsExporter::class)->available());
        $this->actingAs($this->records)->get(route('ememo.registry.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('edrmsConnected', false));
    }
}
