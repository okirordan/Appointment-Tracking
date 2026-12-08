<?php

namespace App\Http\Middleware;

use App\Services\WorkInterfaceService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route guard for pages that are hidden from people who cannot use them.
 *
 * Navigation never offers these pages to someone without the ability, so
 * reaching one means a typed or stale URL: send the person back to their
 * own landing page with a polite note instead of an error screen.
 */
class RedirectUnlessAllowed
{
    public const MESSAGE = 'That page is not available for your account, so we brought you back to your dashboard.';

    public function __construct(private WorkInterfaceService $interfaces) {}

    public function handle(Request $request, Closure $next, string $ability): Response
    {
        $user = $request->user();

        if ($user !== null && Gate::forUser($user)->allows($ability)) {
            return $next($request);
        }

        return self::redirect($request);
    }

    public static function redirect(Request $request): Response
    {
        $user = $request->user();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        $target = $user === null
            ? route('login')
            : route(app(WorkInterfaceService::class)->landingRoute($request, $user));

        return redirect()->to($target)->with('error', self::MESSAGE);
    }
}
