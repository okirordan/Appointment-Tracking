<?php

namespace App\Console\Commands\EMemo;

use App\Services\EMemo\MemoSearchIndexer;
use Illuminate\Console\Command;

class ReindexMemos extends Command
{
    protected $signature = 'ememo:reindex';

    protected $description = 'Rebuild the e-Memo search index';

    public function handle(MemoSearchIndexer $indexer): int
    {
        if (! config('ememo.enabled')) {
            $this->info('e-Memo is switched off; nothing to do.');

            return self::SUCCESS;
        }
        $this->info($indexer->reindexAll().' memo(s) indexed.');

        return self::SUCCESS;
    }
}
