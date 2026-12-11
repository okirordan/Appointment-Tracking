<?php

namespace App\Http\Middleware;

use App\Models\EMemo\Memo;
use App\Models\UserPosition;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoFolders;
use App\Services\EMemo\MemoOfficeDirectory;
use App\Services\EMemo\MemoRegistryService;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shares the e-Memo folder rail with e-Memo pages. The counts are computed
 * only when a page is rendered, and only while the module is switched on.
 */
class ShareEMemoRail
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (config('ememo.enabled') && $user !== null) {
            Inertia::share('ememoRail', function () use ($user, $request) {
                if (! $user->can('viewAny', Memo::class)) {
                    return null;
                }
                $actor = app(MemoActorResolver::class)->for($user, $request);
                $acting = $actor->actingPositionIds === [] ? null : UserPosition::query()->current()
                    ->where('user_id', $actor->user->id)->where('is_acting', true)->with('position')->orderBy('ends_at')->first();

                return [
                    'folders' => app(MemoFolders::class)->rail($actor),
                    'canCompose' => $user->can('create', Memo::class),
                    'work' => [
                        ...($user->can('viewRegistry', Memo::class) ? [
                            ['key' => 'registry', 'label' => 'Registry desk', 'url' => route('ememo.registry.index'), 'count' => app(MemoRegistryService::class)->unfiled()->count()],
                            ['key' => 'register', 'label' => 'Memo register', 'url' => route('ememo.registry.register')],
                        ] : []),
                        ...($user->can('viewReports', Memo::class) ? [['key' => 'reports', 'label' => 'Reports', 'url' => route('ememo.reports.index')]] : []),
                        ['key' => 'circulars', 'label' => 'Circulars', 'url' => route('ememo.circulars.index')],
                        ['key' => 'delegation', 'label' => 'Acting & delegation', 'url' => route('ememo.acting.index')],
                        ['key' => 'signature', 'label' => 'My signature', 'url' => route('ememo.my-signature')],
                        ...($user->can('administer', Memo::class) ? [['key' => 'admin', 'label' => 'e-Memo settings', 'url' => route('ememo.admin.index')]] : []),
                    ],
                    'acting' => $acting?->position === null ? null : [
                        'office' => app(MemoOfficeDirectory::class)->label($acting->position),
                        'until' => $acting->ends_at?->timezone(config('ememo.timezone'))->format('j M'),
                    ],
                ];
            });
        }

        return $next($request);
    }
}
