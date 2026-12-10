<?php

namespace App\Services;

use App\Enums\Role as SystemRole;
use App\Models\OrganizationalUnit;
use App\Models\Role;
use App\Models\User;
use App\Models\UserProfileChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who may be a System Administrator, and who decides.
 *
 * Administrator access belongs to the person, not to a position: someone can
 * hold an approved position and be an administrator. Super Admins give and
 * remove it, for staff of the department that runs the system (LEIT). Super
 * Admin itself is granted only from the server console.
 */
class AdministratorAccessService
{
    /**
     * Check a role chosen on the user forms before it is saved.
     *
     * @throws ValidationException
     */
    public function assertMayChange(User $actor, ?User $target, bool $administrator, ?OrganizationalUnit $unit): void
    {
        if (($target?->role === SystemRole::Sysadmin) === $administrator) {
            return;
        }
        if (! $actor->isSuperAdmin()) {
            $this->refuse('Only a Super Admin can give or remove System Administrator access.');
        }
        if (! $administrator && $target->roles()->where('name', 'super_admin')->exists()) {
            $this->refuse('This account is a Super Admin. Super Admin access is removed on the server before its role can change.');
        }
        if ($administrator && ! $this->inAdministratorDepartment($unit)) {
            $this->refuse("System Administrator access is for {$this->departmentCode()} staff. Place this person in a {$this->departmentCode()} office first.");
        }
    }

    public function departmentCode(): string
    {
        return (string) config('ats.administrator_department', 'LEIT');
    }

    /** Make the account a System Administrator and Super Admin, keeping any position it holds. */
    public function grantSuperAdmin(User $user): void
    {
        DB::transaction(function () use ($user) {
            $previous = $user->roleName();
            $role = Role::query()->where('name', SystemRole::Sysadmin->value)->where('guard_name', 'web')->firstOrFail();
            if ($user->role !== SystemRole::Sysadmin || $previous !== $role->name) {
                $user->forceFill(['role' => SystemRole::Sysadmin->value])->save();
                $user->syncRoles([$role]);
                UserProfileChange::create([
                    'user_id' => $user->id, 'field_name' => 'role', 'old_value' => $previous, 'new_value' => $role->name,
                    'changed_by_user_id' => null, 'reason' => 'Super Admin access granted from the server console', 'created_at' => now(),
                ]);
            }
            $user->assignRole('super_admin');
            $user->unsetRelation('roles');
        });
    }

    private function inAdministratorDepartment(?OrganizationalUnit $unit): bool
    {
        return $unit?->department !== null && strcasecmp((string) $unit->department->code, $this->departmentCode()) === 0;
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['role_id' => $message]);
    }
}
