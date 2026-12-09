<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * e-Memo permissions for existing deployments. RoleSeeder grants the same
 * defaults on fresh installs. Existing role permissions are never removed;
 * only the new e-Memo permissions are added to the built-in roles.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        'ememo.use' => 'Use e-Memo: read, draft and act on memos for your offices',
        'ememo.registry' => 'e-Memo registry: file memos, scan in paper memos, keep the memo register',
        'ememo.reports' => 'View e-Memo reports within your scope (confidential memos as counts only)',
        'ememo.reports.export' => 'Export e-Memo reports to Excel and PDF',
        'ememo.admin' => 'Manage e-Memo settings, holidays, gateways, categories and templates',
    ];

    /** @var array<string, list<string>> */
    private const DEFAULTS = [
        'sysadmin' => ['ememo.reports', 'ememo.reports.export', 'ememo.admin'],
        'ps' => ['ememo.use', 'ememo.reports', 'ememo.reports.export'],
        'clerk' => ['ememo.use', 'ememo.registry', 'ememo.reports', 'ememo.reports.export'],
        'commissioner' => ['ememo.use', 'ememo.reports'],
        'secretary' => ['ememo.use'],
        'officer' => ['ememo.use'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as $name => $description) {
            $attributes = ['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()];
            if (Schema::hasColumn('permissions', 'group_name')) {
                $attributes['group_name'] = 'ememo';
            }
            if (Schema::hasColumn('permissions', 'description')) {
                $attributes['description'] = $description;
            }
            DB::table('permissions')->updateOrInsert(['name' => $name, 'guard_name' => 'web'], $attributes);
        }

        $permissionIds = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->where('guard_name', 'web')->pluck('id', 'name');
        foreach (self::DEFAULTS as $roleName => $permissions) {
            $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');
            if ($roleId === null) {
                continue;
            }
            foreach ($permissions as $permission) {
                DB::table('role_has_permissions')->insertOrIgnore([
                    'permission_id' => $permissionIds[$permission],
                    'role_id' => $roleId,
                ]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->where('guard_name', 'web')->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
