<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoEventType;
use App\Enums\EMemo\MemoMessageKind;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Exceptions\ImmutableRecordException;
use App\Models\AuditLog;
use App\Models\EMemo\MemoDecision;
use App\Models\EMemo\MemoHistoryEntry;
use App\Models\EMemo\MemoMessage;
use App\Models\PrincipalDelegate;
use App\Models\RecipientAlias;
use App\Models\User;
use App\Services\DelegatedRecordingService;
use App\Services\EMemo\MemoHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\EMemo\Concerns\BuildsEMemoFixtures;
use Tests\TestCase;

/** FR-11.2: the memo history is append-only; nobody edits or deletes it, administrators included. */
class MemoHistoryTest extends TestCase
{
    use BuildsEMemoFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEMemo();
    }

    private function history(): MemoHistory
    {
        return app(MemoHistory::class);
    }

    public function test_entries_are_numbered_and_chained(): void
    {
        $memo = $this->memo();
        $actor = User::factory()->create(['full_name' => 'Commissioner LEIT']);

        $first = $this->history()->record($memo, MemoEventType::Created, $actor);
        $second = $this->history()->record($memo, MemoEventType::Dispatched, $actor, ['reference' => 'MoES/LEIT/MEMO/2026/0145']);

        $this->assertSame([1, 2], [$first->sequence, $second->sequence]);
        $this->assertNull($first->prev_hash);
        $this->assertSame($first->hash, $second->prev_hash);
        $this->assertSame('Commissioner LEIT', $second->actor_name_snapshot);
        $this->assertSame(['valid' => true, 'entries' => 2, 'broken_at' => null, 'reason' => null], $this->history()->verify($memo));
    }

    public function test_entries_cannot_be_changed_or_deleted_through_the_application(): void
    {
        $memo = $this->memo();
        $entry = $this->history()->record($memo, MemoEventType::Created);

        $attempts = [
            'model update' => fn () => $entry->update(['actor_name_snapshot' => 'Someone else']),
            'model delete' => fn () => $entry->delete(),
            'bulk update' => fn () => MemoHistoryEntry::query()->where('memo_id', $memo->id)->update(['event' => 'closed']),
            'bulk delete' => fn () => MemoHistoryEntry::query()->where('memo_id', $memo->id)->delete(),
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail("{$name} was allowed");
            } catch (ImmutableRecordException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('created', $entry->fresh()->event->value);
    }

    public function test_no_one_is_authorised_to_change_history_not_even_a_system_administrator(): void
    {
        $admin = User::factory()->role(Role::Sysadmin)->create();
        $entry = $this->history()->record($this->memo(), MemoEventType::Created);

        $this->assertFalse(Gate::forUser($admin)->allows('update', $entry));
        $this->assertFalse(Gate::forUser($admin)->allows('delete', $entry));
        $this->assertFalse(Gate::forUser($admin)->allows('changeHistory', $entry->memo));
    }

    public function test_tampering_with_the_database_directly_is_detected(): void
    {
        $memo = $this->memo(['reference' => null]);
        foreach ([MemoEventType::Created, MemoEventType::Dispatched, MemoEventType::Opened] as $event) {
            $this->history()->record($memo, $event);
        }

        DB::table('memo_events')->where('memo_id', $memo->id)->where('sequence', 2)->update(['actor_name_snapshot' => 'Forged']);
        $this->assertSame(['valid' => false, 'entries' => 2, 'broken_at' => 2, 'reason' => 'An entry was changed.'], $this->history()->verify($memo));
        $this->artisan('ememo:verify-history')->assertFailed();
    }

    public function test_a_removed_entry_is_detected(): void
    {
        $memo = $this->memo();
        foreach ([MemoEventType::Created, MemoEventType::Dispatched, MemoEventType::Opened] as $event) {
            $this->history()->record($memo, $event);
        }

        DB::table('memo_events')->where('memo_id', $memo->id)->where('sequence', 3)->delete();

        $this->assertFalse($this->history()->verify($memo)['valid']);
        $this->artisan('ememo:verify-history')->assertFailed();
    }

    public function test_intact_histories_pass_the_verification_command(): void
    {
        $this->history()->record($this->memo(), MemoEventType::Created);

        $this->artisan('ememo:verify-history')->expectsOutputToContain('All intact')->assertSuccessful();
    }

    public function test_a_delegate_is_recorded_as_acting_on_behalf_of_the_principal(): void
    {
        $ps = User::factory()->role(Role::Ps)->create(['full_name' => 'Jane Principal']);
        $pa = User::factory()->role(Role::Officer)->create(['full_name' => 'Gloria Assistant']);
        $assignment = PrincipalDelegate::query()->create(['principal_user_id' => $ps->id, 'delegate_user_id' => $pa->id, 'active' => true, 'starts_on' => today()]);
        $this->startDelegateSession($ps, $pa, $assignment);

        $entry = $this->history()->record($this->memo(), MemoEventType::PlacedBeforePrincipal, $ps);

        $this->assertSame($pa->id, $entry->actor_user_id);
        $this->assertSame('Gloria Assistant', $entry->actor_name_snapshot);
        $this->assertSame($ps->id, $entry->on_behalf_of_user_id);
        $this->assertSame('Jane Principal', $entry->on_behalf_of_name_snapshot);
    }

    public function test_an_acting_officer_is_labelled_with_the_office_they_act_in(): void
    {
        $unit = $this->unit('Directorate of Basic and Secondary Education', 'DBSE');
        $director = $this->position($unit, 'Director – Basic and Secondary Education', 20);
        RecipientAlias::query()->create(['alias' => 'D/BSE', 'target_type' => $director::class, 'target_id' => $director->id, 'active' => true]);
        $actor = User::factory()->create(['full_name' => 'Commissioner LEIT']);

        $entry = $this->history()->record($this->memo(), MemoEventType::Minuted, $actor, [], $director, $director);

        $this->assertSame('by Commissioner LEIT, acting D/BSE', $entry->acting_label);
        $this->assertSame($director->id, $entry->acting_position_id);
    }

    public function test_security_relevant_events_are_also_written_to_the_audit_log(): void
    {
        $memo = $this->memo(['reference' => null]);
        $this->history()->record($memo, MemoEventType::Opened);
        $this->history()->record($memo, MemoEventType::AttachmentDownloaded, null, ['attachment' => 'Quotation_A.pdf']);

        $logs = AuditLog::query()->where('category', 'ememo')->get();
        $this->assertCount(1, $logs);
        $this->assertSame('attachment_downloaded', $logs->first()->metadata_json['event']);
    }

    public function test_thread_messages_and_decisions_are_immutable_too(): void
    {
        $memo = $this->memo();
        $message = MemoMessage::query()->create([
            'memo_id' => $memo->id, 'kind' => MemoMessageKind::Query, 'author_name_snapshot' => 'C/HRM',
            'body' => 'Which budget line will fund the UGX 9,600,000?', 'created_at' => now(),
        ]);
        $decision = MemoDecision::query()->create([
            'memo_id' => $memo->id, 'outcome' => 'approved', 'decided_by_name_snapshot' => 'PS', 'recorded_at' => now(),
        ]);

        foreach ([fn () => $message->update(['body' => 'Edited']), fn () => $message->delete(), fn () => $decision->update(['outcome' => 'not_approved']), fn () => $decision->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('An immutable record was changed');
            } catch (ImmutableRecordException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_dispatched_memos_are_never_deleted_but_drafts_can_be_discarded(): void
    {
        $draft = $this->memo(['status' => MemoStatus::Draft, 'dispatched_at' => null]);
        $draft->delete();
        $this->assertSoftDeleted($draft);

        $dispatched = $this->memo();
        $this->expectException(ImmutableRecordException::class);
        $dispatched->delete();
    }

    private function startDelegateSession(User $principal, User $delegate, PrincipalDelegate $assignment): void
    {
        $request = request();
        $session = app('session')->driver();
        $session->start();
        $request->setLaravelSession($session);
        $session->put(DelegatedRecordingService::KEY, [
            'assignment_id' => $assignment->id,
            'delegate_id' => $delegate->id,
            'principal_id' => $principal->id,
            'delegate_version' => 0,
        ]);
        $request->setUserResolver(fn () => $principal);
    }
}
