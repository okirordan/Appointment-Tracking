<?php

namespace Tests\Feature\Positions;

use App\Models\AnnotationTitle;
use App\Models\CorrespondenceForward;
use App\Models\CorrespondenceUpdate;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoDecision;
use App\Models\EMemo\MemoMessage;
use App\Models\EMemo\MemoMinute;
use App\Models\EMemo\MemoMinuteTarget;
use App\Models\MailRecord;
use App\Models\Position;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoPresenter;
use App\Services\Mail\MailRecordLabels;
use App\Services\Mail\MailRecordPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Issued memos and letters read the same after a post is renamed or changes hands. */
class HistoricalLabelsTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->offices();
    }

    public function test_an_issued_memo_is_unchanged_when_its_posts_are_renamed_and_reassigned(): void
    {
        $memo = $this->sendAs($this->itoUser, $this->ito, [$this->cLeit], ['thru' => [$this->pito->id]]);
        $this->actingAs($this->pitoUser)->post(route('ememo.actions.endorse', $memo), ['note' => 'Supported.'])->assertSessionHasNoErrors();
        $message = MemoMessage::query()->create([
            'memo_id' => $memo->id, 'kind' => 'query', 'audience' => 'direct', 'direct_position_id' => $this->ito->id,
            'author_user_id' => $this->commissioner->id, 'author_name_snapshot' => $this->commissioner->full_name,
            'author_position_id' => $this->cLeit->id, 'author_label_snapshot' => 'C/LEIT', 'body' => 'How many?', 'created_at' => now(),
        ]);
        $minute = MemoMinute::query()->create(['message_id' => $message->id, 'memo_id' => $memo->id, 'action_type' => 'for_comment', 'create_task' => false, 'created_at' => now()]);
        MemoMinuteTarget::query()->create(['minute_id' => $minute->id, 'position_id' => $this->pito->id]);
        MemoDecision::query()->create([
            'memo_id' => $memo->id, 'decision_for' => 'holder', 'outcome' => 'approved', 'decided_by_user_id' => $this->commissioner->id,
            'decided_by_position_id' => $this->cLeit->id, 'decided_by_name_snapshot' => $this->commissioner->full_name,
            'recorded_by_user_id' => $this->commissioner->id, 'recorded_at' => now(),
        ]);

        $before = $this->memoLabels($memo);
        $this->assertSame('ITO', $before['address']['from_parts']['role']);
        $this->assertSame('PITO', $before['endorsements'][0]['short_title']);
        $this->assertSame('Commissioner – LEIT', $before['decisions'][0]['office']);
        $this->assertSame('IT Officer', $before['messages'][0]['direct_to']);
        $this->assertSame(['Principal IT Officer'], $before['messages'][0]['minute']['to']);

        Position::query()->whereKey([$this->ito->id, $this->pito->id, $this->cLeit->id])->get()
            ->each(fn (Position $post) => $post->update(['title' => "Renamed {$post->id}"]));
        UserPosition::query()->where('position_id', $this->pito->id)->update(['active' => false, 'ends_at' => now()]);
        $this->holder($this->pito);

        $this->assertSame($before, $this->memoLabels($memo));
    }

    public function test_an_old_letter_is_unchanged_when_titles_and_holders_change(): void
    {
        [$mail, $title, $holder] = $this->letter();
        $before = $this->mailLabels($mail);
        $this->assertSame('C/OLD', $before['sender_display']);
        $this->assertSame('C/OLD', $before['forward_origin_title']['shorthand']);

        $title->update(['shorthand' => 'C/NEW', 'full_title' => 'Commissioner New Name']);
        UserPosition::query()->where('user_id', $holder->id)->update(['active' => false, 'ends_at' => now()]);
        $holder->update(['title' => 'Something else']);

        $this->assertSame($before, $this->mailLabels($mail));
    }

    public function test_correcting_one_party_keeps_the_label_of_the_other(): void
    {
        [$mail, $title] = $this->letter();
        $title->update(['shorthand' => 'C/NEW']);

        $mail->refresh()->update(['recipient_name' => 'Stores', 'recipient_annotation_title_id' => null, 'recipient_staff_user_id' => null]);

        $labels = $this->mailLabels($mail);
        $this->assertSame('Stores', $labels['addressee_display']);
        $this->assertSame('C/OLD', $labels['sender_display']);
    }

    public function test_the_command_stores_what_existing_mail_shows_and_touches_nothing_else(): void
    {
        [$mail, $title] = $this->letter();
        foreach (['mail_records', 'correspondence_forwards', 'correspondence_updates', 'correspondence_recipients'] as $table) {
            DB::table($table)->update(['display_labels' => null]);
        }
        $mail->delete();
        $row = (array) DB::table('mail_records')->find($mail->id);
        $shown = $this->mailLabels($mail);
        $this->assertFalse(app(MailRecordLabels::class)->isComplete());

        $this->artisan('ats:store-mail-labels', ['--batch' => 1])->assertSuccessful();

        $this->assertTrue(app(MailRecordLabels::class)->isComplete());
        $after = (array) DB::table('mail_records')->find($mail->id);
        $this->assertNotNull($after['display_labels']);
        $this->assertSame([...$row, 'display_labels' => null], [...$after, 'display_labels' => null]);
        $title->update(['shorthand' => 'C/NEW']);
        $this->assertSame($shown, $this->mailLabels($mail));
        $this->artisan('ats:store-mail-labels')->expectsOutputToContain('already has its labels')->assertSuccessful();
        $this->assertSame($after, (array) DB::table('mail_records')->find($mail->id));
    }

    /** @return array{0: MailRecord, 1: AnnotationTitle, 2: User} */
    private function letter(): array
    {
        $title = AnnotationTitle::query()->create(['shorthand' => 'C/OLD', 'full_title' => 'Commissioner Old Name', 'active' => true]);
        $holder = $this->holder($this->position($this->leit, 'Commissioner Old Name', 20));
        $mail = MailRecord::factory()->incoming()->create([
            'source_type' => 'internal', 'annotation_title_id' => $title->id, 'sender_name' => 'Commissioner Old Name',
            'destination_type' => 'internal', 'recipient_staff_user_id' => $holder->id, 'recipient_name' => $holder->full_name,
        ]);
        $forward = CorrespondenceForward::query()->create([
            'correspondence_id' => $mail->refresh()->correspondence_id, 'forwarded_by_user_id' => $this->ps->id,
            'origin_annotation_title_id' => $title->id, 'recipient_annotation_title_id' => $title->id, 'status' => 'sent', 'forwarded_at' => now(),
        ]);
        $forward->recipients()->create([
            'correspondence_id' => $mail->correspondence_id, 'recipient_type' => 'to', 'purpose' => 'information', 'target_type' => 'individual',
            'user_id' => $holder->id, 'recipient_name_snapshot' => $holder->full_name, 'active' => true, 'added_by_user_id' => $this->ps->id, 'added_at' => now(),
        ]);
        foreach ([['correspondence_forward_id' => $forward->id], ['destination_annotation_title_id' => $title->id], ['destination_user_id' => $holder->id], ['destination_office_snapshot' => 'Commissioner Old Name']] as $route) {
            CorrespondenceUpdate::query()->create([
                'correspondence_id' => $mail->correspondence_id, 'type' => 'note', 'entry_method' => 'basic_correspondence', 'body' => 'For your action',
                'performed_by_name_snapshot' => 'Registry', 'performed_by_office_snapshot' => 'Commissioner Old Name', ...$route,
            ]);
        }

        return [$mail, $title, $holder];
    }

    /** @return array<string, mixed> */
    private function mailLabels(MailRecord $mail): array
    {
        $detail = app(MailRecordPresenter::class)->detail(MailRecord::withTrashed()->findOrFail($mail->id), null, $this->ps);

        return array_intersect_key($detail, array_flip([
            'sender_display', 'addressee_display', 'basic_route_display', 'forward_origin_title', 'basic_office_name', 'basic_correspondences',
        ]));
    }

    /** @return array<string, mixed> */
    private function memoLabels(Memo $memo): array
    {
        $detail = app(MemoPresenter::class)->detail(Memo::query()->findOrFail($memo->id), $this->commissioner);

        return [
            ...array_intersect_key($detail, array_flip(['address', 'endorsements', 'decisions', 'route', 'tracker', 'flow', 'submitted'])),
            'messages' => $detail['thread']['messages'],
        ];
    }
}
