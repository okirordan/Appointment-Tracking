<?php

namespace Tests\Feature\EMemo\Concerns;

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoPartyRole;
use App\Enums\EMemo\MemoPartyState;
use App\Enums\EMemo\MemoStatus;
use App\Enums\EMemo\MemoType;
use App\Enums\Role as RoleEnum;
use App\Models\Department;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoParty;
use App\Models\EMemo\MemoSignature;
use App\Models\OrganizationalUnit;
use App\Models\Position;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use Carbon\CarbonInterface;
use Database\Seeders\RoleSeeder;

/** Small organisation, office and memo builders for e-Memo tests. */
trait BuildsEMemoFixtures
{
    protected function bootEMemo(): void
    {
        config(['ememo.enabled' => true]);
        $this->seed(RoleSeeder::class);
    }

    protected function department(string $code, string $name): Department
    {
        return Department::query()->create(['code' => $code, 'name' => $name, 'active' => true]);
    }

    protected function unit(string $name, ?string $code = null, ?OrganizationalUnit $parent = null, ?Department $department = null, string $type = 'department'): OrganizationalUnit
    {
        // Some migrations already create official units (such as OPS), so reuse by code.
        $existing = $code === null ? null : OrganizationalUnit::query()->where('code', $code)->first();
        if ($existing !== null) {
            $existing->update(['parent_id' => $parent?->id, 'name' => $name, 'type' => $type, 'active' => true]);

            return $existing;
        }

        return OrganizationalUnit::query()->create([
            'parent_id' => $parent?->id,
            'department_id' => $department?->id ?? $parent?->department_id,
            'type' => $type,
            'name' => $name,
            'code' => $code,
            'active' => true,
        ]);
    }

    protected function position(OrganizationalUnit $unit, string $title, int $level, ?Position $supervisor = null, RoleEnum $role = RoleEnum::Officer): Position
    {
        return Position::query()->create([
            'organizational_unit_id' => $unit->id,
            'role_id' => Role::findOrCreate($role->value, 'web')->id,
            'supervisor_position_id' => $supervisor?->id,
            'title' => $title,
            'hierarchy_level' => $level,
            'workflow_capabilities' => [],
            'active' => true,
        ]);
    }

    protected function holder(Position $position, ?User $user = null, bool $acting = false, ?CarbonInterface $from = null, ?CarbonInterface $to = null, RoleEnum $role = RoleEnum::Officer): User
    {
        $user ??= User::factory()->role($role)->create();
        UserPosition::query()->create([
            'user_id' => $user->id,
            'position_id' => $position->id,
            'is_primary' => ! $acting,
            'is_acting' => $acting,
            'starts_at' => $from ?? now()->subMonth(),
            'ends_at' => $to,
            'active' => true,
        ]);
        app(MemoActorResolver::class)->flush();
        $this->specimen($user);

        return $user;
    }

    /** A specimen signature on file, as every officer uploads once under My signature. */
    protected function specimen(User $user): MemoSignature
    {
        return MemoSignature::query()->where('user_id', $user->id)->where('active', true)->first()
            ?? MemoSignature::query()->create([
                'user_id' => $user->id,
                'disk' => 'local',
                'path' => 'ememo/signatures/test-'.$user->id.'.png',
                'mime' => 'image/png',
                'sha256' => str_repeat('0', 64),
                'active' => true,
            ]);
    }

    /** @param array<string, mixed> $attributes */
    protected function memo(array $attributes = []): Memo
    {
        return Memo::query()->create([
            'type' => MemoType::InternalMemo,
            'action_required' => MemoAction::ForInformation,
            'subject' => 'Requisition for two face recognition biometric attendance systems',
            'body_html' => '<p>Body</p>',
            'body_text' => 'Body',
            'status' => MemoStatus::WithHolder,
            'dispatched_at' => now(),
            ...$attributes,
        ]);
    }

    protected function party(Memo $memo, MemoPartyRole $role, ?Position $position = null, ?User $user = null, int $sequence = 1): MemoParty
    {
        return MemoParty::query()->create([
            'memo_id' => $memo->id,
            'role' => $role,
            'sequence' => $sequence,
            'position_id' => $position?->id,
            'user_id' => $user?->id,
            'state' => MemoPartyState::Current,
            'label_snapshot' => $position?->title ?? $user?->full_name ?? 'Office',
        ]);
    }

    protected function actor(User $user): MemoActor
    {
        $resolver = app(MemoActorResolver::class);
        $resolver->flush();

        return $resolver->for($user);
    }
}
