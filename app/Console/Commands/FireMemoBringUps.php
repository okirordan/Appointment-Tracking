<?php

namespace App\Console\Commands;

use App\Services\EMemo\MemoBringUpService;
use Illuminate\Console\Command;

/** Returns memos whose bring-up date has arrived and resumes any clock they paused. */
class FireMemoBringUps extends Command
{
    protected $signature = 'ememo:bring-ups';

    protected $description = 'Fire e-Memo bring-ups that are due';

    public function handle(MemoBringUpService $bringUps): int
    {
        if (! config('ememo.enabled')) {
            $this->info('e-Memo is switched off; nothing to do.');

            return self::SUCCESS;
        }

        $this->info($bringUps->fireDue().' bring-up(s) fired.');

        return self::SUCCESS;
    }
}
