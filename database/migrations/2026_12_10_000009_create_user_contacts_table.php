<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Email addresses and phone numbers an officer adds for their one-time codes. The account's own email stays on the user. */
    public function up(): void
    {
        Schema::create('user_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('channel', 10);
            $table->string('value', 190);
            $table->boolean('preferred')->default(false);
            $table->timestamp('confirmed_at')->nullable();
            // Only a hash of the confirmation code is kept.
            $table->string('code_hash')->nullable();
            $table->timestamp('code_sent_at')->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->unsignedTinyInteger('code_attempts')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'channel', 'value'], 'user_contacts_value_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_contacts');
    }
};
