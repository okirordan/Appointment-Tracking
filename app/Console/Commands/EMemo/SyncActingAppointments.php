<?php

namespace App\Console\Commands\EMemo;

use App\Contracts\EMemo\ActingAppointmentFeed;
use App\Services\EMemo\ActingAppointmentService;
use Illuminate\Console\Command;

/** Pull acting appointments from ISACS through the configured feed (FR-7.5). */
class SyncActingAppointments extends Command
{
    protected $signature = 'ememo:sync-acting';

    protected $description = 'Import acting appointments from ISACS into e-Memo';

    public function handle(ActingAppointmentFeed $feed, ActingAppointmentService $acting): int
    {
        if (! config('ememo.enabled')) {
            $this->components->info('e-Memo is switched off; nothing to do.');

            return self::SUCCESS;
        }
        $applied = $acting->importFromIsacs($feed->appointments());
        $this->components->info("Applied {$applied} acting appointment(s) from ISACS.");

        return self::SUCCESS;
    }
}
