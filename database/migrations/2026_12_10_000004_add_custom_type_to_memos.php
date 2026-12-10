<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The writer's own memo type, when the type is "Custom". */
    public function up(): void
    {
        Schema::table('memos', function (Blueprint $table) {
            $table->string('custom_type', 60)->nullable()->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('memos', function (Blueprint $table) {
            $table->dropColumn('custom_type');
        });
    }
};
