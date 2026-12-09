<?php

namespace App\Console\Commands;

use App\Models\EMemo\Memo;
use App\Services\EMemo\MemoHistory;
use Illuminate\Console\Command;

/** Re-checks the hash chain of every memo's history and reports any break. */
class VerifyMemoHistory extends Command
{
    protected $signature = 'ememo:verify-history {--memo= : Check one memo by ID or reference}';

    protected $description = 'Verify that e-Memo history has not been changed, removed or reordered';

    public function handle(MemoHistory $history): int
    {
        $query = Memo::withTrashed()->orderBy('id');
        if (filled($this->option('memo'))) {
            $value = (string) $this->option('memo');
            $query->where(fn ($memo) => $memo->where('reference', $value)->orWhere('id', ctype_digit($value) ? (int) $value : 0));
        }

        $checked = 0;
        $broken = 0;
        foreach ($query->cursor() as $memo) {
            $checked++;
            $result = $history->verify($memo);
            if (! $result['valid']) {
                $broken++;
                $this->error(sprintf('Memo %s: %s (entry %d)', $memo->reference ?? "#{$memo->id}", $result['reason'], $result['broken_at']));
            }
        }

        if ($broken === 0) {
            $this->info("Checked {$checked} memo histories. All intact.");

            return self::SUCCESS;
        }

        $this->error("{$broken} of {$checked} memo histories failed verification.");

        return self::FAILURE;
    }
}
