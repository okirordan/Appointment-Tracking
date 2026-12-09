<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The compose page's "Due date" (prototype): the day the sender needs the
 * addressee's action by. Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memos', function (Blueprint $table) {
            $table->date('requested_due_on')->nullable()->after('due_at');
        });
    }

    public function down(): void
    {
        Schema::table('memos', function (Blueprint $table) {
            $table->dropColumn('requested_due_on');
        });
    }
};
