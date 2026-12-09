<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoTag;
use App\Enums\Role;
use App\Mail\SystemNotificationMail;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoMessage;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\SecretaryOfficeAttachment;
use App\Models\Setting;
use App\Models\User;
use App\Services\EMemo\MemoClockMonitor;
use App\Services\EMemo\MemoClockService;
use App\Services\EMemo\MemoDailyService;
use App\Services\EMemo\MemoSearchIndexer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\EMemo\Concerns\UsesEMemoOffices;
use Tests\TestCase;

/** Phase 6: notifications and email rules, clocks and escalation (BR-14), digest, reminders and search (E9, E10). */
class MemoNotificationTest extends TestCase
{
    use RefreshDatabase;
    use UsesEMemoOffices;

    private const BODY_MARKER = 'face recognition biometric';

    protected function setUp(): void
    {
        parent::setUp();
        $this->offices();
        Mail::fake();
        foreach ([
            'email_notifications_enabled' => '1', 'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => '587',
            'mail_smtp_encryption' => 'tls', 'mail_from_address' => 'ats@example.test', 'mail_from_name' => 'ATS',
        ] as $key => $value) {
            Setting::put($key, $value);
        }
        foreach (['ps', 'commissioner', 'ac', 'pitoUser', 'itoUser', 'hrmHead'] as $name) {
            $this->{$name}->forceFill(['email' => "{$name}@example.test"])->save();
        }
    }

    /** @return Collection<int, Notification> */
    private function memoAlerts(User $user)
    {
        return Notification::query()->where('user_id', $user->id)->where('category', 'memo_updates')->orderBy('id')->get();
    }

    public function test_the_receiving_office_is_told_and_the_email_never_carries_the_body(): void
    {
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct], ['subject' => 'Biometric systems', 'cc' => [$this->pito->id]]);

        $alert = $this->memoAlerts($this->ac)->sole();
        $this->assertSame('memo_received', $alert->type);
        $this->assertSame('New memo: Biometric systems', $alert->message);
        $this->assertStringContainsString($memo->reference, $alert->detail);
        $this->assertStringContainsString('From', $alert->detail);
        $this->assertStringContainsString('Normal', $alert->detail);
        $this->assertSame($memo->id, $alert->related_memo_id);
        $this->assertSame('memo_copied', $this->memoAlerts($this->pitoUser)->sole()->type);
        $this->assertCount(0, $this->memoAlerts($this->hrmHead), 'The sender is not told about their own action.');

        Mail::assertSent(SystemNotificationMail::class, fn (SystemNotificationMail $mail) => $mail->hasTo($this->ac->email)
            && $mail->heading === 'New memo: Biometric systems'
            && ! str_contains((string) $mail->detail, self::BODY_MARKER)
            && ! str_contains($mail->render(), self::BODY_MARKER));

        // The bell opens the memo for a party, and refuses anyone else.
        $this->actingAs($this->ac)->get(route('notifications.open', $alert->id))->assertRedirect(route('ememo.show', $memo));
        $stranger = User::factory()->role(Role::Officer)->create();
        $copy = Notification::query()->create([...$alert->only(['type', 'category', 'message', 'detail', 'related_memo_id', 'action_url']), 'user_id' => $stranger->id, 'created_at' => now()]);
        $this->actingAs($stranger)->get(route('notifications.open', $copy->id))->assertRedirect()->assertSessionHas('error');
    }

    public function test_a_confidential_memo_alerts_only_its_parties_and_its_email_says_nothing(): void
    {
        $pa = User::factory()->role(Role::Secretary)->create();
        SecretaryOfficeAttachment::query()->create([
            'secretary_user_id' => $pa->id, 'supervisor_user_id' => $this->ps->id, 'organizational_unit_id' => $this->ops->id,
            'official_job_title' => 'PA to the PS', 'starts_at' => now()->subYear(), 'active' => true,
        ]);
        $this->sendAs($this->hrmHead, $this->cHrm, [$this->psOffice], ['confidential' => true, 'subject' => 'Disciplinary matter']);

        $this->assertCount(0, $this->memoAlerts($pa), 'The gateway never hears of a confidential memo.');
        $alert = $this->memoAlerts($this->ps)->sole();
        $this->assertTrue($alert->sensitive);
        $this->assertStringNotContainsString('Disciplinary', $alert->message);
        Mail::assertSent(SystemNotificationMail::class, fn (SystemNotificationMail $mail) => $mail->hasTo($this->ps->email)
            && $mail->heading === 'You have a new secure ATS notification');
        Mail::assertNotSent(SystemNotificationMail::class, fn (SystemNotificationMail $mail) => str_contains($mail->heading, 'Disciplinary'));
    }

    public function test_clocks_turn_orange_then_red_escalate_once_and_the_memo_shows_the_worst_tag(): void
    {
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct, $this->pito]);
        $monitor = app(MemoClockMonitor::class);
        $clocks = MemoClock::query()->where('memo_id', $memo->id)->get()->keyBy('position_id');

        // 3.75 of 5 working days used: orange (threshold 75%).
        $this->travelTo(CarbonImmutable::parse('2026-12-15 08:00', config('ememo.timezone')));
        $monitor->tick();
        $this->assertSame(MemoTag::Orange, $clocks[$this->acIct->id]->fresh()->tag);
        $this->assertSame('memo_due_soon', $this->memoAlerts($this->ac)->last()->type);

        // The PITO acts; the AC/ICT's clock goes red at the due time and is escalated to C/LEIT.
        app(MemoClockService::class)->complete($memo, [], $this->pito->id);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:05', config('ememo.timezone')));
        $first = $monitor->tick();
        $this->assertSame(1, $first['escalated']);
        $clock = $clocks[$this->acIct->id]->fresh();
        $this->assertSame(MemoTag::Red, $clock->tag);
        $this->assertSame($this->cLeit->id, $clock->escalated_to_position_id);
        $this->assertSame(MemoTag::Red, $memo->fresh()->current_tag, 'The memo shows its worst open clock.');
        $this->assertSame('memo_escalation', $this->memoAlerts($this->commissioner)->sole()->type);
        $this->assertSame('memo_overdue', $this->memoAlerts($this->ac)->last()->type);

        // BR-14: running the tick again, even days later, never escalates twice.
        $monitor->tick();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 10:05', config('ememo.timezone')));
        $later = $monitor->tick();
        $this->assertSame(0, $later['escalated']);
        $this->assertSame(1, $memo->history()->where('event', MemoEventType::Escalated->value)->count());
        $this->assertCount(1, $this->memoAlerts($this->commissioner));
        // ...but the holder is reminded while it stays overdue.
        $this->assertSame(1, $later['reminded']);
        $this->assertSame('memo_reminder', $this->memoAlerts($this->ac)->last()->type);

        $this->artisan('ememo:tick')->assertSuccessful();
    }

    public function test_an_overdue_confidential_memo_is_escalated_without_revealing_it_to_the_supervisor(): void
    {
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct], ['confidential' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:05', config('ememo.timezone')));
        app(MemoClockMonitor::class)->tick();

        $this->assertSame($this->cLeit->id, MemoClock::query()->where('memo_id', $memo->id)->value('escalated_to_position_id'));
        $this->assertCount(0, $this->memoAlerts($this->commissioner));
        $this->actingAs($this->commissioner)->get(route('ememo.show', $memo))->assertForbidden();
    }

    public function test_the_digest_holds_routine_emails_but_urgent_ones_still_go_at_once(): void
    {
        NotificationPreference::query()->updateOrCreate(['user_id' => $this->ac->id], ['memo_digest' => true]);

        $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct], ['subject' => 'Routine report']);
        Mail::assertNotSent(SystemNotificationMail::class, fn (SystemNotificationMail $mail) => $mail->hasTo($this->ac->email));
        $this->assertCount(1, $this->memoAlerts($this->ac), 'The alert is still in the app.');

        $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct], ['subject' => 'Server room flooding', 'priority' => 'very_urgent']);
        Mail::assertSent(SystemNotificationMail::class, fn (SystemNotificationMail $mail) => $mail->hasTo($this->ac->email) && str_contains($mail->heading, 'Server room flooding'));

        $sent = app(MemoDailyService::class)->digests(CarbonImmutable::now());
        $this->assertSame(1, $sent);
        Mail::assertSent(SystemNotificationMail::class, fn (SystemNotificationMail $mail) => $mail->hasTo($this->ac->email)
            && $mail->heading === 'Your e-Memo digest: 1 update'
            && str_contains((string) $mail->detail, 'Routine report')
            && ! str_contains((string) $mail->detail, self::BODY_MARKER));
    }

    public function test_search_finds_body_text_but_never_direct_messages_or_memos_the_person_cannot_see(): void
    {
        $memo = $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct], ['subject' => 'Requisition']);
        $this->sendAs($this->hrmHead, $this->cHrm, [$this->cLeit], ['confidential' => true, 'subject' => 'Other', 'body_html' => '<p>Zebracorn appraisal</p>']);
        MemoMessage::query()->create([
            'memo_id' => $memo->id, 'kind' => 'comment', 'audience' => 'direct', 'direct_position_id' => $this->acIct->id,
            'author_name_snapshot' => 'C/HRM', 'body' => 'Quokkalicious aside', 'created_at' => now(),
        ]);
        app(MemoSearchIndexer::class)->index($memo);

        $search = fn (User $user, string $q) => $this->actingAs($user)->get(route('ememo.dashboard', ['q' => $q]))->viewData('page')['props']['results'] ?? [];
        $uuids = fn ($results) => collect($results['rows'] ?? $results)->pluck('uuid')->all();

        $this->assertSame([$memo->uuid], $uuids($search($this->ac, 'biometric attendance')), 'Body text is searchable.');
        $this->assertSame([], $uuids($search($this->ac, 'Quokkalicious')), 'Direct messages are not indexed.');
        $this->assertSame([], $uuids($search($this->ac, 'Zebracorn')), 'A confidential memo is invisible to non-parties.');
        $this->assertCount(1, $uuids($search($this->commissioner, 'Zebracorn')));

        $this->artisan('ememo:reindex')->assertSuccessful();
    }

    public function test_pending_offices_are_reminded_daily_and_on_request(): void
    {
        $memo = $this->sendAs($this->commissioner, $this->cLeit, [$this->cHrm, $this->acIct], ['type' => 'circular', 'action_required' => 'for_information']);
        $this->assertSame('memo_acknowledge', $this->memoAlerts($this->hrmHead)->sole()->type);

        // Not before a working day has passed.
        $daily = app(MemoDailyService::class);
        $this->assertSame(0, $daily->acknowledgements(CarbonImmutable::now()));
        $this->travelTo(CarbonImmutable::parse('2026-12-10 10:30', config('ememo.timezone')));
        $this->assertSame(2, $daily->acknowledgements(CarbonImmutable::now()));
        $this->assertSame(0, $daily->acknowledgements(CarbonImmutable::now()), 'Once a day.');

        // "Remind pending" on the coverage page: the sender may, someone else may not; once an hour.
        $this->actingAs($this->hrmHead)->post(route('ememo.circulars.remind', $memo))->assertForbidden();
        $this->actingAs($this->commissioner)->get(route('ememo.circulars.coverage', $memo))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRemind', true));
        $this->actingAs($this->commissioner)->post(route('ememo.circulars.remind', $memo))->assertSessionHas('success', 'Reminded 2 officers.');
        $this->actingAs($this->commissioner)->post(route('ememo.circulars.remind', $memo))
            ->assertSessionHas('success', 'Every office has acknowledged, or has already been reminded this hour.');
    }

    public function test_the_supervisor_hears_about_a_coverage_gap_once_a_day(): void
    {
        $vacant = $this->position($this->leit, 'Senior IT Officer', 50, supervisor: $this->acIct);
        $this->sendAs($this->hrmHead, $this->cHrm, [$vacant]);

        $daily = app(MemoDailyService::class);
        $this->assertSame(1, $daily->coverageGaps(CarbonImmutable::now()));
        $this->assertSame(0, $daily->coverageGaps(CarbonImmutable::now()));
        $alert = $this->memoAlerts($this->ac)->sole();
        $this->assertSame('memo_coverage_gap', $alert->type);
        $this->assertStringContainsString('1 open memo', $alert->message);
        $this->assertSame(route('ememo.acting.index'), $alert->action_url);

        $this->artisan('ememo:daily')->assertSuccessful();
    }

    public function test_memo_alerts_can_be_switched_off_and_the_digest_chosen(): void
    {
        $this->actingAs($this->ac)->get(route('notifications.settings'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('memoEnabled', true)->where('preferences.memo_updates', true));
        $this->actingAs($this->ac)->put(route('notifications.preferences.update'), [
            'in_app_enabled' => true, 'browser_enabled' => false, 'email_enabled' => true, 'new_assignments' => true,
            'assignment_views' => true, 'deadline_reminders' => true, 'completion_notifications' => true,
            'correspondence_updates' => true, 'annotation_updates' => true, 'office_correspondence' => true,
            'memo_updates' => false, 'memo_digest' => true,
        ])->assertSessionHasNoErrors();

        $this->sendAs($this->hrmHead, $this->cHrm, [$this->acIct]);
        $this->assertCount(0, $this->memoAlerts($this->ac));
        $this->assertTrue(Memo::query()->exists());
    }
}
