<?php

/*
| Child process for the e-Memo reference concurrency test.
|
| Usage: php ememo-reference-worker.php <sqlite-file> <mode> [count]
|   migrate   run all migrations on the throwaway file and create LEIT
|   issue     create and dispatch <count> memos, printing each reference
|   rollback  roll the six e-Memo migrations back, then migrate again
|
| It boots the application against the given SQLite file only, and refuses
| to run if the configuration points anywhere else.
*/

use App\Enums\EMemo\MemoAction;
use App\Enums\EMemo\MemoType;
use App\Models\Department;
use App\Models\EMemo\Memo;
use App\Services\EMemo\MemoReferenceService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

[, $database, $mode] = $argv + [null, null, null];
$count = (int) ($argv[3] ?? 1);
if ($database === null || ! is_file($database) || ! in_array($mode, ['migrate', 'issue', 'rollback'], true)) {
    fwrite(STDERR, "usage: php ememo-reference-worker.php <sqlite-file> migrate|issue|rollback [count]\n");
    exit(2);
}

foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$configured = config('database.connections.sqlite.database');
if (config('database.default') !== 'sqlite' || realpath((string) $configured) !== realpath($database)) {
    fwrite(STDERR, "Refusing to run: the configuration does not point at the throwaway SQLite file.\n");
    exit(3);
}

// Writers wait on the database lock. SQLite can still answer "database is
// locked" instead of waiting (PHP 8.3 cannot open IMMEDIATE transactions), so
// DB::transaction retries those, as it retries MySQL deadlocks. A retried
// dispatch rolls back its number, so retries cannot create gaps.
config([
    'database.connections.sqlite.busy_timeout' => 30000,
    'database.connections.sqlite.journal_mode' => 'wal',
]);
DB::purge('sqlite');

try {
    switch ($mode) {
        case 'migrate':
            Artisan::call('migrate', ['--force' => true]);
            Department::query()->create(['code' => 'LEIT', 'name' => 'Library, E-Learning and Information Technology', 'active' => true]);
            echo "migrated\n";
            break;

        case 'issue':
            $departmentId = Department::query()->where('code', 'LEIT')->value('id');
            $service = app(MemoReferenceService::class);
            for ($i = 0; $i < $count; $i++) {
                $reference = DB::transaction(function () use ($service, $departmentId, $i) {
                    $memo = Memo::query()->create([
                        'type' => MemoType::InternalMemo,
                        'action_required' => MemoAction::ForInformation,
                        'subject' => "Concurrency probe {$i}",
                        'origin_department_id' => $departmentId,
                    ]);

                    return $service->issue($memo);
                }, 200);
                echo $reference, "\n";
            }
            break;

        case 'rollback':
            // Every migration from the memos tables onward, however many later ones there are.
            $steps = count(array_filter(glob(database_path('migrations/*.php')), fn (string $file) => basename($file) >= '2026_12_09_000002'));
            Artisan::call('migrate:rollback', ['--step' => $steps, '--force' => true]);
            $gone = ! Schema::hasTable('memos') && ! Schema::hasColumn('principal_delegates', 'memo_scopes')
                && ! Schema::hasColumn('notifications', 'related_memo_id') && ! Schema::hasColumn('user_positions', 'acting_reason') && ! Schema::hasTable('memo_versions');
            Artisan::call('migrate', ['--force' => true]);
            $back = Schema::hasTable('memos') && Schema::hasColumn('principal_delegates', 'memo_scopes');
            echo ($gone && $back) ? "reversible\n" : "not reversible\n";
            break;
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
