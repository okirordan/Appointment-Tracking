<?php

namespace App\Http\Middleware;

use App\Services\DelegatedRecordingService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps "acting for" sessions honest: the assignment, both accounts and the
 * delegate's session must stay valid, and a delegate can never change the
 * principal's account, security or administration settings.
 */
class GuardDelegatedRecording
{
    public function handle(Request $request, Closure $next): Response
    {
        $service = app(DelegatedRecordingService::class);
        if ($service->session($request) === null || $request->user() === null) {
            return $next($request);
        }

        if ($request->routeIs('logout', 'acting-for.stop', 'acting-for.start')) {
            return $next($request);
        }

        if (! $service->stillValid($request)) {
            $service->stop($request, 'Delegation ended or account access changed');

            return redirect()->route($request->user() ? 'home' : 'login')
                ->with('error', 'You are no longer acting for this officer.');
        }

        abort_if(
            $request->is('admin', 'admin/*', 'user/*', 'fortify/*', 'confirm-password', 'security', 'contact-details', 'contact-details/*', 'password/*', 'reset-password*', 'forgot-password', 'two-factor*', 'work-mode', 'impersonation/*')
                || (! $request->isMethodSafe() && $request->is('notification-settings*', 'mode-preferences*')),
            403,
            'Return to your own account before changing account or administration settings.',
        );

        return $next($request);
    }
}
