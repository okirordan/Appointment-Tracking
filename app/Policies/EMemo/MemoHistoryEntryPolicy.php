<?php

namespace App\Policies\EMemo;

use App\Models\EMemo\MemoHistoryEntry;
use App\Models\User;

/** Memo history is append-only: nobody may change or remove an entry (FR-11.2). */
class MemoHistoryEntryPolicy
{
    public function before(User $user): bool
    {
        return false;
    }

    public function update(User $user, MemoHistoryEntry $entry): bool
    {
        return false;
    }

    public function delete(User $user, MemoHistoryEntry $entry): bool
    {
        return false;
    }

    public function forceDelete(User $user, MemoHistoryEntry $entry): bool
    {
        return false;
    }
}
