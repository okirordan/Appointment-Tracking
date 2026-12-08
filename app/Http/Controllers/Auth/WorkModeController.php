<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\WorkInterfaceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * One-click interface switcher for users with several interfaces (e.g. a
 * System Administrator who also receives assignments). The session is kept;
 * the choice is remembered for the next sign-in.
 */
class WorkModeController extends Controller
{
    public function __invoke(Request $request, WorkInterfaceService $interfaces): RedirectResponse
    {
        $user = $request->user();
        abort_unless($interfaces->hasMultiple($user), 403, 'You have only one interface available.');

        $validated = $request->validate([
            'mode' => ['required', Rule::in($interfaces->available($user))],
        ]);

        $interfaces->select($request, $user, $validated['mode']);

        return redirect()->route($interfaces->dashboardRoute($validated['mode']));
    }
}
