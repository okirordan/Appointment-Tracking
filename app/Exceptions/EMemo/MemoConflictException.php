<?php

namespace App\Exceptions\EMemo;

use App\Models\EMemo\Memo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Someone else saved the memo after this page loaded (optimistic lock on
 * memos.lock_version). Nothing is overwritten; the user reloads first.
 */
class MemoConflictException extends RuntimeException
{
    public function __construct(public readonly Memo $memo)
    {
        parent::__construct('This memo was changed in another window or by another officer. Reload it before saving again.');
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $this->getMessage(), 'lock_version' => $this->memo->lock_version], 409);
        }

        return back()->withErrors(['memo' => $this->getMessage()]);
    }
}
