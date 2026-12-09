<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nullable or defaulted columns that let existing ATS tables serve e-Memo.
 * No existing value is changed. Each step checks the schema first so the
 * migration can resume if it is interrupted part-way.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Open a memo from the notification bell, with an access check.
        if (! Schema::hasColumn('notifications', 'related_memo_id')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->foreignId('related_memo_id')->nullable()->constrained('memos')->nullOnDelete();
                $table->index(['user_id', 'related_memo_id'], 'notifications_user_memo_idx');
            });
        }

        // Memo alerts and the optional daily digest (FR-10.5).
        foreach (['memo_updates' => true, 'memo_digest' => false] as $column => $default) {
            if (! Schema::hasColumn('notification_preferences', $column)) {
                Schema::table('notification_preferences', fn (Blueprint $table) => $table->boolean($column)->default($default));
            }
        }

        // Acting appointments (FR-7.1) and the ISACS seam (FR-7.5).
        if (! Schema::hasColumn('user_positions', 'acting_reason')) {
            Schema::table('user_positions', function (Blueprint $table) {
                $table->string('acting_reason', 255)->nullable();
                $table->foreignId('appointed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('source', 20)->default('manual');
                $table->string('external_reference', 120)->nullable();
            });
        }

        // Inbox delegation scopes (FR-7.3). Null means no e-Memo access in a
        // delegate session.
        if (! Schema::hasColumn('principal_delegates', 'memo_scopes')) {
            Schema::table('principal_delegates', fn (Blueprint $table) => $table->json('memo_scopes')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('principal_delegates', 'memo_scopes')) {
            Schema::table('principal_delegates', fn (Blueprint $table) => $table->dropColumn('memo_scopes'));
        }

        if (Schema::hasColumn('user_positions', 'acting_reason')) {
            Schema::table('user_positions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('appointed_by_user_id');
                $table->dropColumn(['acting_reason', 'source', 'external_reference']);
            });
        }

        foreach (['memo_updates', 'memo_digest'] as $column) {
            if (Schema::hasColumn('notification_preferences', $column)) {
                Schema::table('notification_preferences', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        if (Schema::hasColumn('notifications', 'related_memo_id')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex('notifications_user_memo_idx');
                $table->dropConstrainedForeignId('related_memo_id');
            });
        }
    }
};
