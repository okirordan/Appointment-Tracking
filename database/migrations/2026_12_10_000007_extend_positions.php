<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes `positions` the one source for titles and abbreviations.
 *
 * Additive only. A post takes the abbreviation memos already show for it, so
 * nothing reads differently, and senior posts are marked as held by one officer.
 */
return new class extends Migration
{
    /** Commissioner and Assistant Commissioner grades have one substantive holder. */
    private const SINGLE_HOLDER_LEVEL = 30;

    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table) {
            $table->string('official_title')->nullable()->after('title');
            $table->string('abbreviation', 40)->nullable()->after('official_title')->index();
            $table->boolean('is_head')->default(false)->after('hierarchy_level');
            $table->unsignedSmallInteger('capacity')->nullable()->after('is_head');
            $table->foreignId('merged_into_position_id')->nullable()->constrained('positions')->nullOnDelete();
        });
        Schema::table('user_positions', function (Blueprint $table) {
            // Set on a future-dated change until its day comes and the account is updated.
            $table->boolean('awaiting_start')->default(false)->after('active')->index();
        });
        Schema::table('annotation_titles', function (Blueprint $table) {
            $table->foreignId('position_id')->nullable()->constrained('positions')->nullOnDelete();
            // An administrator has confirmed this is a mail label ("Stores"), not a post.
            $table->boolean('mail_label')->default(false);
        });

        DB::table('positions')->where('hierarchy_level', '<=', self::SINGLE_HOLDER_LEVEL)->update(['capacity' => 1]);

        // The same choice memos make today: the post's oldest shorthand that is switched on.
        $shorthand = DB::table('recipient_aliases')
            ->leftJoin('annotation_titles', 'annotation_titles.id', '=', 'recipient_aliases.annotation_title_id')
            ->where('recipient_aliases.target_type', 'App\\Models\\Position')
            ->where('recipient_aliases.active', true)->whereNull('recipient_aliases.deleted_at')
            ->where(fn ($title) => $title->whereNull('recipient_aliases.annotation_title_id')->orWhere('annotation_titles.active', true))
            ->orderBy('recipient_aliases.id')
            ->get(['recipient_aliases.target_id', 'recipient_aliases.alias'])->unique('target_id');
        foreach ($shorthand as $row) {
            if (mb_strlen($row->alias) <= 40) {
                DB::table('positions')->where('id', $row->target_id)->update(['abbreviation' => $row->alias]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('annotation_titles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('position_id');
            $table->dropColumn('mail_label');
        });
        Schema::table('user_positions', function (Blueprint $table) {
            $table->dropIndex(['awaiting_start']);
            $table->dropColumn('awaiting_start');
        });
        Schema::table('positions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merged_into_position_id');
            $table->dropIndex(['abbreviation']);
            $table->dropColumn(['official_title', 'abbreviation', 'is_head', 'capacity']);
        });
    }
};
