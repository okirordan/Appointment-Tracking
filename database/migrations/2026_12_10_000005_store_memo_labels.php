<?php

use App\Services\EMemo\MemoShortTitle;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Labels a memo used to work out each time it was opened are stored with it,
 * so renaming a post or changing its holder never alters an issued memo.
 * Existing rows are filled with what they display today. `memo_events` is
 * hash-chained and is not touched.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'memos' => ['originator_abbreviation'],
        'memo_endorsements' => ['officer_abbreviation'],
        'memo_messages' => ['author_abbreviation', 'direct_label_snapshot'],
        'memo_decisions' => ['office_snapshot'],
        'memo_minute_targets' => ['label_snapshot'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasColumn($name, $column)) {
                    Schema::table($name, fn (Blueprint $table) => $table->string($column)->nullable());
                }
            }
        }

        // The query builder is used because minutes, messages and decisions are append-only models.
        $this->fill('memos', 'originator_abbreviation', fn ($row) => $row->originator_name === null ? null : MemoShortTitle::for($row->originator_rank, $row->origin_label));
        $this->fill('memo_endorsements', 'officer_abbreviation', fn ($row) => MemoShortTitle::for($row->officer_title));
        $this->fill('memo_messages', 'author_abbreviation', fn ($row) => MemoShortTitle::for(($row->acting_label !== null ? 'Ag. ' : '').$row->author_label_snapshot));
        $this->fill('memo_messages', 'direct_label_snapshot', fn ($row) => $this->postTitle($row->direct_position_id));
        $this->fill('memo_decisions', 'office_snapshot', fn ($row) => $this->postTitle($row->decided_by_position_id));
        $this->fill('memo_minute_targets', 'label_snapshot', fn ($row) => ($row->user_id === null ? null : DB::table('users')->where('id', $row->user_id)->value('full_name'))
            ?? $this->postTitle($row->position_id));
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $name => $columns) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }

    private function fill(string $table, string $column, Closure $label): void
    {
        DB::table($table)->whereNull($column)->chunkById(200, function ($rows) use ($table, $column, $label) {
            foreach ($rows as $row) {
                $value = $label($row);
                if (filled($value)) {
                    DB::table($table)->where('id', $row->id)->update([$column => mb_substr($value, 0, 255)]);
                }
            }
        });
    }

    private function postTitle(?int $id): ?string
    {
        return $id === null ? null : DB::table('positions')->where('id', $id)->value('title');
    }
};
