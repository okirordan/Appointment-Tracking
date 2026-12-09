<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sequential routing and the minute trail (additive, reversible).
 *
 * - memo_parties.reached_at: when the memo first reached that office. An
 *   office further down the chain cannot open the memo until then.
 *   memo_parties.current_since: when the office last became the holder, for
 *   the "has had it for" line on the status tracker.
 * - memo_endorsements: the minutes each officer writes on the memo as it
 *   passes (forwarded, returned, approved, not approved, closed), with the
 *   officer's specimen signature and the time. Append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('memo_parties', 'reached_at')) {
            Schema::table('memo_parties', function (Blueprint $table) {
                $table->timestamp('reached_at')->nullable();
                $table->timestamp('current_since')->nullable();
            });

            // Offices the memo has already reached: those that hold or held
            // it, and any office that had a clock running on it.
            DB::table('memo_parties')
                ->whereIn('state', ['current', 'done'])
                ->update(['reached_at' => DB::raw('COALESCE(first_opened_at, updated_at, created_at)')]);
            DB::table('memo_parties')
                ->whereNull('reached_at')
                ->whereIn('id', fn ($clocks) => $clocks->select('party_id')->from('memo_clocks')->whereNotNull('party_id'))
                ->update(['reached_at' => DB::raw('COALESCE(first_opened_at, updated_at, created_at)')]);
            DB::table('memo_parties')
                ->where('state', 'current')
                ->update(['current_since' => DB::raw('updated_at')]);
        }

        if (! Schema::hasTable('memo_endorsements')) {
            Schema::create('memo_endorsements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
                $table->unsignedInteger('sequence');
                $table->foreignId('party_id')->nullable()->constrained('memo_parties')->nullOnDelete();
                $table->string('role', 20);
                $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
                $table->foreignId('officer_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('on_behalf_of_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('officer_name');
                $table->string('officer_title');
                $table->string('action', 30);
                $table->text('comment')->nullable();
                $table->string('target_label')->nullable();
                $table->foreignId('signature_id')->nullable()->constrained('memo_signatures')->restrictOnDelete();
                $table->unsignedInteger('memo_version')->default(1);
                $table->timestamp('created_at');
                $table->unique(['memo_id', 'sequence'], 'memo_endorsements_memo_sequence_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('memo_endorsements');
        if (Schema::hasColumn('memo_parties', 'reached_at')) {
            Schema::table('memo_parties', fn (Blueprint $table) => $table->dropColumn(['reached_at', 'current_since']));
        }
    }
};
