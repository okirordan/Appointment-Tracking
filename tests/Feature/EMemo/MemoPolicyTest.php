<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoStatus;
use App\Enums\Role;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoDecision;
use App\Models\EMemo\MemoGateway;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\PrincipalDelegate;
use App\Models\SecretaryOfficeAttachment;
use App\Models\User;
use App\Services\DelegatedRecordingService;
use App\Services\EMemo\MemoActorResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\EMemo\Concerns\BuildsEMemoFixtures;
use Tests\TestCase;

/** Policy checks per role, including BR-07: delegates and PAs never record a decision. */
class MemoPolicyTest extends TestCase
{
    use BuildsEMemoFixtures, RefreshDatabase;

    private Position $psPosition;

    private Position $cLeit;

    private OrganizationalUnit $ops;

    private User $ps;

    private User $commissioner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootEMemo();
        $this->ops = $this->unit('Office of the Permanent Secretary', 'OPS', type: 'office');
        $leit = $this->unit('LEIT', 'LEIT');
        $this->psPosition = $this->position($this->ops, 'Permanent Secretary', 10, role: Role::Ps);
        $this->cLeit = $this->position($leit, 'Commissioner – LEIT', 20, role: Role::Commissioner);
        $this->ps = $this->holder($this->psPosition, role: Role::Ps);
        $this->commissioner = $this->holder($this->cLeit, role: Role::Commissioner);
    }

    /** Memo 0147 from the prototype: For approval, C/LEIT to PS/ES. */
    private function forApproval(array $attributes = []): Memo
    {
        $memo = $this->memo(['action_required' => MemoAction::ForApproval, 'status' => MemoStatus::ForDecision, 'origin_position_id' => $this->cLeit->id, ...$attributes]);
        $this->party($memo, MemoPartyRole::From, $this->cLeit);
        $this->party($memo, MemoPartyRole::To, $this->psPosition);

        return $memo;
    }

    private function can(User $user, string $ability, mixed $subject): bool
    {
        app(MemoActorResolver::class)->flush();

        return Gate::forUser($user)->allows($ability, $subject);
    }

    public function test_the_addressed_office_records_the_decision(): void
    {
        $memo = $this->forApproval();

        $this->assertTrue($this->can($this->ps, 'decide', $memo));
        $this->assertFalse($this->can($this->commissioner, 'decide', $memo), 'the sender cannot decide its own request');
    }

    public function test_a_decision_locks_once_recorded(): void
    {
        $memo = $this->forApproval();
        MemoDecision::query()->create(['memo_id' => $memo->id, 'outcome' => 'approved', 'decided_by_user_id' => $this->ps->id, 'decided_by_name_snapshot' => $this->ps->full_name, 'recorded_at' => now()]);

        $this->assertFalse($this->can($this->ps, 'decide', $memo));
    }

    public function test_only_for_approval_memos_take_a_decision(): void
    {
        $this->assertFalse($this->can($this->ps, 'decide', $this->forApproval(['action_required' => MemoAction::ForInformation])));
        $this->assertFalse($this->can($this->ps, 'decide', $this->forApproval(['status' => MemoStatus::Draft, 'dispatched_at' => null])), 'draft');
        $this->assertFalse($this->can($this->ps, 'decide', $this->forApproval(['status' => MemoStatus::Closed])), 'closed');
    }

    public function test_br07_a_delegate_acting_for_the_ps_cannot_decide(): void
    {
        $memo = $this->forApproval();
        $delegate = User::factory()->create();
        $assignment = PrincipalDelegate::query()->create([
            'principal_user_id' => $this->ps->id, 'delegate_user_id' => $delegate->id, 'active' => true, 'starts_on' => today(),
            'memo_scopes' => PrincipalDelegate::MEMO_SCOPES,
        ]);
        $this->startDelegateSession($this->ps, $delegate, $assignment);

        $this->assertTrue($this->can($this->ps, 'view', $memo), 'the delegate can open the memo with every scope');
        $this->assertFalse($this->can($this->ps, 'decide', $memo), 'but never record the decision');
    }

    public function test_br07_the_gateway_pa_cannot_decide(): void
    {
        $memo = $this->forApproval();
        $pa = User::factory()->role(Role::Secretary)->create();
        SecretaryOfficeAttachment::query()->create([
            'secretary_user_id' => $pa->id, 'supervisor_user_id' => $this->ps->id, 'organizational_unit_id' => $this->ops->id,
            'official_job_title' => 'Personal Assistant to the PS', 'starts_at' => now()->subYear(), 'active' => true,
        ]);
        MemoGateway::query()->create(['principal_position_id' => $this->psPosition->id, 'gateway_unit_id' => $this->ops->id, 'active' => true]);

        $this->assertFalse($this->can($pa, 'decide', $memo));
    }

    public function test_an_officer_formally_acting_in_the_office_may_decide(): void
    {
        $memo = $this->forApproval();
        $acting = $this->holder($this->psPosition, acting: true, from: now()->subDay(), to: now()->addWeek(), role: Role::Commissioner);

        $this->assertTrue($this->can($acting, 'decide', $memo));
    }

    public function test_a_custom_permission_role_inherits_e_memo_access_from_the_base_role(): void
    {
        // An administrator's custom role made before e-Memo existed has no e-Memo permissions.
        $pa = User::factory()->role(Role::Secretary)->create();
        $pa->syncRoles([\Spatie\Permission\Models\Role::findOrCreate('senior-personal-secretary-ps', 'web')]);
        $this->assertFalse($pa->can('ememo.use'));

        $this->assertTrue($this->can($pa, 'viewAny', Memo::class), 'the base Secretary role grants e-Memo');

        \Spatie\Permission\Models\Role::findByName('secretary', 'web')->revokePermissionTo('ememo.use');
        $this->assertFalse($this->can($pa->fresh(), 'viewAny', Memo::class), 'taking it off the built-in role revokes it');
    }

    public function test_everyone_who_uses_ememo_may_draft_with_or_without_an_office(): void
    {
        $this->assertTrue($this->can($this->commissioner, 'create', Memo::class));
        $this->assertTrue($this->can(User::factory()->create(), 'create', Memo::class), 'no position');
        $this->assertTrue($this->can(User::factory()->role(Role::Sysadmin)->create(), 'create', Memo::class), 'system administrator');
    }

    public function test_a_delegate_drafts_only_with_the_draft_scope(): void
    {
        $delegate = User::factory()->create();
        $assignment = PrincipalDelegate::query()->create(['principal_user_id' => $this->ps->id, 'delegate_user_id' => $delegate->id, 'active' => true, 'starts_on' => today(), 'memo_scopes' => ['view']]);
        $this->startDelegateSession($this->ps, $delegate, $assignment);
        $this->assertFalse($this->can($this->ps, 'create', Memo::class));

        $assignment->update(['memo_scopes' => ['view', 'draft']]);
        $this->assertTrue($this->can($this->ps, 'create', Memo::class));
    }

    /** @return array<string, array{0: Role, 1: bool}> */
    public static function moduleAccess(): array
    {
        return [
            'PS' => [Role::Ps, true],
            'commissioner' => [Role::Commissioner, true],
            'secretary' => [Role::Secretary, true],
            'officer' => [Role::Officer, true],
            'records clerk' => [Role::Clerk, true],
            'system administrator' => [Role::Sysadmin, true],
        ];
    }

    #[DataProvider('moduleAccess')]
    public function test_module_access_per_role(Role $role, bool $expected): void
    {
        $this->assertSame($expected, $this->can(User::factory()->role($role)->create(), 'viewAny', Memo::class));
    }

    public function test_registry_and_admin_capabilities_follow_permissions(): void
    {
        $clerk = User::factory()->role(Role::Clerk)->create();
        $admin = User::factory()->role(Role::Sysadmin)->create();

        $this->assertTrue($this->actor($clerk)->registry);
        $this->assertFalse($this->actor($clerk)->admin);
        $this->assertTrue($this->actor($admin)->admin);
        // Administrators use e-Memo like anyone else; visibility still limits them to memos they are a party to.
        $this->assertTrue($this->actor($admin)->canView());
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
