<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Closed memos go back to the originator, and officers holding a memo can ask
 * an earlier officer for clarification (additive, reversible).
 *
 * - memos.returned_to_originator_at / received_at / received_by_user_id: a
 *   closed memo is "Closed – Returned to Originator" until the originator
 *   marks it as received.
 * - memo_clarifications: who asked whom, and whether it is still open. The
 *   question and the reply themselves are signed, append-only minutes in
 *   memo_endorsements.
 * - Memos closed before this change never reached their originator. They are
 *   put in the originator's inbox now (no alerts are sent for them).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('memos', 'returned_to_originator_at')) {
            Schema::table('memos', function (Blueprint $table) {
                $table->timestamp('returned_to_originator_at')->nullable();
                $table->timestamp('received_at')->nullable();
                $table->foreignId('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            });

            $this->returnClosedMemos();
        }

        if (! Schema::hasTable('memo_clarifications')) {
            Schema::create('memo_clarifications', function (Blueprint $table) {
                $table->id();
                $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
                // The officer holding the memo who asked, and the status it goes back to.
                $table->foreignId('asker_party_id')->constrained('memo_parties')->restrictOnDelete();
                $table->foreignId('asker_position_id')->nullable()->constrained('positions')->nullOnDelete();
                $table->foreignId('asker_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('asker_label');
                $table->string('resume_status', 30);
                // The earlier officer asked: a party on the route, or the originator.
                $table->foreignId('asked_party_id')->nullable()->constrained('memo_parties')->nullOnDelete();
                $table->foreignId('asked_position_id')->nullable()->constrained('positions')->nullOnDelete();
                $table->boolean('asked_originator')->default(false);
                $table->string('asked_label');
                $table->foreignId('question_id')->constrained('memo_endorsements')->restrictOnDelete();
                $table->foreignId('reply_id')->nullable()->constrained('memo_endorsements')->restrictOnDelete();
                $table->timestamp('asked_at');
                $table->timestamp('last_reminded_at')->nullable();
                $table->unsignedInteger('reminders')->default(0);
                $table->timestamp('ended_at')->nullable();
                $table->string('outcome', 20)->nullable();
                $table->timestamps();
                $table->index(['memo_id', 'ended_at'], 'memo_clarifications_open_idx');
                $table->index(['asked_position_id', 'ended_at'], 'memo_clarifications_asked_idx');
            });
        }
    }

    /** Circulars, and memos the originating office closed itself, have nobody to go back to. */
    public function returnClosedMemos(): void
    {
        DB::table('memos')
            ->where('status', 'closed')
            ->whereNotNull('closed_at')
            ->where('type', '!=', 'circular')
            ->where(fn ($closer) => $closer->whereNull('closed_by_position_id')->orWhereColumn('closed_by_position_id', '!=', 'origin_position_id'))
            ->update(['status' => 'closed_returned', 'returned_to_originator_at' => DB::raw('closed_at')]);
    }

    public function down(): void
    {
        // Statuses the earlier version does not know.
        foreach (DB::table('memo_clarifications')->whereNull('ended_at')->get(['memo_id', 'resume_status']) as $open) {
            DB::table('memos')->where('id', $open->memo_id)->where('status', 'clarification')->update(['status' => $open->resume_status]);
        }
        Schema::dropIfExists('memo_clarifications');

        if (Schema::hasColumn('memos', 'returned_to_originator_at')) {
            DB::table('memos')->where('status', 'closed_returned')->update(['status' => 'closed']);
            Schema::table('memos', function (Blueprint $table) {
                $table->dropConstrainedForeignId('received_by_user_id');
                $table->dropColumn(['returned_to_originator_at', 'received_at']);
            });
        }
    }
};
