<?php

namespace App\Console\Commands;

use App\Services\UserPositionService;
use Illuminate\Console\Command;

class ApplyAppointments extends Command
{
    protected $signature = 'ats:apply-appointments';

    protected $description = 'Bring changes of position into effect on the date they were planned for';

    public function handle(UserPositionService $positions): int
    {
        $applied = $positions->applyDue();
        $this->components->info($applied === 0 ? 'No changes of position are due.' : "Applied {$applied} change(s) of position.");

        return self::SUCCESS;
    }
}
