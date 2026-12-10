<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoMessage;
use App\Models\Notification;
use App\Models\PrincipalDelegate;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoShortTitle;
use App\Services\EMemo\Signing\MemoSigningCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/**
 * Staff who sign in themselves but hold no office (the system administrator,
 * secretaries, officers not yet appointed) write memos as themselves, and
 * take them through every step an office would.
 */
class MemoPersonalOriginTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
        Storage::fake(config('ememo.disk', 'local'));
    }

    private function person(Role $role = Role::Officer, string $title = 'Systems Administrator', array $attributes = []): User
    {
        $user = User::factory()->role($role)->create(['title' => $title, 'organizational_unit_id' => $this->leit->id, 'department_id' => $this->leit->department_id, ...$attributes]);
        $this->specimen($user);

        return $user;
    }

    /** @return array<string, mixed> */
    private function fields(array $to, array $overrides = []): array
    {
        return $this->payload($this->ito, $to, ['from_position_id' => null, ...$overrides]);
    }

    private function draft(User $user, array $to, array $overrides = []): Memo
    {
        $uuid = $this->actingAs($user)->postJson(route('ememo.drafts.store'), $this->fields($to, $overrides))->assertOk()->json('uuid');

        return Memo::query()->where('uuid', $uuid)->firstOrFail();
    }

    private function submit(User $user, array $to, array $overrides = []): Memo
    {
        $memo = $this->draft($user, $to, $overrides);
        $this->signAs($user, $memo)->assertRedirect(route('ememo.show', $memo))->assertSessionHasNoErrors();

        return $memo->refresh();
    }

    private function act(User $user, string $route, Memo $memo, array $data = []): void
    {
        $this->travel(5)->minutes();
        $this->actingAs($user)->post(route("ememo.{$route}", $memo), $data)->assertSessionHasNoErrors()->assertRedirect();
        $memo->refresh();
    }

    /** @return list<string> */
    private function folder(User $user, string $folder): array
    {
        return collect($this->actingAs($user)->get(route('ememo.folders.show', $folder))->assertOk()->viewData('page')['props']['rows'])->pluck('uuid')->all();
    }

    /** @return array<string, mixed> */
    private function page(User $user, Memo $memo): array
    {
        return $this->actingAs($user)->get(route('ememo.show', $memo))->assertOk()->viewData('page')['props']['memo'];
    }

    private function alerted(User $user, string $type): bool
    {
        return Notification::query()->where('user_id', $user->id)->where('type', "memo_{$type}")->exists();
    }

    /** @return array<string, array{0: Role, 1: string}> */
    public static function people(): array
    {
        return [
            'system administrator' => [Role::Sysadmin, 'Systems Administrator'],
            'permanent secretary' => [Role::Ps, 'Permanent Secretary'],
            'secretary' => [Role::Secretary, 'Personal Secretary'],
            'records clerk' => [Role::Clerk, 'Records Officer'],
            'commissioner' => [Role::Commissioner, 'Commissioner'],
            'officer' => [Role::Officer, 'Education Officer'],
        ];
    }

    #[DataProvider('people')]
    public function test_every_role_without_an_office_writes_sends_and_receives_a_memo(Role $role, string $title): void
    {
        $person = $this->person($role, $title);

        $this->actingAs($person)->get(route('ememo.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canCompose', true)->where('ememoRail.canCompose', true));
        $this->actingAs($person)->get(route('ememo.create'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('options.from', [])->where('author.name', $person->full_name)->where('author.role', MemoShortTitle::for($title)));

        $memo = $this->draft($person, [$this->cHrm], ['thru' => [$this->pito->id]]);
        $this->assertSame([$memo->uuid], $this->folder($person, 'drafts'));
        $this->assertTrue($this->page($person, $memo)['can']['dispatch']);
        $this->assertFalse($person->can('sendForReview', $memo));
        // Saving again (as autosave does) keeps it theirs.
        $this->actingAs($person)->putJson(route('ememo.drafts.update', $memo), $this->fields([$this->cHrm], ['thru' => [$this->pito->id], 'lock_version' => $memo->lock_version]))->assertOk();

        $this->signAs($person, $memo)->assertRedirect(route('ememo.show', $memo))->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertSame(MemoStatus::AtThru, $memo->status);
        $this->assertNull($memo->origin_position_id);
        $this->assertStringContainsString('LEIT', $memo->reference);
        $this->assertSame("{$person->full_name} – ".MemoShortTitle::for($title), $this->page($this->pitoUser, $memo)['address']['from']);
        $this->assertSame([], $this->folder($person, 'drafts'));
        $this->assertSame([$memo->uuid], $this->folder($person, 'sent'));

        $this->act($this->pitoUser, 'actions.endorse', $memo, ['note' => 'Recommended.']);
        $this->act($this->hrmHead, 'actions.close', $memo, ['note' => 'Noted.']);
        $this->assertSame(MemoStatus::ClosedReturned, $memo->status);
        $this->assertTrue($this->alerted($person, 'closed'));
        $this->assertSame([$memo->uuid], $this->folder($person, 'inbox'));
        $this->assertTrue($this->page($person, $memo)['can']['receive']);

        $this->act($person, 'actions.receive', $memo);
        $this->assertSame(MemoStatus::Closed, $memo->status);
        $this->assertSame($title, $memo->endorsements()->reorder('sequence', 'desc')->first()->officer_title);
        $this->actingAs($person)->get(route('ememo.print', $memo))->assertOk();
    }

    public function test_a_returned_memo_is_revised_and_a_recalled_one_is_copied_by_its_writer(): void
    {
        $person = $this->person();
        $memo = $this->submit($person, [$this->cHrm], ['thru' => [$this->pito->id]]);
        $this->act($this->pitoUser, 'actions.return', $memo, ['reason' => 'Add the quantities.']);
        $this->assertSame([$memo->uuid], $this->folder($person, 'inbox'));
        $this->actingAs($person)->get(route('ememo.drafts.edit', $memo))->assertOk();
        $this->actingAs($person)->putJson(route('ememo.drafts.update', $memo), $this->fields([$this->cHrm], ['body_html' => '<p>Two units.</p>', 'lock_version' => $memo->lock_version]))->assertOk();
        $this->signAs($person, $memo->refresh())->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::AtThru, $memo->refresh()->status);
        $this->assertSame(2, (int) $memo->version);

        $recalled = $this->submit($person, [$this->cHrm]);
        $this->act($person, 'actions.recall', $recalled, ['reason' => 'Wrong addressee.']);
        $this->act($person, 'actions.copy', $recalled);
        $copy = Memo::query()->where('parent_memo_id', $recalled->id)->sole();
        $this->signAs($person, $copy)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($copy->refresh()->isDispatched());
    }

    public function test_the_writer_answers_clarification_on_their_own_clock(): void
    {
        $person = $this->person();
        $memo = $this->submit($person, [$this->cHrm], ['thru' => [$this->pito->id]]);
        $this->act($this->pitoUser, 'clarification.store', $memo, ['target' => 'originator', 'question' => 'How many?']);

        $clock = MemoClock::query()->where('memo_id', $memo->id)->where('kind', MemoClockKind::Clarification->value)->sole();
        $this->assertSame($person->id, $clock->user_id);
        $this->assertTrue($this->alerted($person, 'clarification'));
        $this->assertSame([$memo->uuid], $this->folder($person, 'inbox'));
        $this->assertSame([$memo->uuid], $this->folder($person, 'pending'));

        $this->act($person, 'clarification.reply', $memo, ['reply' => 'Two.']);
        $this->assertSame(MemoStatus::AtThru, $memo->status);
    }

    public function test_the_writer_sees_the_answer_to_a_question_they_ask_in_the_thread(): void
    {
        $person = $this->person();
        $memo = $this->submit($person, [$this->cHrm, $this->cLeit]);
        $this->act($person, 'actions.message', $memo, ['kind' => 'query', 'audience' => 'direct', 'direct_position_id' => $this->cHrm->id, 'body' => 'When will this be decided?']);
        $query = MemoMessage::query()->sole();
        $this->act($this->hrmHead, 'actions.message', $memo, ['kind' => 'response', 'answers_message_id' => $query->id, 'body' => 'On Friday.']);

        $bodies = fn (User $user) => json_encode($this->page($user, $memo));
        $this->assertStringContainsString('On Friday.', $bodies($person));
        $this->assertStringNotContainsString('On Friday.', $bodies($this->commissioner), 'the exchange stays between the two of them');
    }

    public function test_the_writer_follows_and_closes_their_own_circular(): void
    {
        $person = $this->person();
        $memo = $this->submit($person, [$this->cHrm, $this->pito], ['type' => 'circular']);
        $this->actingAs($person)->get(route('ememo.circulars.coverage', $memo))->assertOk();
        $this->act($this->hrmHead, 'actions.acknowledge', $memo);
        $this->act($this->pitoUser, 'actions.acknowledge', $memo);
        $this->act($person, 'actions.close', $memo);
        $this->assertSame(MemoStatus::Closed, $memo->status);
        $this->assertTrue($person->can('reopen', $memo));
    }

    public function test_nobody_else_signs_receives_or_edits_a_personal_memo(): void
    {
        $person = $this->person();
        $colleague = $this->person(title: 'Systems Administrator');
        $memo = $this->draft($person, [$this->cHrm]);
        foreach ([$colleague, $this->commissioner] as $other) {
            $this->signAs($other, $memo)->assertForbidden();
            $this->actingAs($other)->get(route('ememo.show', $memo))->assertForbidden();
            $this->actingAs($other)->get(route('ememo.drafts.edit', $memo))->assertForbidden();
        }
        $this->signAs($person, $memo)->assertRedirect();
        $this->act($this->hrmHead, 'actions.close', $memo, ['note' => 'Noted.']);
        $this->actingAs($colleague)->post(route('ememo.actions.receive', $memo))->assertForbidden();
        $this->actingAs($colleague)->post(route('ememo.actions.recall', $memo), ['reason' => 'x'])->assertForbidden();
    }

    public function test_a_delegate_writes_for_a_principal_who_holds_no_office(): void
    {
        $principal = $this->person(Role::Ps, 'Permanent Secretary');
        $pa = $this->person(Role::Secretary, 'Personal Assistant');
        PrincipalDelegate::query()->create(['principal_user_id' => $principal->id, 'delegate_user_id' => $pa->id, 'active' => true, 'starts_on' => today(), 'memo_scopes' => ['view', 'draft', 'dispatch_for']]);

        $this->actingAs($pa)->post(route('acting-for.start', $principal))->assertRedirect();
        $uuid = $this->postJson(route('ememo.drafts.store'), $this->fields([$this->cHrm]))->assertOk()->json('uuid');
        $memo = Memo::query()->where('uuid', $uuid)->firstOrFail();
        $this->post(route('ememo.dispatch', $memo), ['credential' => app(MemoSigningCodes::class)->issue($pa, $memo), 'confirm' => '1'])->assertSessionHasNoErrors()->assertRedirect();
        $memo->refresh();
        $this->assertSame($principal->full_name, $memo->originator_name);
        $this->assertSame('Permanent Secretary', $memo->originator_rank);
        $this->assertSame($principal->id, $memo->signed_for_user_id);
        $this->post(route('acting-for.stop'));

        $this->act($this->hrmHead, 'actions.close', $memo, ['note' => 'Noted.']);
        $this->assertTrue($this->alerted($principal, 'closed'));
        $this->assertSame([$memo->uuid], $this->folder($principal, 'inbox'));
    }

    public function test_a_draft_follows_its_writer_when_they_lose_or_gain_an_office(): void
    {
        $memo = $this->draftAs($this->itoUser, $this->ito, [$this->cHrm]);
        UserPosition::query()->where('user_id', $this->itoUser->id)->update(['active' => false, 'ends_at' => now()->subDay()]);
        app(MemoActorResolver::class)->flush();
        $this->actingAs($this->itoUser)->putJson(route('ememo.drafts.update', $memo), $this->fields([$this->cHrm], ['lock_version' => $memo->lock_version]))->assertOk();
        $this->assertNull($memo->refresh()->signatory_position_id);
        $this->assertTrue($this->itoUser->can('dispatch', $memo));

        $this->holder($this->pito, $this->itoUser);
        // Tests keep one controller between requests; a real request starts with a fresh one.
        app('router')->getRoutes()->getByName('ememo.drafts.update')->flushController();
        $this->actingAs($this->itoUser)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->pito, [$this->cHrm], ['lock_version' => $memo->lock_version]))->assertOk();
        $this->assertSame($this->pito->id, $memo->refresh()->origin_position_id);
        $this->assertSame(1, $memo->parties()->where('role', 'from')->where('position_id', $this->pito->id)->count());
    }
}
