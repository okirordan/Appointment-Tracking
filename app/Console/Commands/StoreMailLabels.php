<?php

namespace App\Console\Commands;

use App\Services\Mail\MailRecordLabels;
use Illuminate\Console\Command;

class StoreMailLabels extends Command
{
    protected $signature = 'ats:store-mail-labels {--batch=500 : Records written in one transaction}';

    protected $description = 'Store the sender, addressee and office labels existing mail shows today, so later renames never change old letters';

    public function handle(MailRecordLabels $labels): int
    {
        $pending = $labels->pending();
        if ($pending === 0) {
            $this->components->info('Every mail record already has its labels.');

            return self::SUCCESS;
        }

        $bar = $this->output->createProgressBar($pending);
        $filled = $labels->fill(max(1, (int) $this->option('batch')), fn (int $count) => $bar->advance($count));
        $bar->finish();
        $this->newLine(2);
        $this->components->info("Stored labels on {$filled} records. It is safe to run this again.");

        return self::SUCCESS;
    }
}
