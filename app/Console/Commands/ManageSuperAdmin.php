<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use App\Services\AdministratorAccessService;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ManageSuperAdmin extends Command
{
    protected $signature = 'ats:super-admin {username}
        {--revoke : Remove Super Admin access; the account stays a System Administrator}
        {--create : Create the account if it does not exist}
        {--name=Super Administrator : Full name for a new account}';

    protected $description = 'Grant or revoke the reserved Super Admin role, or create a general Super Admin account';

    public function handle(AdministratorAccessService $access, AuditLogger $audit): int
    {
        $username = mb_strtolower(trim((string) $this->argument('username')));
        $user = User::withTrashed()->where('username', $username)->first();

        if ($this->option('revoke')) {
            if ($user === null) {
                $this->error("There is no account called {$username}.");

                return self::FAILURE;
            }
            $user->removeRole('super_admin');
            $this->record($audit, $user, 'Revoked Super Admin role from server console');
            $this->info("Super Admin access removed from {$user->full_name}.");

            return self::SUCCESS;
        }

        $created = false;
        if ($user === null && $this->option('create')) {
            if (preg_match('/^[a-z0-9._-]{1,60}$/', $username) !== 1) {
                $this->error('Usernames may only contain lowercase letters, numbers, dots, hyphens, and underscores.');

                return self::FAILURE;
            }
            // Nobody knows this password. A Super Admin issues the first one with Reset password.
            $user = User::query()->create([
                'username' => $username,
                'full_name' => trim((string) $this->option('name')),
                'title' => 'Super Administrator',
                'role' => Role::Sysadmin->value,
                'password' => Str::password(40),
                'force_password_change' => true,
                'active' => true,
            ]);
            $created = true;
        }
        if ($user === null || ! $user->mayAuthenticate()) {
            $this->error("An active account is required. Add --create to make a new one called {$username}.");

            return self::FAILURE;
        }

        $access->grantSuperAdmin($user);
        $this->record($audit, $user, $created ? 'Created Super Admin account from server console' : 'Granted Super Admin role from server console');
        $this->info("{$user->full_name} ({$username}) is now a Super Admin.");
        if ($created) {
            $this->line('To sign in for the first time, have another Super Admin choose Reset password for it in User Management.');
        }

        return self::SUCCESS;
    }

    private function record(AuditLogger $audit, User $user, string $action): void
    {
        $audit->log('security', $action, targetType: 'User', targetId: $user->id, metadata: ['username' => $user->username]);
    }
}
