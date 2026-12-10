<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who carried out an approved disposal list, or why it was cancelled (BR-18). Additive. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memo_disposal_lists', function (Blueprint $table) {
            $table->foreignId('carried_out_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('carried_out_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('memo_disposal_lists', function (Blueprint $table) {
            $table->dropConstrainedForeignId('carried_out_by_user_id');
            $table->dropColumn(['carried_out_at', 'cancel_reason']);
        });
    }
};
