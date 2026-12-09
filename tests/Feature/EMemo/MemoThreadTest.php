<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoStatus;
use App\Enums\TaskStatus;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoAttachment;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoMinute;
use App\Models\EMemo\MemoTaskLink;
use App\Models\Task;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoBringUpService;
use App\Services\Tasks\TaskService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Phase 3: thread, minutes (BR-12), queries, bring-up, linked tasks and folders. */
class MemoThreadTest extends TestCase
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

    /** HRM writes to LEIT for action; the Commissioner – LEIT holds it. */
    private function memoToLeit(array $overrides = []): Memo
    {
        return $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit], ['action_required' => 'for_action', ...$overrides]);
    }

    private function holderClock(Memo $memo): MemoClock
    {
        return MemoClock::query()->where('memo_id', $memo->id)->where('position_id', $this->cLeit->id)->whereNull('completed_at')->firstOrFail();
    }

    private function minute(Memo $memo, array $overrides = [], $as = null)
    {
        return $this->actingAs($as ?? $this->commissioner)->post(route('ememo.actions.minute', $memo), [
            'targets' => [['type' => 'position', 'id' => $this->acIct->id]],
            'body' => 'Please handle and report.',
            'action_type' => 'for_action',
            ...$overrides,
        ]);
    }

    private function postMessage(Memo $memo, $as, array $data)
    {
        return $this->actingAs($as)->post(route('ememo.actions.message', $memo), ['audience' => 'all', ...$data]);
    }

    public function test_br12_a_minute_never_falls_due_after_the_holders_own_deadline(): void
    {
        $memo = $this->memoToLeit();
        $ceiling = CarbonImmutable::instance($this->holderClock($memo)->due_at);

        $this->minute($memo, ['due_on' => '2027-06-30'])->assertSessionHasNoErrors();
        $minute = MemoMinute::query()->latest('id')->firstOrFail();
        $this->assertTrue($minute->due_at->equalTo($ceiling), 'A later date is clamped to the holder’s deadline.');
        $clock = MemoClock::query()->where('memo_id', $memo->id)->where('position_id', $this->acIct->id)->firstOrFail();
        $this->assertSame(MemoClockKind::Assignee, $clock->kind);
        $this->assertTrue($clock->due_at->equalTo($ceiling));
        $this->assertSame(MemoStatus::Minuted, $memo->refresh()->status);
        $this->assertSame(MemoPartyRole::Minutee, $memo->parties()->where('position_id', $this->acIct->id)->first()->role);

        // The dialog explains the clamp before sending.
        $this->actingAs($this->commissioner)->getJson(route('ememo.minute.due', [$memo, 'due_on' => '2027-06-30']))
            ->assertOk()->assertJson(['clamped' => true]);

        // A minutee minuting on is bound by their own (inherited) deadline.
        $this->minute($memo, ['targets' => [['type' => 'position', 'id' => $this->pito->id]], 'due_on' => '2027-06-30'], $this->ac)->assertSessionHasNoErrors();
        $this->assertTrue(MemoMinute::query()->latest('id')->first()->due_at->equalTo($ceiling));
    }

    public function test_br12_an_earlier_requested_date_is_kept_at_the_end_of_that_office_day(): void
    {
        $memo = $this->memoToLeit(['priority' => 'normal']);
        $ceiling = CarbonImmutable::instance($this->holderClock($memo)->due_at);
        $this->assertTrue($ceiling->greaterThan(now()->addDay()), 'The test needs a deadline more than a day away.');

        $this->minute($memo, ['due_on' => '2026-12-10'])->assertSessionHasNoErrors();
        $due = MemoMinute::query()->latest('id')->first()->due_at->timezone(config('ememo.timezone'));
        $this->assertSame('2026-12-10', $due->toDateString());
        [, $end] = app(EMemoSettings::class)->officeHours();
        $this->assertSame(sprintf('%02d:%02d', intdiv($end, 60), $end % 60), $due->format('H:i'), 'due at the close of that office day, in Kampala time');
        $this->assertTrue($due->lessThan($ceiling));
    }

    public function test_only_the_holder_may_minute_and_not_to_their_own_office(): void
    {
        $memo = $this->memoToLeit();
        $this->minute($memo, [], $this->ac)->assertForbidden();
        $this->minute($memo, [], $this->hrmHead)->assertForbidden();
        $this->minute($memo, ['targets' => [['type' => 'position', 'id' => $this->cLeit->id]]])->assertSessionHasErrors('targets');
    }

    public function test_a_query_pauses_the_askers_clock_and_the_response_resumes_it(): void
    {
        $memo = $this->memoToLeit();
        $this->minute($memo, ['due_on' => '2027-06-30'])->assertSessionHasNoErrors();
        $assignee = MemoClock::query()->where('memo_id', $memo->id)->where('position_id', $this->acIct->id)->firstOrFail();
        $dueBefore = CarbonImmutable::instance($assignee->due_at);

        $this->postMessage($memo, $this->ac, ['kind' => 'query', 'audience' => 'direct', 'direct_position_id' => $this->cLeit->id, 'body' => 'Which budget line?'])
            ->assertSessionHasNoErrors();
        $query = MemoMessage::query()->where('kind', MemoMessageKind::Query->value)->firstOrFail();
        $this->assertNotNull($assignee->refresh()->paused_at);
        $queried = MemoClock::query()->where('memo_id', $memo->id)->where('kind', MemoClockKind::Queried->value)->firstOrFail();
        $this->assertSame($this->cLeit->id, $queried->position_id);

        // Two working hours pass before the answer.
        $this->travel(2)->hours();
        $this->postMessage($memo, $this->commissioner, ['kind' => 'response', 'answers_message_id' => $query->id, 'body' => 'Use the ICT recurrent line.'])
            ->assertSessionHasNoErrors();

        $assignee->refresh();
        $this->assertNull($assignee->paused_at);
        $this->assertSame(120, (int) $assignee->paused_minutes);
        $this->assertTrue($assignee->due_at->greaterThan($dueBefore), 'Paused time is added back to the deadline.');
        $this->assertNotNull($queried->refresh()->completed_at);
        $response = MemoMessage::query()->where('kind', MemoMessageKind::Response->value)->firstOrFail();
        $this->assertSame('direct', $response->audience);
        $this->assertSame($this->acIct->id, $response->direct_position_id);

        $events = $memo->history()->orderBy('sequence')->get()->map(fn ($entry) => $entry->event)->all();
        foreach ([MemoEventType::QueryPosted, MemoEventType::ClockPaused, MemoEventType::QueryAnswered, MemoEventType::ClockResumed] as $event) {
            $this->assertContains($event, $events);
        }
    }

    public function test_a_direct_message_and_its_file_are_hidden_from_other_parties(): void
    {
        $memo = $this->memoToLeit(['cc' => [$this->psOffice->id]]);
        $this->minute($memo)->assertSessionHasNoErrors();

        $this->actingAs($this->ac)->post(route('ememo.actions.message', $memo), [
            'kind' => 'reply', 'audience' => 'direct', 'direct_position_id' => $this->cLeit->id, 'body' => 'Private note for the Commissioner.',
            'files' => [UploadedFile::fake()->create('quote.pdf', 20, 'application/pdf')],
        ])->assertSessionHasNoErrors();
        $file = MemoAttachment::query()->whereNotNull('message_id')->firstOrFail();

        $this->actingAs($this->commissioner)->get(route('ememo.show', $memo))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memo.thread.messages', fn ($messages) => collect($messages)->contains('body', 'Private note for the Commissioner.')));
        $this->actingAs($this->hrmHead)->get(route('ememo.show', $memo))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memo.thread.messages', fn ($messages) => ! collect($messages)->contains('body', 'Private note for the Commissioner.')));

        $this->actingAs($this->commissioner)->get(route('ememo.attachments.download', [$memo, $file]))->assertOk();
        $this->actingAs($this->hrmHead)->get(route('ememo.attachments.download', [$memo, $file]))->assertForbidden();
    }

    public function test_a_correction_is_a_new_message_and_the_original_is_untouched(): void
    {
        $memo = $this->memoToLeit();
        $this->postMessage($memo, $this->commissioner, ['kind' => 'reply', 'body' => 'We need three units.'])->assertSessionHasNoErrors();
        $original = MemoMessage::query()->where('kind', MemoMessageKind::Reply->value)->firstOrFail();

        $this->postMessage($memo, $this->commissioner, ['kind' => 'correction', 'corrects_message_id' => $original->id, 'body' => 'Correction: two units.'])
            ->assertSessionHasNoErrors();
        $this->assertSame('We need three units.', $original->refresh()->body);
        $correction = MemoMessage::query()->where('kind', MemoMessageKind::Correction->value)->firstOrFail();
        $this->assertSame($original->id, $correction->corrects_message_id);

        // Only your own message can be corrected, and nobody can edit or delete either one.
        $this->postMessage($memo, $this->hrmHead, ['kind' => 'correction', 'corrects_message_id' => $original->id, 'body' => 'Not mine.'])
            ->assertSessionHasErrors();
        $this->expectException(LogicException::class);
        $original->update(['body' => 'Changed']);
    }

    public function test_copied_offices_comment_only_when_the_sender_invited_comments(): void
    {
        $closed = $this->memoToLeit(['cc' => [$this->psOffice->id], 'allow_cc_comment' => false]);
        $this->postMessage($closed, $this->ps, ['kind' => 'comment', 'body' => 'Noted.'])->assertForbidden();

        $open = $this->memoToLeit(['cc' => [$this->psOffice->id], 'allow_cc_comment' => true]);
        $this->postMessage($open, $this->ps, ['kind' => 'comment', 'body' => 'Noted.'])->assertSessionHasNoErrors();
        $this->postMessage($open, $this->ps, ['kind' => 'reply', 'body' => 'A reply.'])->assertSessionHasErrors('kind');
    }

    public function test_progress_on_a_linked_assignment_posts_feedback_in_the_thread(): void
    {
        $memo = $this->memoToLeit();
        $this->minute($memo, ['targets' => [['type' => 'user', 'id' => $this->itoUser->id]], 'create_task' => true])->assertRedirect()->assertSessionHasNoErrors();
        $link = MemoTaskLink::query()->where('memo_id', $memo->id)->firstOrFail();
        $task = Task::query()->findOrFail($link->task_id);
        $this->assertContains($memo->reference, [str($task->title)->before(':')->toString()]);

        app(TaskService::class)->updateProgress($this->itoUser, $task, ['status' => TaskStatus::InProgress->value, 'progress' => 40, 'note' => 'Quotations requested.']);

        $feedback = MemoMessage::query()->where('memo_id', $memo->id)->where('kind', MemoMessageKind::Feedback->value)->get();
        $this->assertCount(1, $feedback);
        $this->assertStringContainsString('Quotations requested.', $feedback->first()->body);
        $this->assertSame($this->itoUser->id, $feedback->first()->author_user_id);
        $this->assertContains(MemoEventType::TaskFeedback, $memo->history()->get()->map(fn ($entry) => $entry->event)->all());

        // The assignment shows where it came from to people who can open the memo.
        $this->actingAs($this->itoUser)->get(route('tasks.show', $task))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('selectedTask.memo_origin.reference', $memo->reference));
    }

    public function test_external_input_bring_up_pauses_the_clock_until_the_date(): void
    {
        $memo = $this->memoToLeit();
        $clock = $this->holderClock($memo);
        $folder = fn () => $this->actingAs($this->commissioner)->get(route('ememo.folders.show', 'pending'));

        $folder()->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1));
        $this->actingAs($this->commissioner)->post(route('ememo.actions.bring-up', $memo), ['bring_up_on' => '2026-12-14', 'reason' => 'external_input'])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($clock->refresh()->paused_at);
        $folder()->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0));
        $this->actingAs($this->commissioner)->get(route('ememo.folders.show', 'bu'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1));

        $this->travelTo(CarbonImmutable::parse('2026-12-14 08:30', config('ememo.timezone')));
        $this->assertSame(1, app(MemoBringUpService::class)->fireDue());
        $this->assertNull($clock->refresh()->paused_at);
        $folder()->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1));
        $this->assertContains(MemoEventType::BringUpFired, $memo->history()->get()->map(fn ($entry) => $entry->event)->all());
    }

    public function test_flags_and_saved_filters_are_personal(): void
    {
        $memo = $this->memoToLeit(['subject' => 'Biometric systems']);
        $this->actingAs($this->commissioner)->post(route('ememo.actions.flag', $memo))->assertSessionHasNoErrors();
        $this->actingAs($this->commissioner)->get(route('ememo.folders.show', 'flagged'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1));
        $this->actingAs($this->hrmHead)->get(route('ememo.folders.show', 'flagged'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0));

        $this->actingAs($this->commissioner)->post(route('ememo.filters.store'), ['name' => 'Biometrics', 'folder' => 'inbox', 'filters' => ['q' => 'biometric']])
            ->assertSessionHasNoErrors();
        $this->actingAs($this->commissioner)->get(route('ememo.folders.show', ['inbox', 'q' => 'biometric']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1)->has('savedFilters', 1)->where('rows.0.unread', true));
        $this->actingAs($this->commissioner)->get(route('ememo.folders.show', ['inbox', 'q' => 'nothing like this']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 0));
        $this->actingAs($this->hrmHead)->get(route('ememo.folders.show', 'inbox'))->assertInertia(fn (AssertableInertia $page) => $page->has('savedFilters', 0));

        $this->actingAs($this->commissioner)->get(route('ememo.folders.show', 'nonsense'))->assertNotFound();
    }

    public function test_folder_queries_do_not_grow_with_the_number_of_memos(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->commissioner)->get(route('ememo.folders.show', 'inbox'))->assertOk();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->memoToLeit(['subject' => 'First']);
        $this->memoToLeit(['subject' => 'Second']);
        $count(); // Warm up: settings and permissions load once per process.
        $few = $count();
        foreach (range(1, 4) as $i) {
            $this->memoToLeit(['subject' => "More {$i}"]);
        }
        $many = $count();

        $this->actingAs($this->commissioner)->get(route('ememo.folders.show', 'inbox'))->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 6));
        $this->assertSame($few, $many, "Folder page ran {$few} queries for 2 memos but {$many} for 6.");
    }
}
