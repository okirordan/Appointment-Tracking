<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\PrincipalDelegate;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Administrators assign officers who may record actions for a principal
 * (any role: PS, Commissioner, Director, Head of Department).
 */
class PrincipalDelegateController extends Controller
{
    public function __construct(private AuditLogger $audit) {}

    public function store(Request $request, User $user): RedirectResponse
    {
        abort_if($user->role === Role::Sysadmin || $user->isSuperAdmin(), 422, 'Administrator accounts cannot have recording delegates.');
        $data = $request->validate([
            'delegate_user_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('deleted_at')->where('active', true)],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        if ((int) $data['delegate_user_id'] === $user->id) {
            throw ValidationException::withMessages(['delegate_user_id' => 'An officer cannot be their own delegate.']);
        }
        $delegate = User::findOrFail($data['delegate_user_id']);
        if ($delegate->role === Role::Sysadmin || $delegate->isSuperAdmin()) {
            throw ValidationException::withMessages(['delegate_user_id' => 'Administrator accounts cannot record actions for other officers.']);
        }
        if (PrincipalDelegate::where('principal_user_id', $user->id)->where('delegate_user_id', $delegate->id)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['delegate_user_id' => "{$delegate->full_name} is already an active delegate for {$user->full_name}."]);
        }

        $assignment = PrincipalDelegate::create([
            'principal_user_id' => $user->id,
            'delegate_user_id' => $delegate->id,
            'active' => true,
            'starts_on' => $data['starts_on'] ?? today()->toDateString(),
            'assigned_by_user_id' => $request->user()->id,
            'note' => $data['note'] ?? null,
        ]);
        $this->audit->log('delegation', "Assigned {$delegate->full_name} to record actions for {$user->full_name}", $request->user(), 'User', $user->id, [
            'principal_delegate_id' => $assignment->id,
            'principal_user_id' => $user->id,
            'delegate_user_id' => $delegate->id,
            'starts_on' => $assignment->starts_on->toDateString(),
        ]);

        return back()->with('success', "{$delegate->full_name} can now record actions for {$user->full_name}.");
    }

    public function deactivate(Request $request, PrincipalDelegate $delegate): RedirectResponse
    {
        abort_unless($delegate->active, 422, 'This delegate is already deactivated.');
        $delegate->update([
            'active' => false,
            'deactivated_at' => now(),
            'deactivated_by_user_id' => $request->user()->id,
        ]);
        $this->audit->log('delegation', "Deactivated {$delegate->delegate->full_name} as delegate for {$delegate->principal->full_name}", $request->user(), 'User', $delegate->principal_user_id, [
            'principal_delegate_id' => $delegate->id,
        ]);

        return back()->with('success', 'Delegate deactivated. Any session acting for this officer ends on its next request.');
    }

    public function reactivate(Request $request, PrincipalDelegate $delegate): RedirectResponse
    {
        abort_if($delegate->active, 422, 'This delegate is already active.');
        if (PrincipalDelegate::where('principal_user_id', $delegate->principal_user_id)->where('delegate_user_id', $delegate->delegate_user_id)->where('active', true)->exists()) {
            throw ValidationException::withMessages(['delegate_user_id' => 'This officer already has an active delegate assignment.']);
        }
        // Accounts can change after the original assignment; re-apply the same
        // rules as a new assignment.
        $acting = app(\App\Services\DelegatedRecordingService::class);
        $delegateUser = $delegate->delegate;
        $principalUser = $delegate->principal;
        if ($principalUser === null || $principalUser->trashed() || $principalUser->role === Role::Sysadmin || $principalUser->isSuperAdmin()) {
            throw ValidationException::withMessages(['delegate_user_id' => 'This officer can no longer have recording delegates.']);
        }
        if ($delegateUser === null || $delegateUser->trashed() || ! $delegateUser->active || ! $acting->delegateEligible($delegateUser)) {
            throw ValidationException::withMessages(['delegate_user_id' => 'This delegate account can no longer record actions for other officers.']);
        }
        $delegate->update([
            'active' => true,
            'starts_on' => today()->toDateString(),
            'assigned_by_user_id' => $request->user()->id,
            'deactivated_at' => null,
            'deactivated_by_user_id' => null,
        ]);
        $this->audit->log('delegation', "Reactivated {$delegate->delegate->full_name} as delegate for {$delegate->principal->full_name}", $request->user(), 'User', $delegate->principal_user_id, [
            'principal_delegate_id' => $delegate->id,
        ]);

        return back()->with('success', 'Delegate reactivated.');
    }
}
