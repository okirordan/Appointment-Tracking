<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One-time codes emailed to a signer. Only a hash of the code is kept. */
    public function up(): void
    {
        Schema::create('memo_signing_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('memo_id')->constrained('memos')->cascadeOnDelete();
            $table->string('code_hash');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['user_id', 'memo_id'], 'memo_signing_codes_signer_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memo_signing_codes');
    }
};
