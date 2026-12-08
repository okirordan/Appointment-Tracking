<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers which interface (Officer Workspace or System Admin Dashboard) a
 * multi-interface user last worked in, so the next sign-in returns there.
 * Navigation only: it never grants or limits access.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'last_interface')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('last_interface', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'last_interface')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('last_interface');
            });
        }
    }
};
