<?php

use App\Models\Position;
use App\Services\EMemo\MemoOfficeDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TO and THRU name the officer as well as the office. The name is stored when
 * a memo is submitted, so a later change of officer never alters it. Memos
 * already submitted get the officers who held those offices on that day.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('memo_parties', 'officer_snapshot')) {
            Schema::table('memo_parties', fn (Blueprint $table) => $table->string('officer_snapshot')->nullable()->after('label_snapshot'));
        }

        DB::table('memos')->whereNotNull('dispatched_at')->orderBy('id')->select(['id', 'dispatched_at'])->chunkById(100, function ($memos) {
            foreach ($memos as $memo) {
                $parties = DB::table('memo_parties')->where('memo_id', $memo->id)->whereIn('role', ['to', 'thru'])
                    ->whereNotNull('position_id')->whereNull('officer_snapshot')->get(['id', 'position_id']);
                $positions = Position::withTrashed()->whereIn('id', $parties->pluck('position_id'))->get();
                $officers = app(MemoOfficeDirectory::class)->officersFor($positions, CarbonImmutable::parse($memo->dispatched_at));
                foreach ($parties as $party) {
                    if (isset($officers[$party->position_id])) {
                        DB::table('memo_parties')->where('id', $party->id)->update(['officer_snapshot' => mb_substr($officers[$party->position_id], 0, 255)]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('memo_parties', fn (Blueprint $table) => $table->dropColumn('officer_snapshot'));
    }
};
