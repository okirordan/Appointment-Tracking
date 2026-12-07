<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DelegatedRecordingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ActingForController extends Controller
{
    public function __construct(private DelegatedRecordingService $acting) {}

    public function store(Request $request, User $principal): RedirectResponse
    {
        $this->acting->start($request, $principal);

        return redirect()->route('home')->with('success', "You are now acting for {$principal->full_name}.");
    }

    public function destroy(Request $request): RedirectResponse
    {
        return $this->acting->stop($request)
            ? redirect()->route('home')->with('success', 'You are back on your own account.')
            : redirect()->route('login');
    }
}
