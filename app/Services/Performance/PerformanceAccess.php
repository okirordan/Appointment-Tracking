<?php

namespace App\Services\Performance;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see whose performance. This is the single rule behind the
 * Reports and Performance Monitor gates, their navigation and every
 * staff query those pages run, so the menu, the URL and the data can
 * never disagree.
 *
 *  - Ministry:   the Permanent Secretary (Accounting Officer) and the
 *                System Administrator see every department and member of staff.
 *  - Department: a Commissioner-role user sees the staff of their own
 *                department, themselves included.
 *  - Self:       everyone else sees only their own assignments.
 */
class PerformanceAccess
{
    public const MINISTRY = 'ministry';

    public const DEPARTMENT = 'department';

    public const SELF = 'self';

    public function scope(User $viewer): string
    {
        return match (true) {
            in_array($viewer->role, [Role::Ps, Role::Sysadmin], true) => self::MINISTRY,
            $viewer->role === Role::Commissioner && $viewer->department_id !== null => self::DEPARTMENT,
            default => self::SELF,
        };
    }

    /** Oversight roles: the staff table, drill-down and Performance Monitor. */
    public function canViewStaff(User $viewer): bool
    {
        return $this->scope($viewer) !== self::SELF;
    }

    public function scopeLabel(User $viewer): string
    {
        return match ($this->scope($viewer)) {
            self::MINISTRY => 'Ministry-wide: all departments and staff',
            self::DEPARTMENT => ($viewer->department?->name ?? 'Your department').': department staff',
            default => 'Your own assignments',
        };
    }

    /**
     * Every member of staff the viewer may see, active or not, the viewer
     * always included. System Administrator accounts are never measured.
     *
     * @return Builder<User>
     */
    public function staff(User $viewer): Builder
    {
        $query = User::query();

        return match ($this->scope($viewer)) {
            self::MINISTRY => $query->where('role', '!=', Role::Sysadmin->value),
            self::DEPARTMENT => $query
                ->where('role', '!=', Role::Sysadmin->value)
                ->where(fn (Builder $staff) => $staff
                    ->where('department_id', $viewer->department_id)
                    ->orWhere('users.id', $viewer->id)),
            default => $query->whereKey($viewer->id),
        };
    }

    /**
     * Departments the viewer may filter by: null means every department.
     *
     * @return list<int>|null
     */
    public function departmentIds(User $viewer): ?array
    {
        return match ($this->scope($viewer)) {
            self::MINISTRY => null,
            self::DEPARTMENT => [(int) $viewer->department_id],
            default => [],
        };
    }

    public function canViewOfficer(User $viewer, User $officer): bool
    {
        return $this->staff($viewer)->whereKey($officer->id)->exists();
    }
}
