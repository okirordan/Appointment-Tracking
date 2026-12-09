<?php

namespace App\Console\Commands\EMemo;

use App\Services\EMemo\MemoDailyService;
use Illuminate\Console\Command;

class RunMemoDaily extends Command
{
    protected $signature = 'ememo:daily';

    protected $description = 'Send e-Memo coverage-gap nudges, acknowledgement reminders and daily digests';

    public function handle(MemoDailyService $daily): int
    {
        if (! config('ememo.enabled')) {
            $this->info('e-Memo is switched off; nothing to do.');

            return self::SUCCESS;
        }
        $totals = $daily->run();
        $this->info("{$totals['gaps']} coverage-gap alert(s), {$totals['acknowledgements']} acknowledgement reminder(s), {$totals['digests']} digest(s).");

        return self::SUCCESS;
    }
}
