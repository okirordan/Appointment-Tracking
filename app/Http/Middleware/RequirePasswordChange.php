<?php

namespace App\Http\Middleware;

use App\Services\DelegatedRecordingService;
use App\Services\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AUTH-008: accounts flagged for mandatory password change cannot use the
 * application until a new password is set. Server-enforced, not client state.
 */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // A delegate acting for a principal signed in with their own (already
        // changed) password; the principal's pending change is theirs to make.
        $acting = app(DelegatedRecordingService::class)->delegate($request) !== null;

        // A Super Admin logged in as this user cannot set the password for them
        // (GuardImpersonation blocks it and has already validated the session).
        $support = $request->hasSession() && $request->session()->has(ImpersonationService::KEY);

        if ($user !== null
            && ! $acting
            && ! $support
            && $user->force_password_change
            && ! $request->routeIs('password.change', 'password.change.store', 'logout')) {
            return redirect()->route('password.change');
        }

        return $next($request);
    }
}
