<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * e-Memo routes do not exist while the feature switch is off: they answer
 * 404, so production behaviour is unchanged until go-live. (The three legacy
 * menu links keep showing their "Coming soon" page instead.)
 */
class EnsureEMemoEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('ememo.enabled'), 404);

        return $next($request);
    }
}
