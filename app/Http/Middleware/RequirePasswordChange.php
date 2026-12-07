<?php

namespace App\Http\Middleware;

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
        $acting = app(\App\Services\DelegatedRecordingService::class)->delegate($request) !== null;

        if ($user !== null
            && ! $acting
            && $user->force_password_change
            && ! $request->routeIs('password.change', 'password.change.store', 'logout')) {
            return redirect()->route('password.change');
        }

        return $next($request);
    }
}
