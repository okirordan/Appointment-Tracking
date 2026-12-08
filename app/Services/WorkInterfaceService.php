<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\User;
use App\Services\Mail\MailViewContext;
use Illuminate\Http\Request;

/**
 * The interfaces a user can work in and which one they are using now.
 *
 * A System Administrator is also an assignee: they run the System Admin
 * Dashboard and receive assignments in the Officer Workspace. The current
 * interface only decides navigation (sidebar, landing page, switcher). It is
 * never an access check: routes are protected by role middleware and
 * policies alone, so a deep link opens wherever the user is allowed.
 */
class WorkInterfaceService
{
    public const SESSION_KEY = 'work_mode';

    public const OFFICER = 'officer';

    public const ADMINISTRATION = 'administration';

    /** @var array<string, array{label: string, route: string}> */
    private const INTERFACES = [
        self::OFFICER => ['label' => 'Officer Workspace', 'route' => 'officer.dashboard'],
        self::ADMINISTRATION => ['label' => 'System Admin Dashboard', 'route' => 'admin.dashboard'],
    ];

    /**
     * Interfaces the user may switch between. Single-interface users get an
     * empty list so no switcher is shown and their navigation is unchanged.
     *
     * @return list<string>
     */
    public function available(User $user): array
    {
        return $user->role === Role::Sysadmin ? [self::OFFICER, self::ADMINISTRATION] : [];
    }

    public function hasMultiple(User $user): bool
    {
        return count($this->available($user)) > 1;
    }

    public function current(Request $request, User $user): string
    {
        if (! $this->hasMultiple($user)) {
            return self::OFFICER;
        }

        $mode = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        $mode ??= $user->last_interface;

        return array_key_exists((string) $mode, self::INTERFACES) ? $mode : self::OFFICER;
    }

    /** Make $mode the current interface and remember it for the next sign-in. */
    public function select(Request $request, User $user, string $mode): void
    {
        if (! in_array($mode, $this->available($user), true)) {
            return;
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $mode);
        }

        if ($user->last_interface !== $mode) {
            $user->forceFill(['last_interface' => $mode])->saveQuietly();
        }
    }

    /** Restore the remembered interface into a freshly signed-in session. */
    public function restore(Request $request, User $user): void
    {
        if ($this->hasMultiple($user) && $request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $this->current($request, $user));
        }
    }

    /**
     * Where a fresh sign-in lands when no deep link is waiting. Users with
     * several interfaces return to the one they last used (Officer
     * Workspace by default); everyone else keeps their role's landing page.
     */
    public function landingRoute(Request $request, User $user): string
    {
        if ($this->hasMultiple($user)) {
            return $this->dashboardRoute($this->current($request, $user));
        }

        if (MailViewContext::mode($request) === 'basic') {
            return 'home';
        }

        return match ($user->role) {
            Role::Commissioner => 'dept.dashboard',
            Role::Secretary => 'secretary.dashboard',
            default => 'home',
        };
    }

    public function dashboardRoute(string $mode): string
    {
        return self::INTERFACES[$mode]['route'] ?? self::INTERFACES[self::OFFICER]['route'];
    }

    /**
     * Switcher entries for the frontend.
     *
     * @return list<array{key: string, label: string, href: string, current: bool}>
     */
    public function options(Request $request, User $user): array
    {
        $current = $this->current($request, $user);

        return array_map(fn (string $mode) => [
            'key' => $mode,
            'label' => self::INTERFACES[$mode]['label'],
            'href' => route(self::INTERFACES[$mode]['route']),
            'current' => $mode === $current,
        ], $this->available($user));
    }
}
