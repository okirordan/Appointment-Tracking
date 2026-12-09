<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoClockKind;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoClock;
use App\Models\EMemo\MemoGateway;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\PrincipalDelegate;
use App\Models\SecretaryOfficeAttachment;
use App\Models\User;
use App\Services\DelegatedRecordingService;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\EMemo\Concerns\BuildsEMemoFixtures;
use Tests\TestCase;

/** Confidentiality (BR-15), party visibility, drafts and appointment boundaries (SEC-05). */
class MemoVisibilityTest extends TestCase
{
    use BuildsEMemoFixtures, RefreshDatabase;

    private Position $cLeit;

    private Position $pito;

    private Position $cHrm;

    private Position $psPosition;

    private OrganizationalUnit $ops;

    private User $commissionerLeit;

    private User $pitoUser;

    private User $commissionerHrm;

    private User $ps;

    private User $outsider;

    private User $records;

    private User $admin;

    private User $pa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEMemo();

        $leit = $this->unit('Library, E-Learning and Information Technology', 'LEIT');
        $hrm = $this->unit('Human Resource Management', 'HRM');
        $this->ops = $this->unit('Office of the Permanent Secretary', 'OPS', type: 'office');
        $this->cLeit = $this->position($leit, 'Commissioner – LEIT', 20, role: Role::Commissioner);
        $this->pito = $this->position($leit, 'Principal IT Officer', 40);
        $this->cHrm = $this->position($hrm, 'Commissioner – HRM', 20, role: Role::Commissioner);
        $this->psPosition = $this->position($this->ops, 'Permanent Secretary', 10, role: Role::Ps);
        $unrelated = $this->position($hrm, 'Senior HR Officer', 50);

        $this->commissionerLeit = $this->holder($this->cLeit, role: Role::Commissioner);
        $this->pitoUser = $this->holder($this->pito);
        $this->commissionerHrm = $this->holder($this->cHrm, role: Role::Commissioner);
        $this->ps = $this->holder($this->psPosition, role: Role::Ps);
        $this->outsider = $this->holder($unrelated);
        $this->records = User::factory()->role(Role::Clerk)->create();
        $this->admin = User::factory()->role(Role::Sysadmin)->create();

        // The PA is a secretary attached to the Office of the PS, which is the PS's gateway.
        $this->pa = User::factory()->role(Role::Secretary)->create();
        SecretaryOfficeAttachment::query()->create([
            'secretary_user_id' => $this->pa->id, 'supervisor_user_id' => $this->ps->id,
            'organizational_unit_id' => $this->ops->id, 'official_job_title' => 'Personal Assistant to the PS',
            'starts_at' => now()->subYear(), 'active' => true,
        ]);
        MemoGateway::query()->create(['principal_position_id' => $this->psPosition->id, 'gateway_unit_id' => $this->ops->id, 'active' => true]);
    }

    /** Memo 0145 from the prototype: C/LEIT to C/HRM, copied to PITO/LEIT. */
    private function requisition(): Memo
    {
        $memo = $this->memo(['origin_position_id' => $this->cLeit->id, 'created_by_user_id' => $this->commissionerLeit->id]);
        $this->party($memo, MemoPartyRole::From, $this->cLeit);
        $this->party($memo, MemoPartyRole::To, $this->cHrm);
        $this->party($memo, MemoPartyRole::Cc, $this->pito);

        return $memo;
    }

    /** Memo 0221 from the prototype: confidential, C/HRM to PS/ES, bypassing the gateway. */
    private function confidentialMatter(): Memo
    {
        $memo = $this->memo(['confidential' => true, 'origin_position_id' => $this->cHrm->id, 'created_by_user_id' => $this->commissionerHrm->id]);
        $this->party($memo, MemoPartyRole::From, $this->cHrm);
        $this->party($memo, MemoPartyRole::To, $this->psPosition);

        return $memo;
    }

    private function sees(User $user, Memo $memo): bool
    {
        app(MemoActorResolver::class)->flush();

        return Gate::forUser($user)->allows('view', $memo);
    }

    public function test_parties_and_records_see_an_ordinary_memo(): void
    {
        $memo = $this->requisition();

        $this->assertTrue($this->sees($this->commissionerLeit, $memo), 'sender');
        $this->assertTrue($this->sees($this->commissionerHrm, $memo), 'addressee');
        $this->assertTrue($this->sees($this->pitoUser, $memo), 'copied office');
        $this->assertTrue($this->sees($this->records, $memo), 'registry');
        $this->assertFalse($this->sees($this->outsider, $memo), 'unrelated officer');
        $this->assertFalse($this->sees($this->admin, $memo), 'system administrator');
    }

    public function test_every_holder_of_a_shared_office_sees_its_memos(): void
    {
        $memo = $this->requisition();
        $secondPito = $this->holder($this->pito);

        $this->assertTrue($this->sees($secondPito, $memo));
    }

    public function test_a_confidential_memo_is_visible_only_to_its_parties(): void
    {
        $memo = $this->confidentialMatter();
        // Even if a Cc row or a gateway clock existed, neither grants access.
        $this->party($memo, MemoPartyRole::Cc, $this->pito);
        MemoClock::query()->create(['memo_id' => $memo->id, 'kind' => MemoClockKind::Gateway, 'organizational_unit_id' => $this->ops->id, 'started_at' => now(), 'budget_minutes' => 540, 'due_at' => now()->addDay()]);

        $this->assertTrue($this->sees($this->ps, $memo), 'addressee');
        $this->assertTrue($this->sees($this->commissionerHrm, $memo), 'sender');
        $this->assertFalse($this->sees($this->pitoUser, $memo), 'Cc office');
        $this->assertFalse($this->sees($this->pa, $memo), 'gateway PA');
        $this->assertFalse($this->sees($this->records, $memo), 'registry');
        $this->assertFalse($this->sees($this->admin, $memo), 'system administrator');
        $this->assertFalse($this->sees($this->outsider, $memo), 'unrelated officer');
    }

    public function test_the_gateway_sees_ordinary_memos_that_passed_through_it(): void
    {
        $memo = $this->memo(['origin_position_id' => $this->cLeit->id]);
        $this->party($memo, MemoPartyRole::To, $this->psPosition);
        $this->assertFalse($this->sees($this->pa, $memo), 'before the memo reaches the gateway');

        MemoClock::query()->create(['memo_id' => $memo->id, 'kind' => MemoClockKind::Gateway, 'organizational_unit_id' => $this->ops->id, 'started_at' => now(), 'budget_minutes' => 540, 'due_at' => now()->addDay()]);

        $this->assertTrue($this->sees($this->pa, $memo));
    }

    public function test_drafts_are_private_to_the_drafter_until_review(): void
    {
        $draft = $this->memo([
            'status' => MemoStatus::Draft, 'dispatched_at' => null,
            'created_by_user_id' => $this->pitoUser->id, 'origin_position_id' => $this->cLeit->id, 'signatory_position_id' => $this->cLeit->id,
        ]);
        $this->party($draft, MemoPartyRole::To, $this->cHrm);

        $this->assertTrue($this->sees($this->pitoUser, $draft), 'drafter');
        $this->assertFalse($this->sees($this->commissionerHrm, $draft), 'addressee before dispatch');
        $this->assertFalse($this->sees($this->commissionerLeit, $draft), 'signatory before review');
        $this->assertFalse($this->sees($this->records, $draft), 'registry before dispatch');

        $draft->update(['status' => MemoStatus::UnderReview]);
        $this->assertTrue($this->sees($this->commissionerLeit, $draft), 'signatory during review (FR-1.4)');
        $this->assertFalse($this->sees($this->commissionerHrm, $draft), 'addressee during review');
    }

    public function test_an_officer_minuted_by_name_sees_the_memo(): void
    {
        $memo = $this->requisition();
        $ito = User::factory()->create();
        $this->assertFalse($this->sees($ito, $memo));

        $this->party($memo, MemoPartyRole::Minutee, user: $ito);

        $this->assertTrue($this->sees($ito, $memo));
    }

    public function test_acting_appointments_grant_access_only_while_current(): void
    {
        $memo = $this->requisition();
        $current = $this->holder($this->cHrm, acting: true, from: now()->subDay(), to: now()->addDays(5));
        $ended = $this->holder($this->cHrm, acting: true, from: now()->subMonth(), to: now()->subDay());
        $future = $this->holder($this->cHrm, acting: true, from: now()->addDay(), to: now()->addWeek());

        $this->assertTrue($this->sees($current, $memo), 'current acting officer');
        $this->assertFalse($this->sees($ended, $memo), 'acting appointment ended (SEC-05)');
        $this->assertFalse($this->sees($future, $memo), 'acting appointment not started');
        $this->assertSame([$this->cHrm->id], $this->actor($current)->actingPositionIds);
    }

    public function test_a_substantive_holder_whose_appointment_ended_loses_access(): void
    {
        $memo = $this->requisition();
        $former = $this->holder($this->cHrm, from: now()->subYears(2), to: now()->subDay(), role: Role::Commissioner);

        $this->assertFalse($this->sees($former, $memo));
    }

    public function test_delegate_sessions_follow_the_delegation_scopes(): void
    {
        $ordinary = $this->memo(['origin_position_id' => $this->cHrm->id]);
        $this->party($ordinary, MemoPartyRole::To, $this->psPosition);
        $confidential = $this->confidentialMatter();
        $delegate = User::factory()->create();
        $assignment = PrincipalDelegate::query()->create(['principal_user_id' => $this->ps->id, 'delegate_user_id' => $delegate->id, 'active' => true, 'starts_on' => today()]);
        $this->startDelegateSession($this->ps, $delegate, $assignment);

        $this->assertFalse($this->sees($this->ps, $ordinary), 'no e-Memo scopes: no access in the session');

        $assignment->update(['memo_scopes' => ['view', 'draft']]);
        $this->assertTrue($this->sees($this->ps, $ordinary), 'view scope');
        $this->assertFalse($this->sees($this->ps, $confidential), 'confidential is off by default');

        $assignment->update(['memo_scopes' => ['view', 'confidential']]);
        $this->assertTrue($this->sees($this->ps, $confidential), 'confidential scope granted');
    }

    public function test_nothing_is_visible_while_the_feature_switch_is_off(): void
    {
        $memo = $this->requisition();
        config(['ememo.enabled' => false]);

        $this->assertFalse($this->sees($this->commissionerHrm, $memo));
        $this->assertFalse(Gate::forUser($this->commissionerHrm)->allows('viewAny', Memo::class));
    }

    public function test_users_without_the_ememo_permission_see_nothing(): void
    {
        $memo = $this->requisition();
        Permission::findByName('ememo.use')->roles()->detach();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertFalse($this->sees($this->commissionerHrm->fresh(), $memo));
    }

    public function test_the_scope_filters_lists_in_one_query(): void
    {
        $ordinary = $this->requisition();
        $confidential = $this->confidentialMatter();
        $other = $this->memo(['origin_position_id' => $this->cHrm->id]);
        $this->party($other, MemoPartyRole::To, $this->psPosition);

        $visibility = app(MemoVisibility::class);
        $ids = fn (User $user) => $visibility->apply(Memo::query(), $this->actor($user))->orderBy('id')->pluck('id')->all();

        $this->assertSame([$ordinary->id], $ids($this->pitoUser));
        $this->assertSame([$confidential->id, $other->id], $ids($this->ps));
        $this->assertSame([$ordinary->id, $other->id], $ids($this->records));
        $this->assertSame([], $ids($this->admin));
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
