<?php

namespace App\Http\Middleware;

use App\Models\EMemo\Memo;
use App\Services\EMemo\MemoActorResolver;
use App\Services\EMemo\MemoFolders;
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
            Inertia::share('ememoRail', fn () => $user->can('viewAny', Memo::class) ? [
                'folders' => app(MemoFolders::class)->rail(app(MemoActorResolver::class)->for($user, $request)),
                'canCompose' => $user->can('create', Memo::class),
            ] : null);
        }

        return $next($request);
    }
}
