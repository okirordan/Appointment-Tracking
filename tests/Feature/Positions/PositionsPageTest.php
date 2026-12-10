<?php

namespace Tests\Feature\Positions;

use App\Enums\Role;
use App\Models\AnnotationTitle;
use App\Models\AuditLog;
use App\Models\MailRecord;
use App\Models\Position;
use App\Models\RecipientAlias;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\CoverageGapDetector;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoNotifier;
use App\Services\Mail\RecipientSearchService;
use App\Services\Mail\SharedTitleDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Positions & Titles: one page for posts, titles, abbreviations and who holds them. */
class PositionsPageTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        $this->admin = User::factory()->role(Role::Sysadmin)->create();
        foreach ([[$this->itoUser, $this->ito], [$this->pitoUser, $this->pito], [$this->ac, $this->acIct], [$this->commissioner, $this->cLeit], [$this->hrmHead, $this->cHrm]] as [$user, $post]) {
            $user->forceFill(['title' => $post->title, 'organizational_unit_id' => $post->organizational_unit_id, 'department_id' => $post->organizationalUnit->department_id])->save();
        }
    }

    public function test_only_administrators_open_the_page(): void
    {
        $this->actingAs($this->commissioner)->get(route('admin.positions.index'))->assertForbidden();
        $this->actingAs($this->commissioner)->post(route('admin.positions.toggle', $this->ito))->assertForbidden();
        foreach (['positions', 'staff', 'titles', 'words'] as $tab) {
            $this->actingAs($this->admin)->get(route('admin.positions.index', ['tab' => $tab]))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('admin/positions/index')->where('tab', $tab)->has('rows.data')->has('counts.vacant'));
        }
        $this->actingAs($this->admin)->get(route('admin.positions.show', $this->ito))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/positions/show')->where('appointments.0.name', $this->itoUser->full_name));
    }

    public function test_the_list_shows_vacancies_conflicts_and_missing_abbreviations(): void
    {
        $vacant = $this->position($this->leit, 'Librarian', 60);
        $this->cLeit->update(['capacity' => 1, 'abbreviation' => 'C/LEIT']);
        $second = $this->holder($this->cLeit);
        $this->holder($vacant, $this->itoUser, acting: true);

        $ids = fn (string $filter) => collect($this->actingAs($this->admin)->get(route('admin.positions.index', ['filter' => $filter]))->viewData('page')['props']['rows']['data'])->pluck('id');
        $this->assertTrue($ids('vacant')->contains($vacant->id));
        $this->assertFalse($ids('vacant')->contains($this->ito->id));
        $this->assertSame([$this->cLeit->id], $ids('conflict')->all());
        $this->assertFalse($ids('missing')->contains($this->cLeit->id));

        $this->actingAs($this->admin)->get(route('admin.positions.index', ['q' => $second->full_name]))
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.0.id', $this->cLeit->id)->where('rows.data.0.conflict', true));
    }

    public function test_a_post_is_created_and_filled(): void
    {
        $this->actingAs($this->admin)->post(route('admin.positions.store'), $this->fields(['title' => 'Senior IT Officer', 'abbreviation' => 'SITO', 'hierarchy_level' => 50]))->assertSessionHasNoErrors();
        $post = Position::query()->where('abbreviation', 'SITO')->sole();
        $this->actingAs($this->itoUser)->getJson(route('ememo.offices.search', ['q' => 'SITO']))->assertOk()->assertJsonPath('data.0.id', $post->id)->assertJsonPath('data.0.label', 'SITO');

        $this->assign($post, $this->itoUser)->assertSessionHasNoErrors();
        $this->assertSame('Senior IT Officer', $this->itoUser->refresh()->title);
        $this->assertSame(0, UserPosition::query()->current()->where('position_id', $this->ito->id)->count());
        $found = app(RecipientSearchService::class)->search($this->commissioner, 'SITO');
        $this->assertContains($this->itoUser->id, array_column($found, 'id'));

        $this->actingAs($this->admin)->post(route('admin.positions.store'), $this->fields(['title' => 'Senior Information Technology Officer', 'hierarchy_level' => 50]))->assertSessionHasErrors('title');
    }

    public function test_a_post_never_carries_administrator_access(): void
    {
        $role = $this->admin->permissionRole()->id;
        $this->actingAs($this->admin)->post(route('admin.positions.store'), $this->fields(['role_id' => $role]))->assertSessionHasErrors('role_id');
    }

    public function test_editing_a_post_updates_its_holder_and_the_words_mail_uses(): void
    {
        $this->save($this->pito, ['abbreviation' => 'PITO'])->assertSessionHasNoErrors();
        $alias = RecipientAlias::query()->where('target_type', Position::class)->where('target_id', $this->pito->id)->sole();
        $title = $alias->annotationTitle;
        $this->assertSame(['PITO', 'PITO', 'Principal IT Officer'], [$alias->alias, $title->shorthand, $title->full_title]);

        $this->save($this->pito, ['title' => 'Principal ICT Officer', 'abbreviation' => 'P/ICT'])->assertSessionHasNoErrors();
        $this->assertSame('Principal ICT Officer', $this->pitoUser->refresh()->title);
        $this->assertSame('P/ICT', $alias->refresh()->alias);
        $this->assertSame(['P/ICT', 'Principal ICT Officer'], [$title->refresh()->shorthand, $title->full_title]);
        $this->assertTrue(AuditLog::query()->where('target_type', 'Position')->where('target_id', $this->pito->id)->exists());

        $this->save($this->pito, ['abbreviation' => null])->assertSessionHasNoErrors();
        $this->assertFalse($alias->refresh()->active);
    }

    public function test_an_abbreviation_of_another_grade_needs_confirming(): void
    {
        $this->save($this->pito, ['abbreviation' => 'PITO']);
        $this->save($this->ito, ['abbreviation' => 'PITO'])->assertSessionHasErrors('confirm');
        $this->assertNull($this->ito->refresh()->abbreviation);
        $this->save($this->ito, ['abbreviation' => 'PITO', 'confirmed' => true])->assertSessionHasNoErrors();
        $this->assertSame('PITO', $this->ito->refresh()->abbreviation);

        // The same grade in another office shares its abbreviation freely.
        $other = $this->position($this->cHrm->organizationalUnit, 'Principal IT Officer', 40);
        $this->save($this->ito, ['abbreviation' => 'ITO']);
        $this->save($other, ['abbreviation' => 'PITO'])->assertSessionHasNoErrors();
    }

    public function test_titles_cannot_change_until_old_letters_have_stored_theirs(): void
    {
        $mail = MailRecord::factory()->create();
        DB::table('mail_records')->where('id', $mail->id)->update(['display_labels' => null]);

        $this->save($this->pito, ['title' => 'Renamed'])->assertSessionHasErrors('position');
        $this->save($this->pito, ['capacity' => 2])->assertSessionHasNoErrors();
    }

    public function test_a_change_of_access_or_a_second_holder_is_shown_before_saving(): void
    {
        $this->cHrm->update(['capacity' => 1]);
        $this->assign($this->cHrm, $this->itoUser)->assertSessionHasErrors('confirm');
        $message = session('errors')->first('confirm');
        $this->assertStringContainsString('changes from', $message);
        $this->assertStringContainsString($this->hrmHead->full_name, $message);
        $this->assertSame(Role::Officer, $this->itoUser->refresh()->role);

        $this->assign($this->cHrm, $this->itoUser, ['confirmed' => true])->assertSessionHasNoErrors();
        $this->assertSame(Role::Commissioner, $this->itoUser->refresh()->role);

        $this->actingAs($this->admin)->post(route('admin.users.store'), [
            'full_name' => 'Another Head', 'username' => 'ahead', 'role_id' => $this->cHrm->role_id,
            'organizational_unit_id' => $this->cHrm->organizational_unit_id, 'position_id' => $this->cHrm->id,
        ])->assertSessionHasErrors('position_id');
    }

    public function test_an_appointment_can_be_planned_cancelled_and_ended(): void
    {
        $this->assign($this->pito, $this->itoUser, ['effective_date' => now()->addWeek()->toDateString(), 'confirmed' => true])->assertSessionHasNoErrors();
        $planned = UserPosition::query()->where('awaiting_start', true)->sole();
        $this->actingAs($this->admin)->get(route('admin.positions.show', $this->pito))
            ->assertInertia(fn (Assert $page) => $page->where('appointments', fn ($rows) => collect($rows)->contains('state', 'planned')));
        $this->actingAs($this->admin)->post(route('admin.appointments.end', $planned), ['reason' => 'Deferred'])->assertSessionHasNoErrors();
        $this->assertFalse($planned->refresh()->active);

        $held = $this->itoUser->currentPositionAssignment()->firstOrFail();
        $this->actingAs($this->admin)->post(route('admin.appointments.end', $held), ['reason' => 'Retired'])->assertSessionHasNoErrors();
        $this->assertSame(0, UserPosition::query()->current()->where('position_id', $this->ito->id)->count());
        $this->actingAs($this->admin)->get(route('admin.positions.index', ['tab' => 'staff']))
            ->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)->firstWhere('id', $this->itoUser->id)['suggestions'][0]['id'] === $this->ito->id));
    }

    public function test_a_post_in_use_cannot_be_deactivated(): void
    {
        $this->acIct->update(['supervisor_position_id' => $this->cLeit->id]);
        $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->pito->id]]);
        $this->actingAs($this->admin)->post(route('admin.positions.toggle', $this->cLeit))->assertSessionHasErrors('position');
        $message = session('errors')->first('position');
        foreach ([$this->commissioner->full_name, 'report to it', 'open memo'] as $part) {
            $this->assertStringContainsString($part, $message);
        }

        $empty = $this->position($this->leit, 'Librarian', 60);
        $this->actingAs($this->admin)->post(route('admin.positions.toggle', $empty))->assertSessionHasNoErrors();
        $this->assertFalse($empty->refresh()->active);
    }

    public function test_merging_moves_people_memos_and_reporting_lines_and_keeps_the_old_row(): void
    {
        $keep = $this->position($this->leit, 'Principal Information Officer', 40);
        $keep->update(['supervisor_position_id' => $this->pito->id]);
        $this->ito->update(['supervisor_position_id' => $this->pito->id]);
        $this->pito->update(['supervisor_position_id' => $this->cLeit->id]);
        $this->save($this->pito, ['abbreviation' => 'PITO']);
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->pito->id]]);

        $this->actingAs($this->admin)->post(route('admin.positions.merge', $this->pito), ['into_position_id' => $keep->id, 'reason' => 'Same post'])->assertSessionHasNoErrors();

        $keep->refresh();
        $this->pito->refresh();
        $this->assertSame([$keep->id, false], [$this->pito->merged_into_position_id, $this->pito->active]);
        $this->assertSame([$this->cLeit->id, 'PITO'], [$keep->supervisor_position_id, $keep->abbreviation]);
        $this->assertSame($keep->id, $this->ito->refresh()->supervisor_position_id);
        $this->assertSame($keep->id, $this->pitoUser->currentPositionAssignment()->first()->position_id);
        $this->assertTrue(UserPosition::query()->where('position_id', $this->pito->id)->where('user_id', $this->pitoUser->id)->exists(), 'The old appointment stays on record.');

        app(MemoActorResolver::class)->flush();
        $this->assertTrue(app(MemoActorResolver::class)->for($this->pitoUser->fresh())->holds($this->pito->id));
        $this->assertSame([$this->pitoUser->id], app(MemoNotifier::class)->holdersOf([$this->pito->id])->pluck('id')->all());
        $this->assertSame([], app(CoverageGapDetector::class)->gaps());
        $this->actingAs($this->pitoUser->fresh())->post(route('ememo.actions.endorse', $memo), ['note' => 'Supported.'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post(route('admin.positions.toggle', $this->pito))->assertSessionHasErrors('position');
        $this->actingAs($this->admin)->post(route('admin.positions.merge', $this->psOffice), ['into_position_id' => $keep->id, 'reason' => 'x'])->assertSessionHasErrors('into_position_id');
    }

    public function test_mail_titles_are_matched_to_a_post_or_kept_as_labels(): void
    {
        $post = AnnotationTitle::query()->create(['shorthand' => 'PRIN/IT', 'full_title' => 'Principal Information Technology Officer', 'active' => true]);
        $label = AnnotationTitle::query()->create(['shorthand' => 'GATE/1', 'full_title' => 'Front Gate Desk', 'active' => true]);
        $this->actingAs($this->admin)->get(route('admin.positions.index', ['tab' => 'titles', 'q' => 'PRIN']))
            ->assertInertia(fn (Assert $page) => $page->where('rows.data.0.suggestions.0.id', $this->pito->id));

        $this->actingAs($this->admin)->post(route('admin.annotation-titles.match', $post), ['position_id' => $this->pito->id, 'mail_label' => false])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('admin.annotation-titles.match', $label), ['mail_label' => true])->assertSessionHasNoErrors();
        $this->assertSame($this->pito->id, $post->refresh()->position_id);
        $this->assertTrue($label->refresh()->mail_label);
        $this->actingAs($this->admin)->get(route('admin.positions.index', ['tab' => 'titles']))
            ->assertInertia(fn (Assert $page) => $page->where('rows.data', fn ($rows) => collect($rows)->pluck('id')->intersect([$post->id, $label->id])->isEmpty()));
    }

    public function test_search_words_belong_to_posts_and_never_replace_the_abbreviation(): void
    {
        $word = fn (array $data) => $this->actingAs($this->admin)->post(route('admin.recipient-aliases.store'), $data);
        $word(['alias' => 'IT BOSS', 'target_type' => 'position', 'target_id' => $this->pito->id])->assertSessionHasErrors('target_id');
        $this->save($this->pito, ['abbreviation' => 'PITO']);
        $word(['alias' => 'IT BOSS', 'target_type' => 'position', 'target_id' => $this->pito->id])->assertSessionHasNoErrors();
        $own = RecipientAlias::query()->where('alias', 'PITO')->sole();
        $this->actingAs($this->admin)->post(route('admin.recipient-aliases.toggle', $own))->assertSessionHasErrors('alias');

        $person = RecipientAlias::query()->create(['alias' => 'SITO', 'target_type' => User::class, 'target_id' => $this->pitoUser->id, 'active' => true]);
        app(SharedTitleDirectory::class)->link($person);
        $this->actingAs($this->admin)->get(route('admin.positions.index', ['tab' => 'words']))->assertInertia(fn (Assert $page) => $page
            ->where('rows.data', fn ($rows) => collect($rows)->pluck('alias')->intersect(['PITO', 'IT BOSS', 'SITO'])->values()->all() === ['IT BOSS', 'SITO']
                && collect($rows)->firstWhere('alias', 'SITO')['post']['id'] === $this->pito->id));
    }

    /** @return array<string, mixed> */
    private function fields(array $overrides = []): array
    {
        return [
            'title' => 'Librarian', 'official_title' => null, 'abbreviation' => null, 'organizational_unit_id' => $this->leit->id,
            'role_id' => $this->ito->role_id, 'supervisor_position_id' => null, 'hierarchy_level' => 60, 'is_head' => false, 'capacity' => null,
            ...$overrides,
        ];
    }

    private function save(Position $position, array $changes)
    {
        $current = $position->refresh()->only(array_keys($this->fields()));

        return $this->actingAs($this->admin)->put(route('admin.positions.update', $position), [...$current, ...$changes]);
    }

    private function assign(Position $position, User $officer, array $overrides = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.positions.assign', $position), [
            'user_id' => $officer->id, 'effective_date' => now()->toDateString(), 'reason' => 'Posting instruction', ...$overrides,
        ]);
    }
}
