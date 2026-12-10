<?php

namespace App\Contracts\EMemo;

use App\Models\EMemo\Memo;

/**
 * EDRMS seam (FR-8.7): sends a closed, filed memo to the government records
 * system (eDocs+) as a PDF/A with its metadata. Bind a real implementation
 * when the EDRMS is available; until then nothing is sent anywhere.
 */
interface EdrmsExporter
{
    public function available(): bool;

    /** @return string the identifier the EDRMS gave the record */
    public function export(Memo $memo): string;
}
