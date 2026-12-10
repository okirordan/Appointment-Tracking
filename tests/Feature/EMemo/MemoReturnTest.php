<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoStatus;
use App\Exceptions\ImmutableRecordException;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClarification;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoSignature;
use App\Models\Notification;
use App\Models\Position;
use App\Models\User;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoHistory;
use App\Services\EMemo\MemoOfficeDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/**
 * The two ways a memo travels back: closed, to its originator (with a copy of
 * the outcome for the officers it passed through), and for clarification, from
 * the officer holding it to an earlier one and straight back.
 */
class MemoReturnTest extends TestCase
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

    /** ITO → Thru SITO → Thru PITO → To C/LEIT, with time passing between steps. */
    private function send(array $overrides = []): Memo
    {
        return $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->sito->id, $this->pito->id], ...$overrides]);
    }

    private function forward(User $user, Memo $memo, string $minute = 'Recommended.'): void
    {
        $this->travel(5)->minutes();
        $this->actingAs($user)->post(route('ememo.actions.endorse', $memo), ['note' => $minute])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function ask(User $user, Memo $memo, string|Position $target, string $question)
    {
        $this->travel(5)->minutes();
        $key = $target instanceof Position ? (string) $memo->parties()->where('position_id', $target->id)->value('id') : $target;

        return $this->actingAs($user)->post(route('ememo.clarification.store', $memo), ['target' => $key, 'question' => $question]);
    }

    private function reply(User $user, Memo $memo, string $reply)
    {
        $this->travel(5)->minutes();

        return $this->actingAs($user)->post(route('ememo.clarification.reply', $memo), ['reply' => $reply]);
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

    /** @return array<string, mixed>|null the memo's row in one of the user's folders */
    private function row(User $user, string $folder, Memo $memo): ?array
    {
        $rows = $this->actingAs($user)->get(route('ememo.folders.show', $folder))->assertOk()->viewData('page')['props']['rows'];

        return collect($rows)->firstWhere('uuid', $memo->uuid);
    }

    private function inboxCount(User $user): int
    {
        $rail = $this->actingAs($user)->get(route('ememo.folders.show', 'sent'))->viewData('page')['props']['ememoRail']['folders'];

        return (int) collect($rail)->firstWhere('key', 'inbox')['count'];
    }

    private function alert(User $user, string $type): ?Notification
    {
        return Notification::query()->where('user_id', $user->id)->where('type', "memo_{$type}")->latest('id')->first();
    }

    /** @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: ?string}> */
    public static function closingActions(): array
    {
        return [
            'comment and close' => ['for_information', ['close', 'note' => 'Noted. Procurement to action.'], 'closed', null],
            'approve' => ['for_approval', ['decision', 'outcome' => 'approved', 'note' => 'Proceed.'], 'approved', 'Approved'],
            'not approved' => ['for_approval', ['decision', 'outcome' => 'not_approved', 'note' => 'No budget this year.'], 'not_approved', 'Not approved'],
        ];
    }

    #[DataProvider('closingActions')]
    public function test_every_closing_action_returns_the_memo_to_the_originator(string $actionRequired, array $request, string $minute, ?string $decision): void
    {
        $memo = $this->send(['action_required' => $actionRequired]);
        // The originator had already read it; its return must still count as new.
        $this->page($this->itoUser, $memo);
        $this->forward($this->sitoUser, $memo);
        $this->forward($this->pitoUser, $memo);
        $this->assertNull($this->row($this->itoUser, 'inbox', $memo));
        $this->assertSame(0, $this->inboxCount($this->itoUser));

        $this->travel(5)->minutes();
        $action = array_shift($request);
        $this->actingAs($this->commissioner)->post(route("ememo.actions.{$action}", $memo), $request)->assertSessionHasNoErrors()->assertRedirect();

        // Criterion 1: it is in ITO's inbox, unread, and ITO is told who closed it and how.
        $this->assertSame(MemoStatus::ClosedReturned, $memo->refresh()->status);
        $row = $this->row($this->itoUser, 'inbox', $memo);
        $this->assertSame('Closed – Returned to Originator', $row['status']['label']);
        $this->assertTrue($row['unread']);
        $this->assertSame(['Returned', '10:15'], [$row['when']['label'], $row['when']['time']]);
        $this->assertSame(1, $this->inboxCount($this->itoUser));
        $closer = $this->label($this->cLeit);
        $this->assertSame(
            "Your memo {$memo->reference} – {$memo->subject} has been closed by {$closer}.".($decision ? " Decision: {$decision}." : ''),
            $this->alert($this->itoUser, 'closed')->message,
        );
        $this->assertNull($this->alert($this->itoUser, 'decision'), 'One alert for the outcome, not two.');

        // The signed, dated final minute is what they see first.
        $page = $this->page($this->itoUser, $memo);
        $this->assertSame($request['note'], $page['outcome']['comment']);
        $this->assertSame($decision, $page['outcome']['decision']);
        $this->assertSame($this->commissioner->full_name, $page['outcome']['name']);
        $this->assertSame('9 Dec 2026, 10:15', $page['outcome']['when']);
        $this->assertNotNull($page['outcome']['signature_url']);
        $last = end($page['endorsements']);
        $this->assertSame($minute, $last['action']['value']);
        $this->assertStringEndsWith(', returned to '.$memo->originLabel(), $last['action']['text']);

        // The tracker shows the whole journey, with the return at the end.
        $steps = $page['tracker']['steps'];
        $this->assertSame(['done', 'done', 'done', 'done', 'current'], array_column($steps, 'state'));
        $this->assertSame('Closed'.($decision ? ": {$decision}" : ''), $steps[3]['mark']);
        $this->assertSame('Returned to '.$memo->originLabel(), $steps[4]['label']);
        $this->assertTrue(app(MemoHistory::class)->verify($memo)['valid']);
    }

    public function test_thru_officers_get_a_read_only_copy_of_the_outcome(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo);
        $this->forward($this->pitoUser, $memo);
        $this->assertNull($this->row($this->sitoUser, 'copied', $memo));
        $this->page($this->sitoUser, $memo);

        $this->travel(5)->minutes();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo), ['note' => 'Noted.'])->assertSessionHasNoErrors()->assertRedirect();

        // Criterion 2.
        foreach ([$this->sitoUser, $this->pitoUser] as $officer) {
            $this->assertTrue($this->row($officer, 'copied', $memo)['unread']);
            $this->assertStringStartsWith('For information: memo ', $this->alert($officer, 'outcome')->message);
            $page = $this->page($officer, $memo);
            $this->assertTrue($page['outcome']['copy']);
            $this->assertSame('Noted.', $page['outcome']['comment']);
            $may = array_keys(array_filter($page['can']));
            sort($may);
            $this->assertSame(['flag', 'print'], $may, 'They can read it and nothing else.');
            $this->actingAs($officer)->post(route('ememo.actions.receive', $memo))->assertForbidden();
            $this->actingAs($officer)->post(route('ememo.actions.reopen', $memo), ['reason' => 'x'])->assertForbidden();
            $this->actingAs($officer)->post(route('ememo.actions.message', $memo), ['kind' => 'comment', 'body' => 'x'])->assertForbidden();
        }
    }

    public function test_the_memo_is_complete_only_once_the_originator_has_received_it(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo);
        $this->forward($this->pitoUser, $memo);
        $this->actingAs($this->itoUser)->post(route('ememo.actions.receive', $memo))->assertForbidden();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo), ['note' => 'Noted.']);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.receive', $memo))->assertForbidden();

        $this->travel(1)->hours();
        $this->assertTrue($this->page($this->itoUser, $memo)['can']['receive']);
        $this->actingAs($this->itoUser)->post(route('ememo.actions.receive', $memo), ['note' => 'Thank you.'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(MemoStatus::Closed, $memo->refresh()->status);
        $row = $this->row($this->itoUser, 'inbox', $memo);
        $this->assertSame(['Closed', false], [$row['status']['label'], $row['unread']], 'Received: it stays in the inbox, read, and is in Closed too.');
        $this->assertSame(0, $this->inboxCount($this->itoUser));
        $this->assertNotNull($this->row($this->itoUser, 'closed', $memo));
        $page = $this->page($this->itoUser, $memo);
        $last = end($page['endorsements']);
        $this->assertSame(['Received and acknowledged', 'Thank you.', $this->itoUser->full_name], [$last['action']['label'], $last['comment'], $last['name']]);
        $this->assertNotNull($last['signature_url']);
        $this->assertSame(['done', 'Received'], [$page['tracker']['steps'][4]['state'], $page['tracker']['steps'][4]['mark']]);
        $this->actingAs($this->itoUser)->post(route('ememo.actions.receive', $memo))->assertForbidden();

        // Reopening starts the last step again: the next closing comes back to the originator too.
        $this->actingAs($this->commissioner)->post(route('ememo.actions.reopen', $memo), ['reason' => 'New information.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($memo->refresh()->received_at);
        $this->travel(5)->minutes();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo), ['note' => 'Final.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Final.', $this->page($this->itoUser, $memo)['outcome']['comment']);
        $this->assertSame(2, Notification::query()->where('user_id', $this->itoUser->id)->where('type', 'memo_closed')->count());
    }

    public function test_a_memo_stays_in_the_inbox_after_it_is_read_answered_and_closed(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo);

        // Asked for clarification, read and answered: still there, no longer new.
        $this->ask($this->pitoUser, $memo, $this->sito, 'How many units?')->assertSessionHasNoErrors()->assertRedirect();
        $this->ask($this->pitoUser, $memo, 'originator', 'x')->assertForbidden();
        $this->reply($this->sitoUser, $memo, 'Two units.')->assertSessionHasNoErrors()->assertRedirect();
        $this->page($this->sitoUser, $memo);
        $row = $this->row($this->sitoUser, 'inbox', $memo);
        $this->assertSame([false, 'Received'], [$row['unread'], $row['when']['label']]);
        $this->assertNull($this->row($this->sitoUser, 'pending', $memo));
        // Never in the inbox: the originator's memo has not come back yet, and PITO only endorses it.
        $this->assertNull($this->row($this->itoUser, 'inbox', $memo));
        $this->assertNull($this->row($this->pitoUser, 'inbox', $memo));

        // The addressee reads it and closes it: it stays, and closing it does not make it new to them.
        $this->forward($this->pitoUser, $memo);
        $this->page($this->commissioner, $memo);
        $this->assertFalse($this->row($this->commissioner, 'inbox', $memo)['unread']);
        $this->travel(5)->minutes();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo), ['note' => 'Noted.'])->assertSessionHasNoErrors()->assertRedirect();
        foreach ([$this->commissioner, $this->sitoUser] as $user) {
            $row = $this->row($user, 'inbox', $memo);
            $this->assertFalse($row['unread']);
            $this->assertSame(0, $this->inboxCount($user));
        }
    }

    public function test_a_returned_memo_stays_in_both_inboxes_after_it_is_resubmitted(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit]);
        $this->travel(5)->minutes();
        $this->page($this->commissioner, $memo);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.return', $memo), ['reason' => 'Attach the quotation.', 'to' => 'originator'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::Returned, $memo->refresh()->status);
        $this->assertFalse($this->row($this->commissioner, 'inbox', $memo)['unread'], 'The officer who returned it keeps it, read.');
        $this->assertTrue($this->row($this->itoUser, 'inbox', $memo)['unread']);

        $this->page($this->itoUser, $memo);
        $this->travel(5)->minutes();
        $this->signAs($this->itoUser, $memo)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::WithHolder, $memo->refresh()->status);
        $row = $this->row($this->itoUser, 'inbox', $memo);
        $this->assertSame([false, 'Received'], [$row['unread'], $row['when']['label']]);
        $this->assertNotNull($this->row($this->commissioner, 'inbox', $memo));
    }

    public function test_a_deferred_decision_keeps_the_memo_with_the_addressee(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['action_required' => 'for_approval']);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.decision', $memo), ['outcome' => 'deferred', 'note' => 'After the budget meeting.'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(MemoStatus::WithHolder, $memo->refresh()->status);
        $this->assertNotNull($this->alert($this->itoUser, 'decision'));
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo), ['note' => 'Resubmit next year.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::ClosedReturned, $memo->refresh()->status);
    }

    public function test_memos_closed_before_the_change_reach_their_originators(): void
    {
        $closed = $this->send();
        $own = $this->send();

        DB::table('memos')->where('id', $closed->id)->update(['status' => 'closed', 'closed_at' => now(), 'closed_by_position_id' => $this->cLeit->id]);
        DB::table('memos')->where('id', $own->id)->update(['status' => 'closed', 'closed_at' => now(), 'closed_by_position_id' => $this->ito->id]);
        (require database_path('migrations/2026_12_10_000002_return_closed_memos_and_add_clarifications.php'))->returnClosedMemos();

        $this->assertSame(MemoStatus::ClosedReturned, $closed->refresh()->status);
        $this->assertTrue($closed->returned_to_originator_at->equalTo($closed->closed_at));
        $this->assertSame(MemoStatus::Closed, $own->refresh()->status);
        $this->assertNotNull($this->row($this->itoUser, 'inbox', $closed));
    }

    public function test_a_thru_officer_asks_an_earlier_officer_and_the_memo_comes_straight_back(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo, 'Supported.');
        $this->page($this->sitoUser, $memo);

        // Only officers who have already acted: SITO and the originator, not C/LEIT or PITO themself.
        $targets = $this->page($this->pitoUser, $memo)['clarify_targets'];
        $this->assertCount(2, $targets);
        $this->assertStringStartsWith($this->label($this->sito), $targets[0]['label']);
        $this->assertSame('originator', $targets[1]['value']);
        $this->ask($this->pitoUser, $memo, $this->cLeit, 'Why?')->assertSessionHasErrors('target');
        $this->ask($this->sitoUser, $memo, 'originator', 'Why?')->assertForbidden();

        // Criterion 3: PITO asks SITO, who is told at once and finds it in the inbox.
        $this->ask($this->pitoUser, $memo, $this->sito, 'How many units are needed?')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::Clarification, $memo->refresh()->status);
        $pito = $this->label($this->pito);
        $sito = $this->label($this->sito);
        $this->assertSame("{$pito} asks you for clarification on memo {$memo->reference} – {$memo->subject}.", $this->alert($this->sitoUser, 'clarification')->message);
        $row = $this->row($this->sitoUser, 'inbox', $memo);
        $this->assertSame("Clarification Requested by {$pito}", $row['status']['label']);
        $this->assertTrue($row['unread']);
        $this->assertSame(1, $this->inboxCount($this->sitoUser));
        $this->assertNotNull($this->row($this->sitoUser, 'pending', $memo));

        // The loop on the tracker, which the originator can follow.
        $tracker = $this->page($this->itoUser, $memo)['tracker'];
        $this->assertSame(['done', 'done', 'clarifying', 'pending'], array_column($tracker['steps'], 'state'));
        $this->assertSame("awaiting clarification from {$sito}", $tracker['steps'][2]['mark']);
        $this->assertSame($sito, $tracker['holder']['label']);

        // While it is away the asker cannot move it, and only SITO can reply.
        $this->assertNull($this->row($this->pitoUser, 'thru', $memo));
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'x'])->assertForbidden();
        $this->reply($this->itoUser, $memo, 'Not mine.')->assertForbidden();
        $this->reply($this->pitoUser, $memo, 'Not mine.')->assertForbidden();

        $this->reply($this->sitoUser, $memo, 'Two units.')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::AtThru, $memo->refresh()->status);
        $this->assertNotNull($this->row($this->pitoUser, 'thru', $memo), 'Back with PITO, not at the start of the chain.');
        $this->assertStringStartsWith("{$sito} replied to your request for clarification.", $this->alert($this->pitoUser, 'response')->message);
        $this->reply($this->sitoUser, $memo, 'Again.')->assertForbidden();

        // The asker's clock waited; the other one stopped.
        $this->assertSame(0, MemoClock::query()->where('memo_id', $memo->id)->whereNotNull('paused_at')->count());
        $this->assertSame([$this->pito->id], MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')->pluck('position_id')->all());
    }

    public function test_officers_further_along_see_nothing_until_the_memo_is_forwarded_and_then_the_whole_exchange(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo, 'Supported.');
        // Even an overdue memo escalated to C/LEIT stays closed to them while clarification is under way.
        MemoClock::query()->where('memo_id', $memo->id)->whereNull('completed_at')->update(['escalated_at' => now(), 'escalated_to_position_id' => $this->cLeit->id]);
        $this->assertTrue($this->commissioner->can('view', $memo));

        $hidden = function () use ($memo) {
            $this->assertFalse($this->commissioner->can('view', $memo->refresh()));
            $this->actingAs($this->commissioner)->get(route('ememo.show', $memo))->assertForbidden();
            $this->actingAs($this->commissioner)->get(route('ememo.print', $memo))->assertForbidden();
            foreach (['inbox', 'pending', 'copied', 'thru', 'closed'] as $folder) {
                $this->assertNull($this->row($this->commissioner, $folder, $memo));
            }
            $this->assertSame(0, Notification::query()->where('user_id', $this->commissioner->id)->count());
        };

        // Criterion 4, over two rounds: first SITO, then the originator.
        $this->ask($this->pitoUser, $memo, $this->sito, 'How many units?')->assertSessionHasNoErrors()->assertRedirect();
        $hidden();
        $this->reply($this->sitoUser, $memo, 'Two units.')->assertSessionHasNoErrors()->assertRedirect();
        $hidden();
        $this->ask($this->pitoUser, $memo, 'originator', 'For which offices?')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($this->row($this->itoUser, 'inbox', $memo));
        $hidden();
        $this->reply($this->itoUser, $memo, 'Both registries.')->assertSessionHasNoErrors()->assertRedirect();
        $hidden();

        // Criterion 5: once forwarded, every round is on the memo, signed, dated and in order.
        $this->forward($this->pitoUser, $memo, 'Recommended.');
        $this->assertNotNull($this->row($this->commissioner, 'inbox', $memo));
        $page = $this->page($this->commissioner, $memo);
        [$sito, $pito, $ito] = [$this->label($this->sito), $this->label($this->pito), $memo->originLabel()];
        $this->assertSame([
            [$sito, "Forwarded to {$pito}", 'Supported.', '9 Dec 2026, 10:05'],
            [$pito, "Clarification requested from {$sito}", 'How many units?', '9 Dec 2026, 10:10'],
            [$sito, "Clarification given to {$pito}", 'Two units.', '9 Dec 2026, 10:15'],
            [$pito, "Clarification requested from {$ito}", 'For which offices?', '9 Dec 2026, 10:20'],
            [$this->label($this->ito), "Clarification given to {$pito}", 'Both registries.', '9 Dec 2026, 10:25'],
            [$pito, 'Forwarded to '.$this->label($this->cLeit), 'Recommended.', '9 Dec 2026, 10:30'],
        ], array_map(fn (array $entry) => [$entry['title'], $entry['action']['text'], $entry['comment'], $entry['when']], $page['endorsements']));
        $this->assertNotContains(null, array_column($page['endorsements'], 'signature_url'));
        $this->assertSame(2, $page['tracker']['steps'][2]['rounds']);

        $this->actingAs($this->commissioner)->get(route('ememo.print', $memo))->assertOk()
            ->assertSeeInOrder(['How many units?', 'Two units.', 'For which offices?', 'Both registries.']);
    }

    public function test_the_addressee_can_ask_and_an_office_that_gave_the_memo_back_does_not_follow_the_exchange(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo);
        $this->forward($this->pitoUser, $memo);

        // C/LEIT asks PITO, and the memo returns straight to C/LEIT.
        $this->ask($this->commissioner, $memo, $this->pito, 'Is it budgeted?')->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo), ['note' => 'x'])->assertForbidden();
        $this->reply($this->pitoUser, $memo, 'Yes.')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::WithHolder, $memo->refresh()->status);

        // C/LEIT returns it to PITO, who then asks SITO: not for C/LEIT's eyes until it comes up again.
        $this->travel(5)->minutes();
        $this->actingAs($this->commissioner)->post(route('ememo.actions.return', $memo), ['to' => 'previous', 'reason' => 'Check the cost.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($this->commissioner->can('view', $memo->refresh()));
        // With two Thru officers, "previous" is the last one, not the first.
        $this->assertNotNull($this->row($this->pitoUser, 'thru', $memo));
        $this->assertNull($this->row($this->sitoUser, 'thru', $memo));
        $this->ask($this->pitoUser, $memo, $this->sito, 'What does it cost?')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($this->commissioner->can('view', $memo->refresh()));
        $this->reply($this->sitoUser, $memo, 'UGX 4m.')->assertSessionHasNoErrors()->assertRedirect();
        $this->forward($this->pitoUser, $memo);
        $this->assertTrue($this->commissioner->can('view', $memo->refresh()));
    }

    public function test_a_decision_waits_for_the_clarification_and_the_asker_can_withdraw_it(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['action_required' => 'for_approval']);
        $this->ask($this->commissioner, $memo, 'originator', 'Which vendor?')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($this->page($this->commissioner, $memo)['can']['decide']);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved'])->assertForbidden();
        $this->actingAs($this->itoUser)->post(route('ememo.clarification.withdraw', $memo))->assertForbidden();

        $this->actingAs($this->commissioner)->post(route('ememo.clarification.withdraw', $memo), ['reason' => 'Answered by phone.'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::ForDecision, $memo->refresh()->status);
        $this->assertSame(['clarification_requested', 'clarification_withdrawn'], $memo->endorsements()->get()->map(fn ($entry) => $entry->action->value)->all());
        $this->actingAs($this->commissioner)->post(route('ememo.actions.decision', $memo), ['outcome' => 'approved'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(MemoStatus::ClosedReturned, $memo->refresh()->status);
    }

    public function test_clarification_needs_a_question_and_a_specimen_signature(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo);
        $this->ask($this->pitoUser, $memo, $this->sito, '')->assertSessionHasErrors('question');
        MemoSignature::query()->where('user_id', $this->pitoUser->id)->update(['active' => false]);
        $this->ask($this->pitoUser, $memo, $this->sito, 'Why?')->assertSessionHasErrors('signature');
        $this->assertDatabaseCount('memo_clarifications', 0);
        $this->assertSame(MemoStatus::AtThru, $memo->refresh()->status);
    }

    public function test_an_unanswered_clarification_is_reminded_after_the_set_time(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo);
        $this->ask($this->pitoUser, $memo, $this->sito, 'How many?')->assertSessionHasNoErrors()->assertRedirect();
        $reminders = fn () => Notification::query()->where('user_id', $this->sitoUser->id)->where('type', 'memo_reminder')->count();

        $this->travel(47)->hours();
        $this->artisan('ememo:tick')->assertSuccessful();
        $this->assertSame(0, $reminders());
        $this->travel(1)->hours();
        $this->artisan('ememo:tick')->assertSuccessful();
        $this->artisan('ememo:tick')->assertSuccessful();
        $this->assertSame(1, $reminders());

        app(EMemoSettings::class)->set('ememo.clarification.reminder_hours', 24);
        $this->travel(24)->hours();
        $this->artisan('ememo:tick');
        $this->assertSame(2, $reminders());

        $this->reply($this->sitoUser, $memo, 'Two.')->assertSessionHasNoErrors()->assertRedirect();
        $this->travel(72)->hours();
        $this->artisan('ememo:tick');
        $this->assertSame(2, $reminders());
        $this->assertSame('answered', MemoClarification::query()->sole()->outcome);
    }

    public function test_questions_replies_and_acknowledgements_can_never_be_changed(): void
    {
        $memo = $this->send();
        $this->forward($this->sitoUser, $memo);
        $this->ask($this->pitoUser, $memo, $this->sito, 'How many?');
        $this->reply($this->sitoUser, $memo, 'Two.');
        $this->forward($this->pitoUser, $memo);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.close', $memo), ['note' => 'Noted.']);
        $this->actingAs($this->itoUser)->post(route('ememo.actions.receive', $memo));

        // Criterion 6: no route changes a minute, and the records refuse it.
        $this->assertSame(6, $memo->endorsements()->count());
        foreach ($memo->endorsements()->get() as $entry) {
            foreach ([fn () => $entry->update(['comment' => 'Changed']), fn () => $entry->delete()] as $change) {
                try {
                    $change();
                    $this->fail('A minute was changed.');
                } catch (ImmutableRecordException) {
                    $this->assertDatabaseHas('memo_endorsements', ['id' => $entry->id, 'comment' => $entry->getOriginal('comment')]);
                }
            }
        }
    }
}
