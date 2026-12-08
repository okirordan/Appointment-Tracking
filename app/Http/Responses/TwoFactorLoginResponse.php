<?php

namespace App\Http\Responses;

use App\Services\WorkInterfaceService;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Fortify;

/**
 * After the two-factor challenge, users with several interfaces return to
 * the one they last used, like a password-only sign-in. Deep links still win
 * via the intended URL; everyone else keeps Fortify's default landing.
 */
class TwoFactorLoginResponse implements TwoFactorLoginResponseContract
{
    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 204);
        }

        $user = $request->user();
        $interfaces = app(WorkInterfaceService::class);
        if ($user === null || ! $interfaces->hasMultiple($user)) {
            return redirect()->intended(Fortify::redirects('login'));
        }

        return redirect()->intended(route($interfaces->landingRoute($request, $user), absolute: false));
    }
}
