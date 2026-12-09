<?php

namespace App\Http\Controllers;

use App\Models\EMemo\Memo;
use App\Models\MailRecord;
use App\Models\NotificationPreference;
use App\Models\PushSubscription;
use App\Models\Task;
use App\Services\AuditLogger;
use App\Services\EmailNotificationService;
use App\Services\Mail\MailAccessScope;
use App\Services\NotificationService;
use App\Services\WorkInterfaceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    public function __construct(
        private NotificationService $notifications,
        private AuditLogger $audit,
        private MailAccessScope $mailAccess,
        private WorkInterfaceService $interfaces,
    ) {}

    public function index(Request $request): Response
    {
        $query = $this->visibleNotifications($request);
        $page = $query->orderByDesc('created_at')->paginate(25)->withQueryString();

        return Inertia::render('notifications/index', [
            'notificationsPage' => [
                'data' => collect($page->items())->map(fn ($notification) => [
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
                ]),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ],
            ],
        ]);
    }

    public function markRead(Request $request, int $notification): RedirectResponse
    {
        $this->notifications->markRead($request->user(), $notification);

        return back();
    }

    /**
     * Open what a notification is about, for every role and every channel
     * (bell, notifications page, browser push, email).
     *
     * A notification can outlive the recipient's access: the assignment may
     * have been withdrawn, reassigned or deleted, or the letter moved on.
     * Those land on the person's own dashboard with a plain explanation
     * instead of an "unauthorized" error page.
     */
    public function open(Request $request, int $notification): RedirectResponse
    {
        $user = $request->user();
        $item = $user->appNotifications()->whereKey($notification)->first();

        if ($item === null) {
            return $this->toDashboard($request, 'That notification is no longer available.');
        }

        $this->notifications->markRead($user, $item->id);

        if ($item->related_task_id !== null) {
            $task = Task::withTrashed()->find($item->related_task_id);

            if ($task !== null && ! $task->trashed() && $user->can('view', $task)) {
                return redirect()->route('tasks.show', $task);
            }

            $label = $task?->reference ?? 'This assignment';

            return $this->toDashboard($request, match (true) {
                $task === null || $task->trashed() => "{$label} has been removed, so it can no longer be opened.",
                default => "{$label} is no longer assigned to you, so it can no longer be opened. The officer now responsible has it.",
            });
        }

        if ($item->related_mail_record_id !== null) {
            $mail = MailRecord::find($item->related_mail_record_id);

            if ($mail !== null && $user->can('view', $mail)) {
                return redirect()->route('mail.show', $mail);
            }

            $label = $mail?->register_number ?? 'This correspondence';

            return $this->toDashboard($request, $mail === null
                ? "{$label} has been removed, so it can no longer be opened."
                : "{$label} has moved on from your office, so it can no longer be opened here.");
        }

        if ($item->related_memo_id !== null) {
            $memo = Memo::query()->find($item->related_memo_id);
            if ($memo !== null && $user->can('view', $memo)) {
                return redirect()->route('ememo.show', $memo);
            }

            return $this->toDashboard($request, 'That memo is no longer available to you.');
        }

        $target = (string) $item->action_url;
        if ($target !== '' && str_starts_with($target, url('/'))) {
            return redirect()->to($target);
        }

        return redirect()->route($this->interfaces->landingRoute($request, $user));
    }

    private function toDashboard(Request $request, string $message): RedirectResponse
    {
        return redirect()
            ->route($this->interfaces->landingRoute($request, $request->user()))
            ->with('error', $message);
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $this->notifications->markAllRead($request->user());

        return back();
    }

    public function settings(Request $request): Response
    {
        $preference = NotificationPreference::firstOrCreate(['user_id' => $request->user()->id]);

        return Inertia::render('notifications/settings', [
            'preferences' => $preference->only([
                'in_app_enabled', 'browser_enabled', 'email_enabled', 'new_assignments', 'assignment_views',
                'deadline_reminders', 'completion_notifications', 'correspondence_updates',
                'annotation_updates', 'office_correspondence', 'memo_updates', 'memo_digest',
            ]),
            'memoEnabled' => (bool) config('ememo.enabled'),
            'permissionDeniedBefore' => $preference->browser_permission_denied_at !== null,
            'activeDeviceCount' => $request->user()->pushSubscriptions()->whereNull('revoked_at')->count(),
            'vapidPublicKey' => (string) config('pwa.vapid.public_key'),
            'pushConfigured' => filled(config('pwa.vapid.public_key')) && filled(config('pwa.vapid.private_key')),
            'emailConfigured' => app(EmailNotificationService::class)->isConfigured(),
            'userEmail' => $request->user()->email,
        ]);
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'in_app_enabled' => ['required', 'boolean'],
            'browser_enabled' => ['required', 'boolean'],
            'email_enabled' => ['required', 'boolean'],
            'new_assignments' => ['required', 'boolean'],
            'assignment_views' => ['required', 'boolean'],
            'deadline_reminders' => ['required', 'boolean'],
            'completion_notifications' => ['required', 'boolean'],
            'correspondence_updates' => ['required', 'boolean'],
            'annotation_updates' => ['required', 'boolean'],
            'office_correspondence' => ['required', 'boolean'],
            'memo_updates' => ['sometimes', 'boolean'],
            'memo_digest' => ['sometimes', 'boolean'],
        ]);
        $preference = NotificationPreference::firstOrCreate(['user_id' => $request->user()->id]);
        $before = $preference->only(array_keys($data));
        $preference->update($data);

        if (! $preference->browser_enabled) {
            $request->user()->pushSubscriptions()->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }

        $this->audit->log('settings', 'Updated notification preferences', $request->user(), 'NotificationPreference', $preference->id, [
            'before' => $before,
            'after' => $data,
        ]);

        return back()->with('success', 'Notification preferences saved.');
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url', 'max:4000'],
            'public_key' => ['required', 'string', 'max:1000'],
            'auth_token' => ['required', 'string', 'max:1000'],
            'content_encoding' => ['nullable', 'string', 'max:30'],
            'device_label' => ['nullable', 'string', 'max:255'],
            'expires_at' => ['nullable', 'date'],
        ]);
        $hash = hash('sha256', $data['endpoint']);
        $subscription = PushSubscription::updateOrCreate(
            ['endpoint_hash' => $hash],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $data['endpoint'],
                'public_key' => $data['public_key'],
                'auth_token' => $data['auth_token'],
                'content_encoding' => $data['content_encoding'] ?? 'aes128gcm',
                'device_label' => $data['device_label'] ?? substr((string) $request->userAgent(), 0, 255),
                'expires_at' => $data['expires_at'] ?? null,
                'revoked_at' => null,
                'last_used_at' => now(),
            ],
        );
        NotificationPreference::updateOrCreate(
            ['user_id' => $request->user()->id],
            ['browser_enabled' => true, 'browser_permission_denied_at' => null],
        );
        $this->audit->log('settings', 'Enabled browser notifications on a device', $request->user(), 'PushSubscription', $subscription->id);

        return response()->json(['saved' => true]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['nullable', 'url', 'max:4000']]);
        $query = $request->user()->pushSubscriptions()->whereNull('revoked_at');
        if (filled($data['endpoint'] ?? null)) {
            $query->where('endpoint_hash', hash('sha256', $data['endpoint']));
        }
        $count = $query->update(['revoked_at' => now()]);
        $this->audit->log('settings', 'Disabled browser notifications on a device', $request->user(), 'User', $request->user()->id, ['subscriptions_revoked' => $count]);

        return response()->json(['revoked' => $count]);
    }

    public function permissionDenied(Request $request): JsonResponse
    {
        NotificationPreference::updateOrCreate(
            ['user_id' => $request->user()->id],
            ['browser_enabled' => false, 'browser_permission_denied_at' => now()],
        );

        return response()->json(['recorded' => true]);
    }

    private function visibleNotifications(Request $request)
    {
        $user = $request->user();
        $visibleMailIds = $this->mailAccess->apply(MailRecord::query(), $user)->select('mail_records.id');
        $query = $user->appNotifications()
            ->where(fn ($notification) => $notification
                ->whereNull('related_mail_record_id')
                ->orWhereIn('related_mail_record_id', $visibleMailIds));

        return $query;
    }
}
