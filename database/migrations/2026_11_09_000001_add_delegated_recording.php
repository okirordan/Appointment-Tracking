<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delegated recording: an officer (e.g. a personal assistant) keys in actions
 * for a principal (e.g. the PS). Actions stay attributed to the principal and
 * also store the delegate who actually recorded them.
 *
 * Every step checks the current schema first so the migration can resume
 * safely if a long ALTER on a large table was interrupted part-way.
 */
return new class extends Migration
{
    /** Tables whose rows are actions shown in correspondence and task history. */
    private const RECORDED_TABLES = ['correspondence_updates', 'task_histories', 'correspondence_forwards', 'mail_records', 'tasks'];

    public function up(): void
    {
        if (! Schema::hasTable('principal_delegates')) {
            Schema::create('principal_delegates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('principal_user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('delegate_user_id')->constrained('users')->restrictOnDelete();
                $table->boolean('active')->default(true);
                $table->date('starts_on');
                $table->foreignId('assigned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('deactivated_at')->nullable();
                $table->foreignId('deactivated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('note', 500)->nullable();
                $table->timestamps();
                $table->index(['delegate_user_id', 'active'], 'principal_delegates_delegate_active_idx');
                $table->index(['principal_user_id', 'active'], 'principal_delegates_principal_active_idx');
            });
        }

        foreach (self::RECORDED_TABLES as $tableName) {
            $this->addUserReference($tableName, 'recorded_by_user_id', 'recorded_by_name_snapshot', "{$tableName}_recorded_by_idx", ['recorded_by_user_id']);
        }
        $this->addUserReference('audit_logs', 'on_behalf_of_user_id', 'on_behalf_of_name_snapshot', 'audit_logs_on_behalf_of_idx', ['on_behalf_of_user_id', 'created_at']);
    }

    public function down(): void
    {
        $this->dropUserReference('audit_logs', 'on_behalf_of_user_id', 'on_behalf_of_name_snapshot', 'audit_logs_on_behalf_of_idx');
        foreach (self::RECORDED_TABLES as $tableName) {
            $this->dropUserReference($tableName, 'recorded_by_user_id', 'recorded_by_name_snapshot', "{$tableName}_recorded_by_idx");
        }
        Schema::dropIfExists('principal_delegates');
    }

    /** @param list<string> $indexColumns */
    private function addUserReference(string $tableName, string $idColumn, string $nameColumn, string $indexName, array $indexColumns): void
    {
        if (! Schema::hasColumn($tableName, $idColumn)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->unsignedBigInteger($idColumn)->nullable());
        }
        if (! Schema::hasColumn($tableName, $nameColumn)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->string($nameColumn)->nullable());
        }
        if (! Schema::hasIndex($tableName, $indexName)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->index($indexColumns, $indexName));
        }
        if (! $this->hasForeignKey($tableName, $idColumn)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->foreign($idColumn)->references('id')->on('users')->nullOnDelete());
        }
    }

    private function dropUserReference(string $tableName, string $idColumn, string $nameColumn, string $indexName): void
    {
        if ($this->hasForeignKey($tableName, $idColumn)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign([$idColumn]));
        }
        if (Schema::hasIndex($tableName, $indexName)) {
            Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($indexName));
        }
        foreach ([$idColumn, $nameColumn] as $column) {
            if (Schema::hasColumn($tableName, $column)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    private function hasForeignKey(string $tableName, string $column): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return collect(DB::select("PRAGMA foreign_key_list({$tableName})"))->contains(fn ($key) => $key->from === $column);
        }

        return collect(Schema::getForeignKeys($tableName))
            ->contains(fn (array $key) => $key['columns'] === [$column]);
    }
};
