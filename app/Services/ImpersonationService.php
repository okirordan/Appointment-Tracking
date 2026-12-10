<?php

namespace App\Services;

use App\Enums\Role;
use App\Http\Middleware\EnsureAccountAccessIsCurrent;
use App\Models\ImpersonationSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

class ImpersonationService
{
    public const KEY = 'ats_impersonation_id';

    /** e-Memo is for looking only while a Super Admin is logged in as an officer. */
    public const MEMO_VIEW_ONLY = 'You are using Login As, so e-Memo is view-only. The officer must sign in themselves to write, sign or act on memos.';

    public function current(Request $request): ?ImpersonationSession
    {
        $id = $request->hasSession() ? $request->session()->get(self::KEY) : null;

        return is_string($id) ? ImpersonationSession::find($id) : null;
    }

    /** True while a Super Admin is logged in as another user. */
    public function active(?Request $request = null): bool
    {
        $request ??= request();

        return $request->hasSession() && $request->session()->has(self::KEY);
    }

    /** The Super Admin behind the current support session, if there is one. */
    public function operator(?Request $request = null): ?User
    {
        $support = $this->current($request ?? request());

        return $support === null ? null : User::find($support->actor_user_id);
    }

    public function eligible(User $target): bool
    {
        return $this->blockedReason($target) === null;
    }

    /**
     * Why a Super Admin cannot log in as this account, or null when they can.
     * A pending password change is no obstacle: support access never uses or
     * changes the password, and the owner still sets it at their own sign-in.
     */
    public function blockedReason(User $target): ?string
    {
        return match (true) {
            $target->trashed() => 'Account deleted',
            $target->role === Role::Sysadmin,
            $target->roles()->where('name', 'super_admin')->exists(),
            $target->can('admin.access') => 'Administrator account',
            ! $target->active => 'Account deactivated',
            (bool) $target->locked => 'Account locked',
            ! $target->mayAuthenticate() => 'Role switched off',
            default => null,
        };
    }

    public function banner(Request $request): ?array
    {
        $support = $this->current($request);

        return $support && ! $support->ended_at && $request->user()?->id === $support->target_user_id
            ? ['user_name' => $request->user()->full_name, 'expires_at' => $support->expires_at->toIso8601String()]
            : null;
    }

    public function start(Request $request, User $target): void
    {
        $actor = $request->user();
        abort_unless($actor?->isSuperAdmin() && ! $actor->force_password_change && ! $request->session()->has(self::KEY), 403);
        abort_unless($target->id !== $actor->id && $this->eligible($target), 403, 'Select an active account that is not an administrator.');
        $support = ImpersonationSession::create([
            'id' => (string) Str::uuid(), 'actor_user_id' => $actor->id, 'target_user_id' => $target->id,
            'actor_version' => $actor->auth_session_version, 'target_version' => $target->auth_session_version,
            'started_at' => now(), 'expires_at' => now()->addHour(), 'ip_address' => $request->ip(),
        ]);
        app(AuditLogger::class)->log('impersonation', 'Started user impersonation', $actor, 'User', $target->id, [
            'support_id' => $support->id, 'impersonated_user' => $target->full_name, 'started_at' => $support->started_at->toIso8601String(),
        ]);
        $this->switchUser($request, $target);
        $request->session()->put(self::KEY, $support->id);
    }

    public function validActor(ImpersonationSession $support): ?User
    {
        $actor = User::find($support->actor_user_id);

        return $actor?->isSuperAdmin() && ! $actor->force_password_change
            && $actor->auth_session_version === (int) $support->actor_version ? $actor : null;
    }

    public function close(ImpersonationSession $support, string $reason): void
    {
        $changed = ImpersonationSession::whereKey($support->id)->whereNull('ended_at')->update(['ended_at' => now(), 'end_reason' => $reason]);
        if ($changed) {
            app(AuditLogger::class)->log('impersonation', 'Ended user impersonation', User::find($support->actor_user_id), 'User', $support->target_user_id, [
                'support_id' => $support->id, 'started_at' => $support->started_at->toIso8601String(), 'ended_at' => now()->toIso8601String(), 'reason' => $reason,
            ]);
        }
    }

    public function finish(Request $request, string $reason = 'Returned to Super Admin'): bool
    {
        $support = $this->current($request);
        abort_unless($support && $request->user()?->id === $support->target_user_id, 403);
        $actor = $this->validActor($support);
        $this->close($support, $reason);
        if ($actor && ! $support->ended_at) {
            $this->switchUser($request, $actor);

            return true;
        }
        Auth::guard('web')->forgetUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return false;
    }

    private function switchUser(Request $request, User $user): void
    {
        $guard = Auth::guard('web');
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Cookie::queue(Cookie::forget($guard->getRecallerName()));
        $request->session()->put($guard->getName(), $user->id);
        $request->session()->put(EnsureAccountAccessIsCurrent::SESSION_VERSION_KEY, $user->auth_session_version);
        $guard->setUser($user);
    }
}
