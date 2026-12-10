<?php

namespace App\Console\Commands\EMemo;

use App\Services\EMemo\MemoBringUpService;
use App\Services\EMemo\MemoClarificationService;
use App\Services\EMemo\MemoClockMonitor;
use Illuminate\Console\Command;

class TickMemoClocks extends Command
{
    protected $signature = 'ememo:tick';

    protected $description = 'Recolour memo clocks, escalate overdue memos, send reminders and fire bring-ups';

    public function handle(MemoClockMonitor $monitor, MemoBringUpService $bringUps, MemoClarificationService $clarifications): int
    {
        if (! config('ememo.enabled')) {
            $this->info('e-Memo is switched off; nothing to do.');

            return self::SUCCESS;
        }
        $totals = $monitor->tick();
        $fired = $bringUps->fireDue();
        $clarify = $clarifications->remindDue();
        $this->info("{$totals['recoloured']} recoloured, {$totals['escalated']} escalated, {$totals['reminded']} reminded, {$fired} bring-up(s) fired, {$clarify} clarification reminder(s).");

        return self::SUCCESS;
    }
}
