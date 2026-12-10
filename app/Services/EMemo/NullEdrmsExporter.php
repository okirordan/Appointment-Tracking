<?php

namespace App\Services\EMemo;

use App\Contracts\EMemo\EdrmsExporter;
use App\Models\EMemo\Memo;
use LogicException;

/** The default until an EDRMS is connected. */
class NullEdrmsExporter implements EdrmsExporter
{
    public function available(): bool
    {
        return false;
    }

    public function export(Memo $memo): string
    {
        throw new LogicException('No EDRMS is connected.');
    }
}
