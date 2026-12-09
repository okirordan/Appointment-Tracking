<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Drafts once went to a senior officer for review before signing. The
 * originator now signs and submits their own memo (seniority shows in the
 * Thru chain), so nothing sends a memo for review any more. Memos left
 * "under review" by the old flow showed in their writer's Drafts as if they
 * had gone nowhere, and nobody could move them on. Hand them back to their
 * writers as ordinary drafts and close the review clocks they left open.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('memos')->where('status', 'under_review')->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        DB::table('memo_clocks')->whereIn('memo_id', $ids)->where('kind', 'review')->whereNull('completed_at')
            ->update(['completed_at' => now(), 'outcome' => 'returned_to_draft', 'updated_at' => now()]);
        DB::table('memos')->whereIn('id', $ids)
            ->update(['status' => 'draft', 'lock_version' => DB::raw('lock_version + 1'), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // The old review flow no longer exists, so there is nothing to restore.
    }
};
