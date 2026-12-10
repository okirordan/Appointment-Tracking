<?php

namespace Tests\Feature\EMemo\Concerns;

use App\Enums\Role;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoGateway;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\User;
use App\Services\EMemo\Signing\MemoSigningCodes;
use Illuminate\Testing\TestResponse;

/**
 * A small ministry for the HTTP tests:
 *
 *   Office of the PS (OPS): PS/ES (level 10), gateway for the PS
 *   LEIT: C/LEIT (20) → AC/ICT (30) → PITO (40) → ITO (60)
 *   HRM:  C/HRM (20)
 *
 * Supervisor positions are not set, so the reporting line comes from the
 * unit fallback, as in the seeded ministry structure.
 */
trait UsesEMemoOffices
{
    use BuildsEMemoFixtures;

    public const PASSWORD = 'Password@123';

    protected OrganizationalUnit $ops;

    protected OrganizationalUnit $leit;

    protected Position $psOffice;

    protected Position $cLeit;

    protected Position $acIct;

    protected Position $pito;

    protected Position $ito;

    protected Position $cHrm;

    protected User $ps;

    protected User $commissioner;

    protected User $ac;

    protected User $pitoUser;

    protected User $itoUser;

    protected User $hrmHead;

    protected function offices(): void
    {
        $this->bootEMemo();
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(10, 0));

        $leitDepartment = $this->department('LEIT', 'Library, E-Learning and Information Technology');
        $hrmDepartment = $this->department('HRM', 'Human Resource Management');
        $this->ops = $this->unit('Office of the Permanent Secretary', 'OPS', type: 'office');
        $this->leit = $this->unit('Department of Library, E-Learning and IT', 'LEIT', department: $leitDepartment);
        $hrm = $this->unit('Department of Human Resource Management', 'HRM', department: $hrmDepartment);

        $this->psOffice = $this->position($this->ops, 'Permanent Secretary', 10, role: Role::Ps);
        $this->cLeit = $this->position($this->leit, 'Commissioner – LEIT', 20, role: Role::Commissioner);
        $this->acIct = $this->position($this->leit, 'Assistant Commissioner – ICT', 30);
        $this->pito = $this->position($this->leit, 'Principal IT Officer', 40);
        $this->ito = $this->position($this->leit, 'IT Officer', 60);
        $this->cHrm = $this->position($hrm, 'Commissioner – HRM', 20, role: Role::Commissioner);

        $this->ps = $this->holder($this->psOffice, role: Role::Ps);
        $this->commissioner = $this->holder($this->cLeit, role: Role::Commissioner);
        $this->ac = $this->holder($this->acIct);
        $this->pitoUser = $this->holder($this->pito);
        $this->itoUser = $this->holder($this->ito);
        $this->hrmHead = $this->holder($this->cHrm, role: Role::Commissioner);

        MemoGateway::query()->create(['principal_position_id' => $this->psOffice->id, 'gateway_unit_id' => $this->ops->id, 'active' => true]);
    }

    /** @return array<string, mixed> */
    protected function payload(Position $from, array $to, array $overrides = []): array
    {
        return [
            'type' => 'internal_memo',
            'priority' => 'normal',
            'action_required' => 'for_information',
            'from_position_id' => $from->id,
            'subject' => 'Requisition for two biometric attendance systems',
            'body_html' => '<p>The department requests two face recognition biometric attendance systems.</p>',
            'to' => array_map(fn (Position $position) => $position->id, $to),
            'thru' => [],
            'cc' => [],
            'thru_skips' => [],
            ...$overrides,
        ];
    }

    /** Create a draft through the compose endpoint, as the browser autosave does. */
    protected function draftAs(User $user, Position $from, array $to, array $overrides = []): Memo
    {
        $response = $this->actingAs($user)->postJson(route('ememo.drafts.store'), $this->payload($from, $to, $overrides));
        $response->assertOk();

        return Memo::query()->where('uuid', $response->json('uuid'))->firstOrFail();
    }

    /** Sign with a fresh one-time code, or with the credential given. */
    protected function signAs(User $user, Memo $memo, ?string $credential = null): TestResponse
    {
        $credential ??= app(MemoSigningCodes::class)->issue($user, $memo);

        return $this->actingAs($user)->post(route('ememo.dispatch', $memo), ['credential' => $credential, 'confirm' => '1']);
    }

    /** Draft and dispatch in one step, returning the dispatched memo. */
    protected function sendAs(User $user, Position $from, array $to, array $overrides = []): Memo
    {
        $memo = $this->draftAs($user, $from, $to, $overrides);
        $this->signAs($user, $memo)->assertRedirect(route('ememo.show', $memo))->assertSessionHasNoErrors();

        return $memo->refresh();
    }
}
