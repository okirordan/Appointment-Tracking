<?php

namespace Tests\Feature\EMemo;

use App\Enums\EMemo\MemoType;
use App\Models\EMemo\Memo;
use App\Models\EMemo\MemoReferenceSeries;
use App\Services\EMemo\EMemoSettings;
use App\Services\EMemo\MemoReferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\EMemo\Concerns\BuildsEMemoFixtures;
use Tests\TestCase;

/** FR-8.1: reference series per office and type, issued on dispatch with no gaps or duplicates. */
class MemoReferenceServiceTest extends TestCase
{
    use BuildsEMemoFixtures, RefreshDatabase;

    private int $leit;

    private int $hrm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 9)->setTime(10, 0));
        $this->leit = $this->department('LEIT', 'Library, E-Learning and Information Technology')->id;
        $this->hrm = $this->department('HRM', 'Human Resource Management')->id;
    }

    private function draft(MemoType $type = MemoType::InternalMemo, ?int $department = null): Memo
    {
        return $this->memo(['type' => $type, 'origin_department_id' => $department ?? $this->leit, 'status' => 'draft', 'dispatched_at' => null]);
    }

    private function issue(Memo $memo): string
    {
        return app(MemoReferenceService::class)->issue($memo);
    }

    public function test_series_run_per_office_and_type(): void
    {
        $this->assertSame('MoES/LEIT/MEMO/2026/0001', $this->issue($this->draft()));
        $this->assertSame('MoES/LEIT/MEMO/2026/0002', $this->issue($this->draft()));
        $this->assertSame('MoES/HRM/MEMO/2026/0001', $this->issue($this->draft(department: $this->hrm)));
        $this->assertSame('MoES/LEIT/LM/2026/0001', $this->issue($this->draft(MemoType::LooseMinute)));
    }

    public function test_circulars_and_submissions_share_one_ministry_series(): void
    {
        $this->assertSame('MoES/PS/CIRC/2026/0001', $this->issue($this->draft(MemoType::Circular)));
        $this->assertSame('MoES/PS/CIRC/2026/0002', $this->issue($this->draft(MemoType::Circular, $this->hrm)));
        $this->assertSame('MoES/SUB/2026/0001', $this->issue($this->draft(MemoType::Submission)));
        $this->assertSame('MoES/SUB/2026/0002', $this->issue($this->draft(MemoType::Submission, $this->hrm)));
    }

    public function test_the_reference_is_stamped_on_the_memo(): void
    {
        $memo = $this->draft();
        $reference = $this->issue($memo);

        $memo->refresh();
        $this->assertSame($reference, $memo->reference);
        $this->assertSame(1, $memo->reference_number);
        $this->assertSame(MemoReferenceSeries::query()->value('id'), $memo->reference_series_id);
    }

    public function test_series_restart_each_year(): void
    {
        $this->issue($this->draft());
        $this->issue($this->draft());
        $this->travelTo(now()->setDate(2027, 1, 4));

        $this->assertSame('MoES/LEIT/MEMO/2027/0001', $this->issue($this->draft()));
    }

    public function test_a_rolled_back_dispatch_leaves_no_gap(): void
    {
        $this->issue($this->draft());
        try {
            DB::transaction(function () {
                $this->issue($this->draft());
                throw new RuntimeException('Signature check failed');
            });
        } catch (RuntimeException) {
            // The dispatch failed after the number was drawn.
        }

        $this->assertSame('MoES/LEIT/MEMO/2026/0002', $this->issue($this->draft()));
    }

    public function test_references_are_never_reissued(): void
    {
        $memo = $this->draft();
        $this->issue($memo);

        $this->expectException(LogicException::class);
        $this->issue($memo->refresh());
    }

    public function test_preview_reserves_nothing(): void
    {
        $memo = $this->draft();
        $service = app(MemoReferenceService::class);

        $this->assertSame('MoES/LEIT/MEMO/2026/0001', $service->preview($memo));
        $this->assertSame('MoES/LEIT/MEMO/2026/0001', $service->preview($memo));
        $this->assertSame('MoES/LEIT/MEMO/2026/0001', $this->issue($memo));
    }

    public function test_patterns_and_office_code_source_are_settings(): void
    {
        $settings = app(EMemoSettings::class);
        $settings->set('ememo.reference.pattern.internal_memo', '{OFFICE}/{TYPE}/{YY}/{NNNNN}');
        $settings->set('ememo.reference.office_code_source', 'unit');
        $unit = $this->unit('ICT Division', 'ICT');

        $memo = $this->memo(['origin_department_id' => $this->leit, 'origin_unit_id' => $unit->id, 'status' => 'draft', 'dispatched_at' => null]);

        $this->assertSame('ICT/MEMO/26/00001', $this->issue($memo));
    }

    public function test_a_memo_without_an_office_uses_the_ministry_code(): void
    {
        $memo = $this->memo(['status' => 'draft', 'dispatched_at' => null]);

        $this->assertSame('MoES/MOES/MEMO/2026/0001', $this->issue($memo));
    }

    /**
     * Four separate PHP processes dispatch memos into the same series at the
     * same time against one database file. Every reference must be unique and
     * the numbers must run 1…N without a gap.
     */
    public function test_concurrent_dispatches_get_unique_gapless_references(): void
    {
        $database = $this->throwawayDatabase();
        try {
            $this->runWorker($database, 'migrate');

            $processes = [];
            foreach (range(1, 4) as $worker) {
                $process = $this->worker($database, 'issue', 15);
                $process->start();
                $processes[] = $process;
            }

            $references = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $references = [...$references, ...array_filter(explode("\n", trim($process->getOutput())))];
            }

            $this->assertCount(60, $references);
            $this->assertCount(60, array_unique($references), 'duplicate references were issued');
            $numbers = array_map(fn (string $reference) => (int) substr($reference, -4), $references);
            sort($numbers);
            $this->assertSame(range(1, 60), $numbers, 'the series has gaps');
        } finally {
            $this->removeDatabase($database);
        }
    }

    /** The four e-Memo migrations roll back cleanly and re-apply. */
    public function test_migrations_are_reversible(): void
    {
        $database = $this->throwawayDatabase();
        try {
            $this->runWorker($database, 'migrate');
            $this->assertSame('reversible', trim($this->runWorker($database, 'rollback')));
        } finally {
            $this->removeDatabase($database);
        }
    }

    private function throwawayDatabase(): string
    {
        $path = storage_path('framework/testing/ememo-'.bin2hex(random_bytes(6)).'.sqlite');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        touch($path);

        return $path;
    }

    private function removeDatabase(string $path): void
    {
        foreach ([$path, "{$path}-wal", "{$path}-shm", "{$path}-journal"] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function worker(string $database, string $mode, int $count = 1): Process
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';
        $process = new Process([$php, base_path('tests/Support/ememo-reference-worker.php'), $database, $mode, (string) $count], base_path(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $database,
            'CACHE_STORE' => 'array',
        ]);
        $process->setTimeout(240);

        return $process;
    }

    private function runWorker(string $database, string $mode): string
    {
        $process = $this->worker($database, $mode);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());

        return $process->getOutput();
    }
}
