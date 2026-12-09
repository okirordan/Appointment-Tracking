<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Models\MailRecord;
use App\Models\NotificationPreference;
use App\Models\Setting;
use App\Models\User;
use App\Services\DashboardImage;
use App\Services\DelegatedRecordingService;
use App\Services\HeroImage;
use App\Services\ImpersonationService;
use App\Services\Mail\MailAccessScope;
use App\Services\Mail\MailModePreferences;
use App\Services\Mail\MailViewContext;
use App\Services\NavigationService;
use App\Services\WorkInterfaceService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    public function __construct(
        private NavigationService $navigation,
        private MailAccessScope $mailAccess,
    ) {}

    /**
     * Determines the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // Ministry branding (Settings → Ministry Branding) for the header
            // and sidebar, so the system name is the same everywhere.
            'branding' => fn () => [
                'ministry_full_name' => Setting::value('ministry_full_name', config('ats.ministry_full_name')),
                'system_title' => Setting::value('system_title', config('ats.system_title')),
                'version' => config('app.version'),
                'user_guide_url' => config('ats.support.user_guide_url'),
                'helpdesk_url' => config('ats.support.helpdesk_url'),
                // Settings → Home page image; null keeps the plain hero.
                'hero_image_url' => $user === null ? null : app(HeroImage::class)->url(),
                // Settings → Dashboard pictures; null keeps a hero's drawing.
                'dashboard_images' => $user === null ? null : DashboardImage::urls(),
            ],
            'mailMode' => Inertia::always(fn () => MailViewContext::mode($request)),
            'modePreferences' => Inertia::always(fn () => app(MailModePreferences::class)->state($request)),
            // Basic-mode features this person can use; the header and home
            // page only offer these. eMemo is available to everyone.
            'basicFeatures' => fn () => $user === null ? null : [
                'mail' => $user->can('viewAny', MailRecord::class),
                'ememo' => true,
                ...$this->registryShortcuts($user),
            ],
            // e-Memo switched on: the profile menu offers "My signature" (the specimen used on minutes).
            'ememoEnabled' => fn () => $user !== null && (bool) config('ememo.enabled'),
            // Page abilities the frontend renders links, cards and buttons
            // from; the routes enforce the same gates.
            'can' => fn () => $user === null ? null : [
                'viewReports' => $user->can('reports.view'),
                'viewPerformance' => $user->can('performance.view-staff'),
            ],
            'canSwitchMailMode' => fn () => $user !== null && (in_array($user->role, [Role::Secretary, Role::Ps], true) || $user->can('viewAny', MailRecord::class)),
            'impersonation' => Inertia::always(fn () => app(ImpersonationService::class)->banner($request)),
            // Delegated recording: who the delegate is acting for, and which
            // principals the signed-in officer may switch to.
            'acting' => Inertia::always(fn () => $user === null ? null : app(DelegatedRecordingService::class)->banner($request)),
            'actingPrincipals' => fn () => $user === null ? [] : app(DelegatedRecordingService::class)->principalOptions($request),
            // Every user-derived prop is a closure so Inertia partial reloads
            // (searching, filtering, paginating) skip these queries outright.
            // The client already holds this data and never re-requests it, so
            // computing it on those visits was pure waste.
            'auth' => fn () => [
                'user' => $user === null ? null : $this->userPayload($user),
            ],
            'nav' => fn () => $user === null ? [] : $this->navigation->forUser($this->withRoles($user), $request),
            'notifications' => function () use ($user) {
                if ($user === null) {
                    return null;
                }
                $preference = NotificationPreference::firstOrCreate(['user_id' => $user->id]);
                if (! $preference->in_app_enabled) {
                    return ['unread_count' => 0, 'items' => []];
                }
                $visibleNotifications = $user->appNotifications();
                $visibleMailIds = $this->mailAccess
                    ->apply(MailRecord::query(), $user)
                    ->select('mail_records.id');
                $visibleNotifications->where(fn ($notification) => $notification
                    ->whereNull('related_mail_record_id')
                    ->orWhereIn('related_mail_record_id', $visibleMailIds));
                $items = (clone $visibleNotifications)->orderByDesc('created_at')->limit(20)->get();

                return [
                    'unread_count' => (clone $visibleNotifications)->where('is_read', false)->count(),
                    'items' => $items->map(fn ($notification) => [
                        'id' => $notification->id,
                        'type' => $notification->type,
                        'category' => $notification->category,
                        'message' => $notification->message,
                        'detail' => $notification->detail,
                        'is_read' => $notification->is_read,
                        'time_label' => $notification->created_at->format('d/m/Y H:i'),
                        'task_id' => $notification->related_task_id,
                        'mail_id' => $notification->related_mail_record_id,
                        'action_url' => route('notifications.open', $notification->id),
                        'sensitive' => $notification->sensitive,
                    ])->values(),
                ];
            },
            'flash' => (function () use ($request) {
                $success = $request->session()->get('success');
                $error = $request->session()->get('error');
                $temp = $request->session()->get('temp_credential');

                return [
                    'success' => $success,
                    'error' => $error,
                    'status' => $request->session()->get('status'),
                    // One-time temporary password for the copyable admin dialog.
                    'temp_credential' => $temp,
                    // A per-delivery id: lets the client fire feedback exactly
                    // once per flash, immune to render timing and repeated
                    // identical messages.
                    'nonce' => ($success !== null || $error !== null || $temp !== null)
                        ? uniqid('', true)
                        : null,
                ];
            })(),
        ];
    }

    /**
     * Home-page registry shortcuts (Incoming Mail, Outgoing Mail, Log
     * Incoming) for secretaries of any office, registry clerks and data-entry
     * staff. Data-entry and registry staff are recognised by permission to
     * record mail, so custom roles an administrator creates for them qualify;
     * the PS and Commissioners are left out. "Log Incoming" only appears for
     * people the mail policy lets record mail.
     *
     * @return array{registryShortcuts: bool, logIncoming: bool}
     */
    private function registryShortcuts(User $user): array
    {
        $canLog = $user->can('create', MailRecord::class);
        $eligible = $user->can('viewAny', MailRecord::class) && (
            in_array($user->role, [Role::Secretary, Role::Clerk], true)
            || ($canLog && ! in_array($user->role, [Role::Ps, Role::Commissioner], true))
        );

        return ['registryShortcuts' => $eligible, 'logIncoming' => $eligible && $canLog];
    }

    /**
     * Eager-load the relations every permission check below reads from.
     *
     * Spatie's getAllPermissions(), User::permissionRole() and the gate checks
     * inside NavigationService all prefer already-loaded relations, so loading
     * these once turns roughly five queries into two. loadMissing() is
     * idempotent, so the two callers pay for it once between them — and a
     * partial reload that resolves neither prop pays nothing at all.
     */
    private function withRoles(User $user): User
    {
        $user->loadMissing(['roles.permissions', 'permissions']);

        return $user;
    }

    /**
     * The signed-in user as the frontend layout consumes it.
     *
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        $this->withRoles($user);

        return [
            'id' => $user->id,
            'username' => $user->username,
            'full_name' => $user->full_name,
            'first_name' => $user->firstName(),
            'initials' => $user->initials(),
            'title' => $user->title,
            'role' => $user->roleName(),
            'role_label' => $user->roleLabel(),
            'permissions' => $user->getAllPermissions()
                ->pluck('name')
                ->when(
                    $user->role === Role::Sysadmin,
                    fn ($permissions) => $permissions->reject(fn (string $permission) => str_starts_with($permission, 'mail.')),
                )
                ->values(),
            'department' => $user->department === null ? null : [
                'id' => $user->department->id,
                'name' => $user->department->name,
                'code' => $user->department->code,
            ],
            'office_attachment' => $this->officeAttachment($user),
            'force_password_change' => $user->force_password_change,
            'two_factor_enabled' => $user->hasEnabledTwoFactorAuthentication(),
            // Current interface (navigation only, never an access check) and
            // the interfaces this user may switch between in one click.
            'work_mode' => app(WorkInterfaceService::class)->current(request(), $user),
            'can_switch_work_mode' => app(WorkInterfaceService::class)->hasMultiple($user),
            'interfaces' => app(WorkInterfaceService::class)->options(request(), $user),
        ];
    }

    /**
     * The supported-office summary for a secretary, or null for everyone else.
     *
     * @return array<string, mixed>|null
     */
    private function officeAttachment(User $user): ?array
    {
        $attachment = $user->currentSecretaryAttachment()
            ->with(['supervisor:id,full_name,title', 'organizationalUnit:id,name'])
            ->first();

        if ($attachment === null) {
            return null;
        }

        return [
            'id' => $attachment->id,
            'official_job_title' => $attachment->official_job_title,
            'supervisor_name' => $attachment->supervisor?->full_name,
            'supervisor_title' => $attachment->supervisor?->title,
            'office_name' => $attachment->organizationalUnit?->name,
            'delegated_permissions' => $attachment->delegated_permissions ?? [],
        ];
    }
}
