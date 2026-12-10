<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\Position;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/**
 * The memo workflow as specified: the originator writes, the memo moves up
 * the chain of Thru officers they chose, in their order, to the addressee.
 * Any officer forwards it or returns it to the originator, who revises and
 * resubmits; DATE and REF are issued once, on first submission.
 */
class MemoChainTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private Position $sito;

    private User $sitoUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offices();
        $this->sito = $this->position($this->leit, 'Senior IT Officer', 50);
        $this->sitoUser = $this->holder($this->sito);
    }

    /** Musa (IT Officer) to the Commissioner, through the chain he chose. */
    private function send(array $thru): Memo
    {
        return $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => array_map(fn (Position $p) => $p->id, $thru)]);
    }

    private function current(Memo $memo): ?int
    {
        return $memo->parties()->where('role', MemoPartyRole::Thru->value)->where('state', MemoPartyState::Current->value)->value('position_id');
    }

    /** @return array<string, mixed> */
    private function page(User $user, Memo $memo): array
    {
        return $this->actingAs($user)->get(route('ememo.show', $memo))->assertOk()->viewData('page')['props']['memo'];
    }

    public function test_three_through_officers_are_shown_in_order_and_the_memo_climbs_them_one_by_one(): void
    {
        $memo = $this->send([$this->sito, $this->pito, $this->acIct]);
        $page = $this->page($this->itoUser, $memo);

        $this->assertCount(1, $page['address']['to']);
        $this->assertStringStartsWith($this->commissioner->full_name.' – ', $page['address']['to'][0]);
        // Upwards: the most senior officer is the top line.
        $this->assertSame([
            ['THRU 3:', $this->ac->full_name.' – AC/ICT'],
            ['THRU 2:', $this->pitoUser->full_name.' – PITO'],
            ['THRU 1:', $this->sitoUser->full_name.' – SITO'],
        ], array_map(fn (array $line) => [$line['label'], $line['officer']], $page['address']['thru']));
        // FROM is the originator, never a Thru officer or the addressee.
        $this->assertSame(['name' => $this->itoUser->full_name, 'role' => 'ITO'], $page['address']['from_parts']);
        $this->assertSame("{$this->itoUser->full_name} – ITO", $page['address']['from']);

        // No approval is waited on: the memo is with SITO first, and only SITO can act.
        $this->assertSame(MemoStatus::AtThru, $memo->status);
        $this->assertSame($this->sito->id, $this->current($memo));
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.endorse', $memo))->assertForbidden();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.endorse', $memo))->assertForbidden();

        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Recommended.'])->assertSessionHasNoErrors();
        $this->assertSame($this->pito->id, $this->current($memo->refresh()));
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for your consideration.'])->assertSessionHasNoErrors();
        $this->assertSame($this->acIct->id, $this->current($memo->refresh()));
        $this->actingAs($this->ac)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for your consideration.'])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::WithHolder, $memo->refresh()->status);
        $this->assertSame(MemoPartyState::Current, $memo->parties()->where('role', MemoPartyRole::To->value)->firstOrFail()->state);

        // The audit trail names each officer's post and the version.
        $forwarded = MemoHistoryEntry::query()->where('memo_id', $memo->id)->where('event', MemoEventType::Endorsed->value)->orderBy('sequence')->first();
        $this->assertSame('Senior IT Officer', $forwarded->metadata['post']);
        $this->assertSame(1, $forwarded->metadata['version']);
        $this->assertSame('Recommended.', $forwarded->metadata['note']);
        $trail = collect($this->page($this->commissioner, $memo)['history']);
        $this->assertSame(['Created', 'Submitted', 'Forwarded', 'Forwarded', 'Forwarded'], $trail->pluck('event')->reject(fn ($e) => in_array($e, ['Signed', 'Opened'], true))->values()->all());
        $this->assertSame('IT Officer', $trail->firstWhere('event', 'Submitted')['post']);
    }

    public function test_no_thru_line_without_through_officers_and_skipped_levels_are_simply_not_visited(): void
    {
        $direct = $this->send([]);
        $this->assertSame([], $this->page($this->itoUser, $direct)['address']['thru']);
        $this->assertSame(MemoStatus::WithHolder, $direct->status);

        // SITO → Assistant Commissioner, leaving PITO out.
        $memo = $this->send([$this->sito, $this->acIct]);
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for your consideration.'])->assertSessionHasNoErrors();
        $this->assertSame($this->acIct->id, $this->current($memo->refresh()));
        $this->assertFalse($this->pitoUser->can('view', $memo), 'An officer not named in the chain does not see the memo.');
    }

    public function test_a_draft_has_no_date_or_reference_until_the_originator_submits(): void
    {
        $memo = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id]]);
        $page = $this->page($this->itoUser, $memo);
        $this->assertNull($page['date']);
        $this->assertNull($page['reference']);
        $this->assertSame(0, $page['version']);
        $this->assertSame($this->itoUser->full_name, $page['address']['from_parts']['name']);

        $this->signAs($this->itoUser, $memo)->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertNotNull($memo->reference);
        $this->assertSame('9 December 2026', $this->page($this->itoUser, $memo)['date']);
        $this->assertSame(1, $memo->version);
    }

    public function test_a_return_lands_with_the_originator_who_resubmits_with_the_same_date_and_reference(): void
    {
        $memo = $this->send([$this->sito, $this->pito, $this->acIct]);
        $reference = $memo->reference;
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for your consideration.'])->assertSessionHasNoErrors();

        // PITO returns it: a reason is required, and it goes straight to the originator.
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.return', $memo), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.return', $memo), ['reason' => 'More information required: add the costs.'])->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertSame(MemoStatus::Returned, $memo->status);
        $this->assertTrue($this->itoUser->can('update', $memo));
        $this->assertFalse($this->sitoUser->can('update', $memo));
        $returned = MemoHistoryEntry::query()->where('memo_id', $memo->id)->where('event', MemoEventType::Returned->value)->sole();
        $this->assertSame('More information required: add the costs.', $returned->metadata['reason']);
        $this->assertSame('Principal IT Officer', $returned->metadata['post']);

        // The originator revises the text; the route stays as submitted.
        $this->actingAs($this->itoUser)->putJson(route('ememo.drafts.update', $memo), $this->payload($this->ito, [$this->cHrm], [
            'body_html' => '<p>Revised: two systems at UGX 4m each.</p>', 'lock_version' => $memo->lock_version,
        ]))->assertOk();
        $memo->refresh();
        $this->assertSame([$this->cLeit->id], $memo->parties()->where('role', MemoPartyRole::To->value)->pluck('position_id')->all());

        $this->travel(2)->days();
        $this->signAs($this->itoUser, $memo)->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertSame($reference, $memo->reference, 'REF is not reissued.');
        $this->assertSame('2026-12-09', $memo->dispatched_at->timezone(config('ememo.timezone'))->toDateString(), 'DATE is not reissued.');
        $this->assertSame(2, $memo->version);
        // It resumes at PITO, who returned it; SITO is not asked again.
        $this->assertSame($this->pito->id, $this->current($memo));
        $this->assertSame(MemoPartyState::Done, $memo->parties()->where('position_id', $this->sito->id)->firstOrFail()->state);

        $page = $this->page($this->itoUser, $memo);
        $this->assertSame(['version' => 2, 'date' => '11 December 2026'], $page['revision']);
        $this->assertSame([1, 2], array_column($page['versions'], 'version'));
        $this->assertStringContainsString('biometric', $page['versions'][0]['body_html']);
        $this->assertStringContainsString('Revised', $page['versions'][1]['body_html']);
        $resubmitted = collect($page['history'])->firstWhere('event', 'Resubmitted');
        $this->assertSame(2, $resubmitted['version']);
        $this->assertStringContainsString('Resumes at', (string) $resubmitted['detail']);
    }

    public function test_the_addressee_can_return_it_and_the_resubmission_goes_straight_back_to_them(): void
    {
        $memo = $this->send([$this->sito]);
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for your consideration.'])->assertSessionHasNoErrors();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.return', $memo), ['reason' => 'Revise the budget lines.'])->assertSessionHasNoErrors();
        $this->assertSame(MemoStatus::Returned, $memo->refresh()->status);

        $this->signAs($this->itoUser, $memo)->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertSame(MemoStatus::WithHolder, $memo->status);
        $this->assertSame(MemoPartyState::Done, $memo->parties()->where('position_id', $this->sito->id)->firstOrFail()->state);
    }

    public function test_with_the_setting_off_a_resubmission_starts_again_from_the_first_officer(): void
    {
        app(EMemoSettings::class)->set('ememo.routing.resume_at_returner', false);
        $memo = $this->send([$this->sito, $this->pito]);
        $this->actingAs($this->sitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Forwarded for your consideration.'])->assertSessionHasNoErrors();
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.return', $memo), ['reason' => 'Revise.'])->assertSessionHasNoErrors();

        $this->signAs($this->itoUser, $memo->refresh())->assertSessionHasNoErrors();
        $this->assertSame($this->sito->id, $this->current($memo->refresh()));
    }

    public function test_the_new_memo_form_names_no_officer(): void
    {
        $this->actingAs($this->itoUser)->get(route('ememo.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('author.name', $this->itoUser->full_name)
                ->where('options.from', fn ($from) => collect($from)->every(fn ($office) => $office['mine'] === true)));
    }
}
