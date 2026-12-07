<?php

namespace App\Services;

use App\Enums\Role;
use App\Http\Middleware\EnsureAccountAccessIsCurrent;
use App\Models\PrincipalDelegate;
use App\Models\User;
use App\Services\Mail\MailModePreferences;
use App\Services\Mail\RecipientSearchService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * "Acting for" sessions. A delegate signs in with their own credentials and
 * may switch the session to a principal they are assigned to. While acting,
 * the authenticated user is the principal, so every permission and scope is
 * exactly the principal's; the delegate is kept in the session and stamped on
 * every action and audit entry.
 */
class DelegatedRecordingService
{
    public const KEY = 'ats_acting_for';

    /** @var array<int, ?User> */
    private array $users = [];

    /** @return array{assignment_id: int, delegate_id: int, principal_id: int, delegate_version: int}|null */
    public function session(?Request $request = null): ?array
    {
        $request ??= request();
        if ($request === null || ! $request->hasSession()) {
            return null;
        }
        $acting = $request->session()->get(self::KEY);

        return is_array($acting) && isset($acting['delegate_id'], $acting['principal_id']) ? $acting : null;
    }

    /** The delegate who is really operating the session, when acting for a principal. */
    public function delegate(?Request $request = null): ?User
    {
        $acting = $this->session($request);
        $request ??= request();
        if ($acting === null || (int) $request?->user()?->id !== (int) $acting['principal_id']) {
            return null;
        }

        return $this->user((int) $acting['delegate_id']);
    }

    /** The account the person signed in with (the delegate while acting). */
    public function realUser(?Request $request = null): ?User
    {
        $request ??= request();

        return $this->delegate($request) ?? $request?->user();
    }

    /** @return Collection<int, PrincipalDelegate> */
    public function assignmentsFor(User $delegate): Collection
    {
        if (! $this->delegateEligible($delegate)) {
            return collect();
        }

        return PrincipalDelegate::query()->current()
            ->where('delegate_user_id', $delegate->id)
            ->with('principal')
            ->get()
            ->filter(fn (PrincipalDelegate $assignment) => $assignment->principal !== null && $this->principalEligible($assignment->principal))
            ->values();
    }

    public function principalEligible(User $principal): bool
    {
        return $principal->mayAuthenticate()
            && $principal->role !== Role::Sysadmin
            && ! $principal->isSuperAdmin();
    }

    /** Administrator accounts never record for others, even if promoted after assignment. */
    public function delegateEligible(User $delegate): bool
    {
        return $delegate->mayAuthenticate()
            && $delegate->role !== Role::Sysadmin
            && ! $delegate->isSuperAdmin();
    }

    public function start(Request $request, User $principal): void
    {
        $delegate = $this->realUser($request);
        abort_if($delegate === null || $request->session()->has(ImpersonationService::KEY), 403);
        abort_if($delegate->force_password_change, 403, 'Set your own password before acting for another officer.');
        $assignment = $this->assignmentsFor($delegate)->firstWhere('principal_user_id', $principal->id);
        abort_if($assignment === null, 403, 'You are not an active delegate for this officer.');

        $previous = $this->session($request);
        // Keep the delegate's own mail-mode session so returning to their
        // account is not counted as a fresh login, and carry the mail mode
        // currently in use into the principal's session.
        $experience = $previous['delegate_mail_experience']
            ?? $request->session()->get(MailModePreferences::experienceKey($delegate));
        $mode = $previous === null
            ? (is_array($experience) ? ($experience['mode'] ?? null) : null)
            : $request->session()->get(MailModePreferences::transientKey($request->user()));
        $this->switchUser($request, $principal);
        $request->session()->put(self::KEY, [
            'assignment_id' => $assignment->id,
            'delegate_id' => $delegate->id,
            'principal_id' => $principal->id,
            'delegate_version' => (int) $delegate->auth_session_version,
            'delegate_mail_experience' => is_array($experience) ? $experience : null,
        ]);
        if (in_array($mode, ['basic', 'full'], true)) {
            $request->session()->put(MailModePreferences::transientKey($principal), $mode);
        }
        app(AuditLogger::class)->log('delegation', "Started acting for {$principal->full_name}", $principal, 'User', $principal->id, [
            'principal_delegate_id' => $assignment->id,
            'previous_principal_id' => $previous['principal_id'] ?? null,
        ]);
    }

    /** Return the session to the delegate's own account. */
    public function stop(Request $request, string $reason = 'Returned to own account'): bool
    {
        $acting = $this->session($request);
        if ($acting === null) {
            return false;
        }
        $principal = $this->user((int) $acting['principal_id']);
        $delegate = $this->user((int) $acting['delegate_id']);
        if ($principal !== null && $delegate !== null && (int) $request->user()?->id === $principal->id) {
            app(AuditLogger::class)->log('delegation', "Stopped acting for {$principal->full_name}", $principal, 'User', $principal->id, [
                'principal_delegate_id' => $acting['assignment_id'] ?? null,
                'reason' => $reason,
            ]);
        }
        $request->session()->forget(self::KEY);
        if ($delegate !== null && $delegate->mayAuthenticate()
            && (int) $delegate->auth_session_version === (int) ($acting['delegate_version'] ?? -1)) {
            $this->switchUser($request, $delegate);
            if (is_array($acting['delegate_mail_experience'] ?? null)) {
                $request->session()->put(MailModePreferences::experienceKey($delegate), $acting['delegate_mail_experience']);
            }

            return true;
        }
        Auth::guard('web')->forgetUser();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return false;
    }

    /** Whether the stored acting session is still valid for this request. */
    public function stillValid(Request $request): bool
    {
        $acting = $this->session($request);
        if ($acting === null || (int) $request->user()?->id !== (int) $acting['principal_id']) {
            return false;
        }
        $delegate = $this->user((int) $acting['delegate_id']);
        $principal = $request->user();

        // A principal-side session change (password reset, "sign out
        // everywhere") ends the acting session here, so the delegate goes back
        // to their own account instead of being signed out completely.
        return $delegate !== null && $this->delegateEligible($delegate)
            && (int) $delegate->auth_session_version === (int) $acting['delegate_version']
            && (int) $request->session()->get(EnsureAccountAccessIsCurrent::SESSION_VERSION_KEY)
                === (int) User::withTrashed()->whereKey($principal->id)->value('auth_session_version')
            && $this->principalEligible($principal)
            && PrincipalDelegate::query()->current()->whereKey($acting['assignment_id'])
                ->where('delegate_user_id', $delegate->id)
                ->where('principal_user_id', $principal->id)
                ->exists();
    }

    /** @return array<string, mixed>|null */
    public function banner(Request $request): ?array
    {
        $delegate = $this->delegate($request);
        $principal = $request->user();

        return $delegate === null || $principal === null ? null : [
            'principal_id' => $principal->id,
            'principal_name' => $principal->full_name,
            'principal_title' => $this->principalTitle($principal),
            'delegate_name' => $delegate->full_name,
        ];
    }

    /** @return list<array{id: int, name: string, title: string}> */
    public function principalOptions(Request $request): array
    {
        $real = $this->realUser($request);
        if ($real === null || $request->session()->has(ImpersonationService::KEY)) {
            return [];
        }

        return $this->assignmentsFor($real)->map(fn (PrincipalDelegate $assignment) => [
            'id' => $assignment->principal->id,
            'name' => $assignment->principal->full_name,
            'title' => $this->principalTitle($assignment->principal),
        ])->sortBy('name')->values()->all();
    }

    /**
     * The muted line shown under a delegated action, e.g.
     * "Recorded by Gorreti Namukwaya for PS, Jane Doe".
     */
    public function label(?string $delegateName, ?int $principalId, ?string $principalName = null): ?string
    {
        if (blank($delegateName)) {
            return null;
        }
        $principal = $principalId === null ? null : $this->user($principalId);
        $name = $principal?->full_name ?? $principalName;
        if (blank($name)) {
            return "Recorded by {$delegateName}";
        }
        $title = $principal === null ? null : $this->principalTitle($principal);

        return $title !== null && $title !== $name
            ? "Recorded by {$delegateName} for {$title}, {$name}"
            : "Recorded by {$delegateName} for {$name}";
    }

    public function principalTitle(User $principal): string
    {
        return app(RecipientSearchService::class)->titleShorthand($principal)
            ?: ($principal->role === Role::Ps ? 'PS' : $principal->officialTitle());
    }

    private function user(int $id): ?User
    {
        return $this->users[$id] ??= User::withTrashed()->find($id);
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
