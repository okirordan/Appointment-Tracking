<?php

namespace App\Http\Controllers\EMemo;

use App\Http\Controllers\Controller;
use App\Models\EMemo\Memo;
use App\Models\Position;
use App\Models\PrincipalDelegate;
use App\Models\User;
use App\Models\UserPosition;
use App\Services\AuditLogger;
use App\Services\EMemo\ActingAppointmentService;
use App\Services\EMemo\CoverageGapDetector;
use App\Services\EMemo\MemoActor;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoOfficeDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Acting appointments, inbox delegation scopes and coverage gaps (E7, FR-7.1–7.5). */
class ActingController extends Controller
{
    public function __construct(
        private MemoActorResolver $actors,
        private ActingAppointmentService $acting,
        private MemoOfficeDirectory $offices,
    ) {}

    public function index(Request $request, CoverageGapDetector $gaps): Response
    {
        $this->authorize('viewAny', Memo::class);
        $actor = $this->actor($request);
        $admin = $this->acting->isAdministrator($actor->user);

        $appointments = $this->acting->visibleTo($actor);
        $labels = $this->offices->labelsFor($appointments->pluck('position')->filter());

        return Inertia::render('ememo/acting', [
            'appointments' => $appointments->map(fn (UserPosition $appointment) => [
                'id' => $appointment->id,
                'office' => $labels[$appointment->position_id] ?? $appointment->position?->title,
                'substantive' => $appointment->actingFor?->full_name,
                'acting' => $appointment->user?->full_name,
                'from' => $appointment->starts_at?->timezone(config('ememo.timezone'))->format('j M Y'),
                'to' => $appointment->ends_at?->timezone(config('ememo.timezone'))->format('j M Y'),
                'reason' => $appointment->acting_reason,
                'appointed_by' => $appointment->appointedBy?->full_name ?? ($appointment->source === ActingAppointmentService::SOURCE_ISACS ? 'ISACS' : null),
                'state' => $state = $this->acting->state($appointment),
                'can_end' => $state !== 'ended' && $appointment->position !== null && $this->acting->mayAppoint($actor, $appointment->position),
            ])->values()->all(),
            'offices' => $this->acting->appointableOffices($actor),
            'gaps' => $gaps->gaps($admin ? null : $actor->positionIds()),
            'delegations' => $this->delegations($actor, $admin),
            'scopes' => array_map(fn (string $scope) => ['value' => $scope, 'label' => self::SCOPE_LABELS[$scope]], PrincipalDelegate::MEMO_SCOPES),
            'myActing' => $this->myActing($actor),
            'isAdministrator' => $admin,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Memo::class);
        $actor = $this->actor($request);
        $data = $request->validate([
            'position_id' => ['required', 'integer', Rule::exists('positions', 'id')->where('active', true)],
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('active', true)],
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'starts_on.after_or_equal' => 'The appointment cannot start in the past.',
            'ends_on.after_or_equal' => 'The end date cannot be before the start date.',
            'reason.required' => 'Give the reason, for example annual leave or official travel.',
        ]);

        $position = Position::query()->findOrFail($data['position_id']);
        abort_unless($this->acting->mayAppoint($actor, $position), 403, 'Only the supervisor of this office or an administrator may appoint an acting officer.');
        $acting = User::query()->findOrFail($data['user_id']);
        $tz = config('ememo.timezone');
        $this->acting->appoint(
            $position,
            $acting,
            CarbonImmutable::parse($data['starts_on'], $tz),
            CarbonImmutable::parse($data['ends_on'], $tz),
            $actor->realUser(),
            ['reason' => $data['reason']],
        );

        return back()->with('success', "{$acting->full_name} will act as {$this->offices->label($position)}.");
    }

    public function end(Request $request, UserPosition $appointment): RedirectResponse
    {
        $this->authorize('viewAny', Memo::class);
        abort_unless($appointment->is_acting && $appointment->position !== null, 404);
        abort_unless($this->acting->mayAppoint($this->actor($request), $appointment->position), 403);
        $this->acting->end($appointment, $request->user());

        return back()->with('success', 'Acting appointment ended.');
    }

    /** The principal, in person, or an administrator sets what a delegate may do in e-Memo (FR-7.3). */
    public function scopes(Request $request, PrincipalDelegate $delegation, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('viewAny', Memo::class);
        $actor = $this->actor($request);
        abort_if($actor->isDelegateSession(), 403, 'A delegate cannot change delegation scopes.');
        abort_unless($delegation->principal_user_id === $actor->user->id || $this->acting->isAdministrator($actor->user), 403);

        $data = $request->validate([
            'scopes' => ['present', 'array'],
            'scopes.*' => ['string', Rule::in(PrincipalDelegate::MEMO_SCOPES)],
        ]);
        $scopes = array_values(array_intersect(PrincipalDelegate::MEMO_SCOPES, $data['scopes']));
        // Every other scope works through the memos the delegate can see.
        if ($scopes !== [] && ! in_array('view', $scopes, true)) {
            array_unshift($scopes, 'view');
        }
        $delegation->forceFill(['memo_scopes' => $scopes === [] ? null : $scopes])->save();
        $audit->log('delegation', 'Changed e-Memo scopes for '.$delegation->delegate?->full_name, $request->user(), 'User', $delegation->principal_user_id, [
            'delegation' => $delegation->id, 'scopes' => $scopes,
        ]);

        return back()->with('success', 'Delegation scopes saved.');
    }

    private const SCOPE_LABELS = [
        'view' => 'View',
        'draft' => 'Draft',
        'dispatch_for' => 'Dispatch “for”',
        'manage_gateway' => 'Manage gateway',
        'confidential' => 'Confidential',
    ];

    /** @return list<array<string, mixed>> */
    private function delegations(MemoActor $actor, bool $admin): array
    {
        if ($actor->isDelegateSession()) {
            return [];
        }

        return PrincipalDelegate::query()->where('active', true)
            ->when(! $admin, fn ($query) => $query->where('principal_user_id', $actor->user->id))
            ->with(['principal', 'delegate'])->orderBy('principal_user_id')->limit(200)->get()
            ->map(fn (PrincipalDelegate $delegation) => [
                'id' => $delegation->id,
                'principal' => $delegation->principal?->full_name,
                'delegate' => $delegation->delegate?->full_name,
                'scopes' => array_values((array) ($delegation->memo_scopes ?? [])),
                'since' => $delegation->starts_on?->format('j M Y'),
            ])->all();
    }

    /** @return list<array{office: string, until: string|null}> */
    private function myActing(MemoActor $actor): array
    {
        return UserPosition::query()->current()->where('user_id', $actor->user->id)->where('is_acting', true)
            ->with('position')->get()
            ->filter(fn (UserPosition $appointment) => $appointment->position !== null)
            ->map(fn (UserPosition $appointment) => [
                'office' => $this->offices->label($appointment->position),
                'until' => $appointment->ends_at?->timezone(config('ememo.timezone'))->format('j M'),
            ])->values()->all();
    }

    private function actor(Request $request): MemoActor
    {
        return $this->actors->for($request->user(), $request);
    }
}
