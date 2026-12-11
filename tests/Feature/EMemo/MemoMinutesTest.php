<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoEndorsementAction;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Exceptions\ImmutableRecordException;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoCategory;
use App\Models\EMemo\MemoDisposalList;
use App\Models\EMemo\MemoEndorsement;
use App\Models\EMemo\MemoGateway;
use App\Models\EMemo\MemoLetterhead;
use App\Models\EMemo\MemoMinutePhrase;
use App\Models\EMemo\MemoSavedFilter;
use App\Models\EMemo\MemoSignature;
use App\Models\EMemo\MemoSignatureDelegate;
use App\Models\EMemo\MemoTemplate;
use App\Models\Position;
use App\Models\PrincipalDelegate;
use App\Models\PublicHoliday;
use App\Models\RetentionClass;
use App\Models\SubjectFile;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoOfficeDirectory;
use App\Services\EMemo\MemoShortTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/**
 * Sequential routing and the minute trail, as on a paper memo: the memo goes
 * From → Thru 1 → Thru 2 → … → To one officer at a time; only the current
 * holder sees and acts on it; each officer's minute is signed with their
 * specimen, dated and printed on the memo, and can never be changed.
 */
class MemoMinutesTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private Position $sito;

    private User $sitoUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        $this->sito = $this->position($this->leit, 'Senior IT Officer', 50);
        $this->sitoUser = $this->holder($this->sito);
    }

    /** ITO → Thru SITO → Thru PITO → Thru AC/ICT → To C/LEIT. */
    private function send(array $thru, array $overrides = []): Memo
    {
        return $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => array_map(fn (Position $p) => $p->id, $thru), ...$overrides]);
    }

    private function forward(User $user, Memo $memo, string $minute = 'Recommended for your consideration.'): void
    {
        $this->actingAs($user)->post(route('ememo.actions.endorse', $memo), ['note' => $minute])->assertSessionHasNoErrors();
    }

    private function current(Memo $memo): ?int
    {
        return $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', MemoPartyState::Current->value)->value('position_id');
    }

    private function label(Position $position): string
    {
        return app(MemoOfficeDirectory::class)->label($position);
    }

    /** @return array<string, mixed> */
    private function page(User $user, Memo $memo): array
    {
        return $this->actingAs($user)->get(route('ememo.show', $memo))->assertOk()->viewData('page')['props']['memo'];
    }

    public function test_an_officer_further_down_the_chain_cannot_see_the_memo_until_it_reaches_them(): void
    {
        $memo = $this->send([$this->sito, $this->pito, $this->acIct]);

        // With SITO: PITO, AC/ICT and the Commissioner cannot open it or find it in a folder.
        $this->actingAs($this->pitoUser)->get(route('ememo.show', $memo))->assertForbidden();
        $this->actingAs($this->ac)->get(route('ememo.show', $memo))->assertForbidden();
        $this->actingAs($this->commissioner)->get(route('ememo.show', $memo))->assertForbidden();
        foreach (['inbox', 'thru', 'pending'] as $folder) {
            $this->actingAs($this->pitoUser)->get(route('ememo.folders.show', $folder))->assertOk()->assertDontSee($memo->uuid);
        }
        $this->actingAs($this->sitoUser)->get(route('ememo.show', $memo))->assertOk();

        // SITO forwards: now PITO sees it; AC/ICT and the Commissioner still do not.
        $this->forward($this->sitoUser, $memo);
        $this->assertSame($this->pito->id, $this->current($memo->refresh()));
        $this->actingAs($this->pitoUser)->get(route('ememo.show', $memo))->assertOk();
        $this->actingAs($this->pitoUser)->get(route('ememo.folders.show', 'thru'))->assertSee($memo->uuid);
        $this->assertFalse($this->ac->can('view', $memo->refresh()));
        $this->assertFalse($this->commissioner->can('view', $memo));
        // Only the current holder may act.
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Again.'])->assertForbidden();

        $this->forward($this->pitoUser, $memo);
        $this->assertFalse($this->commissioner->can('view', $memo->refresh()));
        $this->forward($this->ac, $memo);
        $this->assertTrue($this->commissioner->can('view', $memo->refresh()));
        $this->assertSame(MemoStatus::WithHolder, $memo->status);
    }

    public function test_each_forward_adds_a_signed_dated_minute_that_cannot_be_changed(): void
    {
        $memo = $this->send([$this->sito, $this->pito]);
        $this->travel(2)->hours();
        $this->forward($this->sitoUser, $memo, 'Supported. The units are within the approved budget.');

        $entry = MemoEndorsement::query()->where('memo_id', $memo->id)->sole();
        $this->assertSame(MemoEndorsementAction::Forwarded, $entry->action);
        $this->assertSame($this->label($this->sito), $entry->officer_title);
        $this->assertSame($this->sitoUser->full_name, $entry->officer_name);
        $this->assertSame('Supported. The units are within the approved budget.', $entry->comment);
        $this->assertSame($this->label($this->pito), $entry->target_label);
        $this->assertSame(MemoSignature::query()->where('user_id', $this->sitoUser->id)->value('id'), $entry->signature_id);
        $this->assertTrue($entry->created_at->equalTo(now()));

        // The minute is permanent: no edit, no delete, not even in bulk.
        try {
            $entry->update(['comment' => 'Changed']);
            $this->fail('A minute must not be editable.');
        } catch (ImmutableRecordException) {
        }
        try {
            $entry->delete();
            $this->fail('A minute must not be deletable.');
        } catch (ImmutableRecordException) {
        }
        $this->expectException(ImmutableRecordException::class);
        MemoEndorsement::query()->where('memo_id', $memo->id)->update(['comment' => 'Changed']);
    }

    public function test_minutes_are_shown_oldest_first_with_the_tracker_and_holder(): void
    {
        $memo = $this->send([$this->sito, $this->pito]);
        $this->forward($this->sitoUser, $memo, 'First minute.');
        $this->travel(3)->hours();
        $page = $this->page($this->pitoUser, $memo);

        $this->assertSame(['First minute.'], array_column($page['endorsements'], 'comment'));
        $this->assertSame('Forwarded', $page['endorsements'][0]['action']['label']);
        $this->assertNotNull($page['endorsements'][0]['signature_url']);
        $this->assertSame(
            [[$this->label($this->ito), 'done'], [$this->label($this->sito), 'done'], [$this->label($this->pito), 'current'], [$this->label($this->cLeit), 'pending']],
            array_map(fn (array $step) => [$step['label'], $step['state']], $page['tracker']['steps']),
        );
        $this->assertSame($this->label($this->pito), $page['tracker']['holder']['label']);
        $this->assertSame('3 hours', $page['tracker']['holder']['for']);
        $this->assertTrue($page['specimen']['on_file']);
        $this->assertSame(['previous' => $this->label($this->sito), 'originator' => $this->label($this->ito)], $page['return_targets']);
    }

    public function test_return_to_the_previous_officer_is_recorded_and_the_memo_climbs_again(): void
    {
        $memo = $this->send([$this->sito, $this->pito, $this->acIct]);
        $this->forward($this->sitoUser, $memo);

        $this->actingAs($this->pitoUser)->post(route('ememo.actions.return', $memo), ['to' => 'previous', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.return', $memo), ['to' => 'previous', 'reason' => 'Attach the quotations first.'])
            ->assertSessionHasNoErrors();

        $memo->refresh();
        $this->assertSame(MemoStatus::AtThru, $memo->status);
        $this->assertSame($this->sito->id, $this->current($memo));
        $this->assertSame(MemoPartyState::Pending, $memo->parties()->where('position_id', $this->pito->id)->sole()->state);
        $returned = MemoEndorsement::query()->where('memo_id', $memo->id)->orderByDesc('sequence')->first();
        $this->assertSame(MemoEndorsementAction::Returned, $returned->action);
        $this->assertSame('Attach the quotations first.', $returned->comment);
        $this->assertSame($this->label($this->sito), $returned->target_label);

        // SITO forwards again; it goes back up to PITO, and the trail keeps every step.
        $this->forward($this->sitoUser, $memo, 'Quotations attached.');
        $this->assertSame($this->pito->id, $this->current($memo->refresh()));
        $this->assertSame(['forwarded', 'returned', 'forwarded'], $memo->endorsements()->get()->map(fn ($entry) => $entry->action->value)->all());
    }

    public function test_the_first_officer_has_no_previous_officer_and_returns_to_the_originator(): void
    {
        $memo = $this->send([$this->sito]);
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.return', $memo), ['to' => 'previous', 'reason' => 'Revise.'])->assertSessionHasErrors('to');

        $this->actingAs($this->sitoUser)->post(route('ememo.actions.return', $memo), ['to' => 'originator', 'reason' => 'Revise the costs.'])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::Returned, $memo->refresh()->status);
        $entry = $memo->endorsements()->sole();
        $this->assertSame(MemoEndorsementAction::Returned, $entry->action);
        $this->assertSame($this->label($this->ito), $entry->target_label);
    }

    public function test_the_addressee_can_return_it_to_the_last_thru_officer(): void
    {
        $memo = $this->send([$this->sito]);
        $this->forward($this->sitoUser, $memo);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.return', $memo), ['to' => 'previous', 'reason' => 'Check the specifications.'])
            ->assertSessionHasNoErrors();

        $memo->refresh();
        $this->assertSame(MemoStatus::AtThru, $memo->status);
        $this->assertSame($this->sito->id, $this->current($memo));
        $this->assertSame(MemoPartyState::Pending, $memo->parties()->where('role', MemoPartyRole::To->value)->sole()->state);
    }

    public function test_the_addressee_approves_or_comments_and_closes_with_a_signed_minute(): void
    {
        $memo = $this->send([$this->sito], ['action_required' => 'for_approval']);
        $this->forward($this->sitoUser, $memo);

        $this->actingAs($this->commissioner)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved', 'note' => 'Approved. Proceed.'])
            ->assertSessionHasNoErrors();

        $trail = $memo->endorsements()->get();
        $this->assertSame(['forwarded', 'approved'], $trail->map(fn ($entry) => $entry->action->value)->all());
        $this->assertSame($this->label($this->cLeit), $trail[1]->officer_title);
        $this->assertSame('Approved. Proceed.', $trail[1]->comment);
        $this->assertSame(MemoStatus::ClosedReturned, $memo->refresh()->status);
    }

    public function test_an_officer_without_a_specimen_signature_is_asked_to_upload_one_before_acting(): void
    {
        $memo = $this->send([$this->sito, $this->pito]);
        MemoSignature::query()->where('user_id', $this->sitoUser->id)->update(['active' => false]);

        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Supported.'])->assertSessionHasErrors('signature');
        $this->assertSame($this->sito->id, $this->current($memo->refresh()));
        $this->assertSame(0, $memo->endorsements()->count());
        $this->assertFalse($this->page($this->sitoUser, $memo)['specimen']['on_file']);

        // The originator also needs one before submitting.
        MemoSignature::query()->where('user_id', $this->itoUser->id)->update(['active' => false]);
        $draft = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->signAs($this->itoUser, $draft)->assertSessionHasErrors('signature');
        $this->assertNull($draft->refresh()->reference);
    }

    /** Log in as an officer from a Super Admin account, through the real support session. */
    private function loginAs(User $officer): User
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $admin->assignRole('super_admin');
        $this->flushSession();
        $this->actingAs($admin)->post(route('admin.users.impersonate', $officer))->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($officer);

        return $admin;
    }

    public function test_login_as_can_read_a_memo_but_not_act_on_it_for_a_thru_officer(): void
    {
        Storage::fake(config('ememo.disk'));
        // Whether or not the officer has set their own password.
        foreach ([false, true] as $pending) {
            $memo = $this->send([$this->sito, $this->pito]);
            $specimens = MemoSignature::query()->count();
            $this->sitoUser->forceFill(['force_password_change' => $pending])->save();

            $this->loginAs($this->sitoUser);
            $blocked = $this->get(route('ememo.show', $memo))->assertOk()->viewData('page')['props']['memo']['specimen']['blocked'];
            $this->assertStringContainsString('Login As', $blocked);
            $this->post(route('ememo.actions.endorse', $memo), ['note' => 'Supported.'])->assertSessionHasErrors(['signature' => $blocked]);
            $this->post(route('ememo.actions.return', $memo), ['to' => 'originator', 'reason' => 'Revise.'])->assertSessionHasErrors('signature');
            $this->post(route('ememo.my-signature.store'), ['file' => UploadedFile::fake()->image('signature.png', 400, 120)])->assertSessionHasErrors('file');

            $this->assertSame(0, $memo->endorsements()->count());
            $this->assertSame($this->sito->id, $this->current($memo->refresh()));
            $this->assertSame($specimens, MemoSignature::query()->count());
            $this->post(route('impersonation.stop'));
        }

        // The officer themself is not affected.
        $this->sitoUser->forceFill(['force_password_change' => false])->save();
        $this->flushSession();
        $this->assertNull($this->page($this->sitoUser, $memo)['specimen']['blocked']);
        $this->forward($this->sitoUser, $memo);
        $this->assertSame(1, $memo->endorsements()->count());
    }

    public function test_login_as_cannot_minute_forward_decide_or_close_for_the_addressee(): void
    {
        $memo = $this->send([]);
        $approval = $this->send([], ['action_required' => 'for_approval']);

        $this->loginAs($this->commissioner);
        $this->post(route('ememo.actions.minute', $memo), [
            'targets' => [['type' => 'position', 'id' => $this->acIct->id]], 'body' => 'Please handle.', 'action_type' => 'for_action',
        ])->assertSessionHasErrors('signature');
        $this->post(route('ememo.actions.forward', $memo), ['position_id' => $this->cHrm->id, 'note' => 'For you.'])->assertSessionHasErrors('signature');
        $this->post(route('ememo.actions.close', $memo), ['note' => 'Done.'])->assertSessionHasErrors('signature');
        $this->post(route('ememo.actions.decision', $approval), ['outcome' => 'approved'])->assertSessionHasErrors('signature');

        $this->assertDatabaseCount('memo_minutes', 0);
        $this->assertDatabaseCount('memo_endorsements', 0);
        $this->assertDatabaseCount('memo_decisions', 0);
        $this->assertTrue($memo->refresh()->status->isOpen());
    }

    public function test_login_as_is_view_only_across_e_memo(): void
    {
        $memo = $this->send([$this->sito]);
        $this->forward($this->sitoUser, $memo);
        $draft = $this->draftAs($this->commissioner, $this->cLeit, [$this->psOffice]);
        $before = fn () => [
            Memo::query()->count(), $memo->refresh()->history_count, $memo->status, $draft->refresh()->subject,
            DB::table('memo_messages')->count(), DB::table('memo_reads')->count(), DB::table('memo_bring_ups')->count(),
            DB::table('memo_saved_filters')->count(), DB::table('user_positions')->count(), DB::table('memo_endorsements')->count(),
        ];
        $was = $before();

        $admin = $this->loginAs($this->commissioner);
        $this->withoutMiddleware(ThrottleRequests::class);
        // Every route that changes something, without listing them: a new one is covered too.
        $writes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'ememo/') && array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== []);
        $this->assertGreaterThan(35, $writes->count());
        // Records other than the memo need not exist: the request must be refused before they matter.
        foreach (['appointment' => UserPosition::class, 'delegation' => PrincipalDelegate::class, 'attachment' => MemoAttachment::class, 'filter' => MemoSavedFilter::class,
            'file' => SubjectFile::class, 'class' => RetentionClass::class, 'list' => MemoDisposalList::class, 'holiday' => PublicHoliday::class,
            'gateway' => MemoGateway::class, 'category' => MemoCategory::class, 'phrase' => MemoMinutePhrase::class, 'letterhead' => MemoLetterhead::class,
            'template' => MemoTemplate::class, 'delegate' => MemoSignatureDelegate::class] as $parameter => $model) {
            Route::bind($parameter, fn () => new $model);
        }
        foreach ($writes as $route) {
            $uri = preg_replace('/\{\w+\}/', '1', str_replace('{memo}', $memo->uuid, $route->uri()));
            $this->call($route->methods()[0], $uri)->assertRedirect()->assertSessionHasErrors('memo');
            $this->json($route->methods()[0], $uri)->assertUnprocessable()->assertJsonValidationErrors('memo');
        }

        // Looking leaves no trace in the officer's name: not opened, not read, nothing offered.
        $page = $this->get(route('ememo.show', $memo))->assertOk()->viewData('page')['props']['memo'];
        $this->assertSame(['print'], array_keys(array_filter($page['can'])));
        $this->get(route('ememo.create'))->assertRedirect(route('ememo.dashboard'));
        $this->get(route('ememo.drafts.edit', $draft))->assertRedirect(route('ememo.show', $draft));
        $this->get(route('ememo.dashboard'))->assertOk();
        $this->assertSame($was, $before());

        // Printing is recorded as the Super Admin's, not the officer's.
        $this->get(route('ememo.print', $memo))->assertOk();
        $entry = $memo->history()->get()->last();
        $this->assertSame([$admin->full_name, "Through Login As, viewing as {$this->commissioner->full_name}"], [$entry->actor_name_snapshot, $entry->metadata['note']]);
    }

    public function test_login_as_sees_the_registry_of_a_records_officer_but_changes_nothing(): void
    {
        $memo = $this->send([$this->sito]);
        $file = SubjectFile::query()->create(['code' => 'ICT/01', 'title' => 'ICT', 'status' => 'open']);
        $list = MemoDisposalList::query()->create(['title' => 'List', 'status' => 'draft']);
        $records = User::factory()->role(Role::Clerk)->create();
        $this->loginAs($records);

        foreach (['index', 'register', 'files.index', 'disposal.index'] as $page) {
            $this->get(route("ememo.registry.{$page}"))->assertOk();
        }
        $this->assertFalse($records->can('registry', Memo::class) || $records->can('fileInRegistry', $memo) || $records->can('approve', $list));
        $this->assertSame(['print'], array_keys(array_filter($this->get(route('ememo.show', $memo))->viewData('page')['props']['memo']['can'])));
        $this->post(route('ememo.registry.file', $memo), ['subject_file_id' => $file->id])->assertSessionHasErrors('memo');
        $this->assertNull($memo->refresh()->folio_number);
    }

    public function test_login_as_cannot_submit_a_memo_or_use_up_the_officers_password_attempts(): void
    {
        $draft = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit]);

        $this->loginAs($this->itoUser);
        foreach ([self::PASSWORD, 'wrong', 'wrong', 'wrong', 'wrong', 'wrong'] as $credential) {
            $this->post(route('ememo.dispatch', $draft), ['credential' => $credential, 'confirm' => '1'])
                ->assertSessionHasErrors('signature')->assertSessionDoesntHaveErrors('credential');
        }
        $this->assertNull($draft->refresh()->reference);

        $this->post(route('impersonation.stop'));
        $this->flushSession();
        $this->signAs($this->itoUser, $draft)->assertSessionHasNoErrors();
        $this->assertNotNull($draft->refresh()->reference);
    }

    public function test_an_officer_uploads_their_specimen_once_and_a_replacement_keeps_old_minutes(): void
    {
        Storage::fake(config('ememo.disk'));
        $this->actingAs($this->sitoUser)->get(route('ememo.my-signature'))->assertOk();

        $this->actingAs($this->sitoUser)->post(route('ememo.my-signature.store'), ['file' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('file');
        $this->actingAs($this->sitoUser)->post(route('ememo.my-signature.store'), ['file' => UploadedFile::fake()->image('signature.png', 400, 120)])
            ->assertSessionHasNoErrors();
        $first = MemoSignature::query()->where('user_id', $this->sitoUser->id)->where('active', true)->sole();
        Storage::disk(config('ememo.disk'))->assertExists($first->path);
        $this->actingAs($this->sitoUser)->get(route('ememo.my-signature.image'))->assertOk()->assertHeader('Content-Type', 'image/png');

        $memo = $this->send([$this->sito, $this->pito]);
        $this->forward($this->sitoUser, $memo);
        $this->actingAs($this->sitoUser)->post(route('ememo.my-signature.store'), ['file' => UploadedFile::fake()->image('new.png', 400, 120)])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, MemoSignature::query()->where('user_id', $this->sitoUser->id)->where('active', true)->count());
        $entry = $memo->endorsements()->sole();
        $this->assertSame($first->id, $entry->signature_id, 'An earlier minute keeps the signature it was signed with.');

        // The minute's signature is served only to people who can open the memo.
        $this->actingAs($this->pitoUser)->get(route('ememo.endorsements.signature', [$memo, $entry]))->assertOk();
        $this->actingAs($this->hrmHead)->get(route('ememo.endorsements.signature', [$memo, $entry]))->assertForbidden();
    }

    public function test_the_printed_memo_has_the_one_line_header_routing_fields_and_signed_minutes(): void
    {
        $memo = $this->send([$this->sito, $this->pito]);
        $this->forward($this->sitoUser, $memo, 'Supported for approval.');
        $this->forward($this->pitoUser, $memo, 'Recommended.');

        $html = $this->actingAs($this->commissioner)->get(route('ememo.print', $memo))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<table class="masthead"[^>]*><tr>\s*<td><img class="crest"[^>]*><\/td>\s*<td class="ministry">Ministry of Education and Sports<\/td>/', $html);
        $this->assertStringContainsString('<hr class="headrule">', $html);
        foreach (['TO:', 'THRU 2:', 'THRU 1:', 'FROM:', 'DATE:', 'REF:', 'SUBJECT:', 'Minutes and comments', 'Supported for approval.', 'Recommended.'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        // The minutes are below the memo body, oldest first.
        $this->assertStringContainsString(e($this->sitoUser->full_name).' – '.MemoShortTitle::for($this->label($this->sito)), $html);
        $order = array_map(fn (string $text) => strpos($html, $text), ['<hr class="headrule">', '<p class="mtype">', 'TO:</th>', '<div class="body">', 'Minutes and comments</h2>']);
        $minutes = substr($html, (int) end($order));
        array_push($order, ...array_map(fn (string $text) => end($order) + strpos($minutes, $text), ['Supported for approval.', 'Recommended.']));
        $this->assertNotContains(false, $order);
        $this->assertSame(collect($order)->sort()->values()->all(), $order);
        $this->assertStringContainsString($memo->reference, $html);

        $pdf = $this->actingAs($this->commissioner)->get(route('ememo.print', $memo).'?format=pdf');
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('Kalam', $pdf->getContent(), 'Comments are in the handwriting font.');
    }

    public function test_minutes_and_thru_comments_follow_the_body_and_mark_the_flow(): void
    {
        $draft = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id, $this->pito->id]]);
        $this->assertStringNotContainsString('Minutes and comments</h2>', $this->actingAs($this->itoUser)->get(route('ememo.print', $draft))->getContent());

        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id, $this->pito->id]]);
        $this->travel(1)->minutes();
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.message', $memo), ['kind' => 'comment', 'body' => 'Prices were checked.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('ememo.actions.message', $memo), ['kind' => 'comment', 'body' => 'Only for the originator.', 'audience' => 'direct', 'direct_position_id' => $this->ito->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->travel(1)->minutes();
        $this->post(route('ememo.actions.endorse', $memo), ['note' => 'Supported.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->travel(1)->minutes();
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for approval.'])->assertSessionHasNoErrors()->assertRedirect();

        // Even the two people in the private message do not see it printed on the memo.
        foreach ([$this->commissioner, $this->itoUser, $this->sitoUser] as $viewer) {
            $page = $this->page($viewer, $memo);
            $this->assertSame([
                ['Thru 1', 'Prices were checked.', 'Comment'],
                ['Thru 1', 'Supported.', 'Forwarded to '.$this->label($this->pito)],
                ['Thru 2', 'Forwarded for approval.', 'Forwarded to '.$this->label($this->cLeit)],
            ], array_map(fn (array $entry) => [$entry['role'], $entry['comment'], $entry['action']['text']], $page['endorsements']));
        }
        $this->assertSame($this->label($this->sito), $page['submitted']['target']);
        $this->assertCount(4, $page['flow']);

        $html = $this->actingAs($this->commissioner)->get(route('ememo.print', $memo))->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Minutes and comments</h2>'), strpos($html, '<div class="body">'));
        $html = substr($html, strpos($html, '<div class="body">'));
        $order = array_map(fn (string $text) => strpos($html, $text), ['<div class="body">', 'Minutes and comments</h2>', e(implode(' → ', $page['flow'])), 'Prices were checked.', 'Supported.', 'Forwarded for approval.', '<div class="footer">']);
        $this->assertNotContains(false, $order);
        $this->assertSame(collect($order)->sort()->values()->all(), $order);
        $this->assertStringNotContainsString('Only for the originator.', $html);
    }

    public function test_each_thru_officer_signs_and_comments_beside_their_name_like_from(): void
    {
        Storage::fake(config('ememo.disk'));
        $this->actingAs($this->sitoUser)->post(route('ememo.my-signature.store'), ['file' => UploadedFile::fake()->image('signature.png', 400, 120)])
            ->assertSessionHasNoErrors();
        $memo = $this->send([$this->sito, $this->pito]);
        $header = fn () => $this->page($this->itoUser, $memo)['address']['thru'];
        // Upwards from FROM: the highest officer is the top line, and Thru 1 the lowest.
        $this->assertSame([
            ['label' => 'THRU 2:', 'officer' => $this->pitoUser->full_name.' – PITO', 'minute' => null],
            ['label' => 'THRU 1:', 'officer' => $this->sitoUser->full_name.' – SITO', 'minute' => null],
        ], $header());

        $this->forward($this->sitoUser, $memo, 'Supported <b>fully</b>.');
        [$second, $first] = $header();
        $this->assertSame([$this->sitoUser->full_name.' – SITO', 'Supported <b>fully</b>.', null], [$first['officer'], $first['minute']['comment'], $second['minute']]);
        $this->assertStringStartsWith('Signed ', $first['minute']['status']);
        $this->assertNotNull($first['minute']['signature_url']);

        $html = $this->actingAs($this->itoUser)->get(route('ememo.print', $memo))->assertOk()->getContent();
        $order = array_map(fn (string $label) => strpos($html, $label.'</th>'), ['TO:', 'THRU 2:', 'THRU 1:', 'FROM:']);
        $this->assertNotContains(false, $order);
        $this->assertSame(collect($order)->sort()->values()->all(), $order);
        $top = substr($html, $order[1], $order[3] - $order[1]);
        $this->assertStringContainsString('<img class="from-sig"', $top);
        $this->assertStringContainsString(e('Supported <b>fully</b>.'), $top);
        $this->assertStringContainsString(e($this->pitoUser->full_name).' – PITO', $top);
        $this->assertStringContainsString(e('Supported <b>fully</b>.'), substr($html, strpos($html, 'Minutes and comments</h2>')), 'The minutes below stay as they were.');
        $this->get(route('ememo.print', $memo).'?format=pdf')->assertOk();
    }

    public function test_an_old_signature_never_stands_beside_revised_text_it_must_still_pass(): void
    {
        $memo = $this->send([$this->sito, $this->pito]);
        $this->forward($this->sitoUser, $memo, 'Supported.');
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.return', $memo), ['reason' => 'Add the cost.', 'to' => 'originator'])->assertSessionHasNoErrors();
        // Thru 1 first.
        $header = fn () => array_column(array_reverse($this->page($this->itoUser, $memo)['address']['thru']), 'minute');
        $this->assertSame('Add the cost.', $header()[1]['comment']);
        $this->assertStringStartsWith('Returned ', $header()[1]['status']);

        $this->signAs($this->itoUser, $memo->refresh())->assertSessionHasNoErrors();
        $this->assertSame(2, (int) $memo->refresh()->version);
        // It resumes at the officer who returned it: the first officer's signature says which version it was for.
        $this->assertStringEndsWith('(version 1)', $header()[0]['status']);
        $this->assertNull($header()[1]);

        $this->forward($this->pitoUser, $memo, 'Now complete.');
        $this->assertSame('Now complete.', $header()[1]['comment']);
        $this->assertStringNotContainsString('version', $header()[1]['status']);
    }

    public function test_a_thru_comment_from_before_minutes_were_signed_is_still_shown(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id, $this->pito->id]]);
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Written before.'])->assertSessionHasNoErrors()->assertRedirect();
        // As on a memo endorsed before signed minutes existed: only the history holds it.
        DB::table('memo_endorsements')->where('memo_id', $memo->id)->delete();
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Written after.'])->assertSessionHasNoErrors()->assertRedirect();

        $top = $this->page($this->commissioner, $memo)['address']['thru'][1]['minute'];
        $this->assertSame(['Written before.', null], [$top['comment'], $top['signature_url']]);
        $this->assertStringStartsWith('Forwarded ', $top['status']);
        $entries = $this->page($this->commissioner, $memo)['endorsements'];
        $this->assertSame([
            ['history', 'Thru 1', $this->sitoUser->full_name, 'Written before.', 'Forwarded to '.$this->label($this->pito)],
            ['minute', 'Thru 2', $this->pitoUser->full_name, 'Written after.', 'Forwarded to '.$this->label($this->cLeit)],
        ], array_map(fn (array $entry) => [$entry['source'], $entry['role'], $entry['name'], $entry['comment'], $entry['action']['text']], $entries));
        $this->assertNull($entries[0]['signature_url']);
        $this->assertSame('Signature not recorded', $entries[0]['signature_note']);
    }

    public function test_history_lists_only_the_key_actions(): void
    {
        $memo = $this->send([$this->sito]);
        $this->page($this->sitoUser, $memo);
        $this->get(route('ememo.print', $memo))->assertOk();
        $this->post(route('ememo.actions.message', $memo), ['kind' => 'comment', 'body' => 'Prices were checked.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->forward($this->sitoUser, $memo);

        $this->assertSame(['Created', 'Submitted', 'Comment', 'Forwarded'], array_column($this->page($this->commissioner, $memo)['history'], 'event'));
        // The full record is kept for audit.
        $recorded = $memo->history()->pluck('event')->map(fn ($event) => $event->value);
        foreach (['signed', 'opened', 'printed'] as $event) {
            $this->assertContains($event, $recorded);
        }
    }
}
