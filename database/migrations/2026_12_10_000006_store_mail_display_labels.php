<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where mail keeps the sender, addressee and office labels it was shown with
 * (see MailRecordLabels). Existing rows are filled by `ats:store-mail-labels`,
 * in batches, because there are many of them.
 */
return new class extends Migration
{
    private const TABLES = ['mail_records', 'correspondence_forwards', 'correspondence_recipients', 'correspondence_updates'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'display_labels')) {
                Schema::table($name, fn (Blueprint $table) => $table->json('display_labels')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('display_labels'));
        }
    }
};
