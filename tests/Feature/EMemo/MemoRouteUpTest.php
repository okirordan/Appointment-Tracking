<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoPartyRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\EMemo\Memo;
use App\Models\Position;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoQrCode;
use App\Services\EMemo\MemoShortTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** A memo climbs by rank from the writer's immediate senior, names its officers, and opens from the QR code on paper. */
class MemoRouteUpTest extends TestCase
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

    /** @return list<int> */
    private function thru(Memo $memo): array
    {
        return $memo->parties()->where('role', MemoPartyRole::Thru->value)->orderBy('sequence')->pluck('position_id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_thru_officers_are_put_in_climbing_order_whatever_order_they_were_added(): void
    {
        $memo = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->acIct->id, $this->sito->id, $this->pito->id]]);
        $this->assertSame([$this->sito->id, $this->pito->id, $this->acIct->id], $this->thru($memo));

        // A draft saved before the rule is put right when it is submitted.
        $memo->parties()->where('position_id', $this->sito->id)->update(['sequence' => 9]);
        $this->signAs($this->itoUser, $memo)->assertSessionHasNoErrors();
        $this->assertSame([$this->sito->id, $this->pito->id, $this->acIct->id], $this->thru($memo));
        $this->actingAs($this->sitoUser)->get(route('ememo.show', $memo))->assertOk();
        $this->actingAs($this->pitoUser)->get(route('ememo.show', $memo))->assertForbidden();
    }

    public function test_the_immediate_senior_must_be_thru_one(): void
    {
        $memo = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->acIct->id, $this->pito->id]]);
        $this->signAs($this->itoUser, $memo)->assertSessionHasErrors(['thru' => "Thru 1 must be your immediate senior, {$this->sitoUser->full_name} – SITO. Add them to the Thru officers."]);
        $this->assertFalse($memo->refresh()->isDispatched());

        // A memo may still go straight to the addressee, and one to the immediate senior needs no Thru.
        $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->sendAs($this->itoUser, $this->ito, [$this->sito]);
    }

    public function test_the_compose_page_is_told_who_the_immediate_senior_is(): void
    {
        $answer = $this->actingAs($this->itoUser)->getJson(route('ememo.routing.suggest', ['from' => $this->ito->id, 'to' => [$this->cLeit->id]]))->assertOk();
        $answer->assertJsonPath('first.office.id', $this->sito->id)->assertJsonPath('first.office.officer', $this->sitoUser->full_name.' – SITO');
        $this->assertSame([$this->sito->id, $this->pito->id, $this->acIct->id], array_column($answer->json('thru'), 'id'));
        $this->getJson(route('ememo.routing.suggest', ['from' => $this->ito->id, 'to' => [$this->sito->id]]))->assertOk()->assertJsonPath('first', null);
    }

    public function test_to_and_thru_keep_the_officers_who_held_the_offices_on_submission(): void
    {
        $vacant = $this->position($this->leit, 'Principal Librarian', 40);
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit, $vacant], ['thru' => [$this->sito->id]]);
        $address = fn () => $this->actingAs($this->itoUser)->get(route('ememo.show', $memo))->viewData('page')['props']['memo']['address'];
        $before = $address();
        $this->assertStringStartsWith($this->commissioner->full_name.' – ', $before['to'][0]);
        $this->assertStringNotContainsString(' – C', $before['to'][1], 'A vacant office is named by its title alone.');
        $this->assertSame([['label' => 'THRU:', 'officer' => $this->sitoUser->full_name.' – SITO', 'minute' => null]], $before['thru']);

        UserPosition::query()->where('position_id', $this->cLeit->id)->update(['active' => false, 'ends_at' => now()]);
        $successor = $this->holder($this->cLeit);
        $this->assertSame($before, $address());

        // A draft follows whoever holds the office now.
        $draft = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit]);
        $page = $this->get(route('ememo.print', $draft))->assertOk();
        $page->assertSee($successor->full_name)->assertDontSee($this->commissioner->full_name);
    }

    public function test_titles_without_an_abbreviation_are_still_brief(): void
    {
        $this->assertSame('C/Basic Education', MemoShortTitle::brief('Commissioner – Basic Education'));
        $this->assertSame('AC/Library Services', MemoShortTitle::brief('Assistant Commissioner – Library Services'));
        $this->assertSame('C/LEIT', MemoShortTitle::brief('Commissioner – Library, E-Learning and Information Technology', 'C/LEIT'));
        $this->assertSame('PITO', MemoShortTitle::brief('Principal IT Officer – IT Services'));

        // It reads the same once the officer has acted.
        $memo = $this->sendAs($this->pitoUser, $this->pito, [$this->cLeit], ['thru' => [$this->acIct->id]]);
        $officer = fn () => $this->actingAs($this->pitoUser)->get(route('ememo.show', $memo))->viewData('page')['props']['memo']['address']['thru'][0]['officer'];
        $this->assertSame($this->ac->full_name.' – AC/ICT', $officer());
        $this->actingAs($this->ac)->post(route('ememo.actions.endorse', $memo), ['note' => 'Supported.'])->assertSessionHasNoErrors();
        $this->assertSame($this->ac->full_name.' – AC/ICT', $officer());
    }

    public function test_memos_submitted_earlier_are_given_their_officers_of_that_day(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id]]);
        $named = DB::table('memo_parties')->where('memo_id', $memo->id)->orderBy('id')->pluck('officer_snapshot', 'id')->all();
        $this->travel(2)->days();
        UserPosition::query()->where('position_id', $this->cLeit->id)->update(['active' => false, 'ends_at' => now()]);
        $later = $this->holder($this->cLeit);
        UserPosition::query()->where('user_id', $later->id)->update(['starts_at' => now()]);

        DB::table('memo_parties')->update(['officer_snapshot' => null]);
        (require database_path('migrations/2026_12_10_000008_name_officers_on_memos.php'))->up();
        $this->assertSame($named, DB::table('memo_parties')->where('memo_id', $memo->id)->orderBy('id')->pluck('officer_snapshot', 'id')->all());
    }

    public function test_a_printed_memo_carries_a_qr_code_to_its_preview_and_a_draft_does_not(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id]]);
        $this->actingAs($this->itoUser)->get(route('ememo.print', $memo))->assertOk()
            ->assertSee(app(MemoQrCode::class)->for($memo), false)->assertSee('Scan to view this memo in ATS.');
        $this->get(route('ememo.print', [$memo, 'format' => 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $draft = $this->draftAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->get(route('ememo.print', $draft))->assertOk()->assertDontSee('Scan to view');
    }

    public function test_the_preview_asks_for_sign_in_then_opens_only_for_people_in_the_exchange(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id]]);
        $url = route('ememo.preview', $memo);

        auth()->logout();
        $this->flushSession();
        $this->get($url)->assertRedirect(route('login'));
        $this->assertSame($url, session('url.intended'), 'Signing in leads back to the memo.');

        // The sign-in page follows the redirect itself, and must hand over to a full page.
        $this->actingAs($this->sitoUser)->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? ''])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', $url);
        $this->flushHeaders();

        $printed = $memo->history()->where('event', 'printed')->count();
        $this->actingAs($this->sitoUser)->get($url)->assertOk()->assertSee($memo->subject)->assertSee('View only')->assertDontSee('Scan to view');
        $this->assertSame($printed, $memo->history()->where('event', 'printed')->count(), 'Looking is not printing.');

        // Outside the exchange, or not reached yet: told why, and shown nothing of the memo.
        foreach ([$this->hrmHead, $this->commissioner] as $outsider) {
            $this->actingAs($outsider)->get($url)->assertForbidden()->assertDontSee($memo->subject)->assertDontSee($memo->reference)
                ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error')->where('title', 'You must be allowed to view this memo'));
        }
    }
}
