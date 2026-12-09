<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Revisions and the originator on the address block (additive, reversible).
 *
 * - memos.version counts submissions: 1 on first submission, +1 on each
 *   resubmission after a return. DATE and REF never change on resubmission.
 * - memos.originator_* snapshot who wrote the memo, their rank and office,
 *   taken at first submission, for the FROM line.
 * - memo_versions keeps the text of every submitted version (append-only).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('memos', 'version')) {
            Schema::table('memos', function (Blueprint $table) {
                $table->unsignedInteger('version')->default(0);
                $table->timestamp('last_submitted_at')->nullable();
                $table->string('originator_name')->nullable();
                $table->string('originator_rank')->nullable();
                $table->string('originator_office')->nullable();
            });
        }

        if (! Schema::hasTable('memo_versions')) {
            Schema::create('memo_versions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('memo_id')->constrained('memos')->restrictOnDelete();
                $table->unsignedInteger('version');
                $table->string('subject', 250);
                $table->longText('body_html')->nullable();
                $table->json('attachment_names')->nullable();
                $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('submitted_by_name');
                $table->timestamp('submitted_at');
                $table->timestamp('created_at');
                $table->unique(['memo_id', 'version'], 'memo_versions_memo_version_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('memo_versions');
        if (Schema::hasColumn('memos', 'version')) {
            Schema::table('memos', fn (Blueprint $table) => $table->dropColumn(['version', 'last_submitted_at', 'originator_name', 'originator_rank', 'originator_office']));
        }
    }
};
