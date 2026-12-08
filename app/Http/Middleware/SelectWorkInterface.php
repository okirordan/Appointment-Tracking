<?php

namespace App\Http\Middleware;

use App\Services\WorkInterfaceService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks which interface a page belongs to, so a user with several interfaces
 * sees the matching navigation (e.g. opening an assignment from the admin
 * dashboard moves them into the Officer Workspace). It never blocks a
 * request: access is decided by role middleware and policies.
 */
class SelectWorkInterface
{
    public function __construct(private WorkInterfaceService $interfaces) {}

    public function handle(Request $request, Closure $next, string $mode): Response
    {
        $user = $request->user();
        if ($user !== null && $request->isMethod('GET')) {
            $this->interfaces->select($request, $user, $mode);
        }

        return $next($request);
    }
}
