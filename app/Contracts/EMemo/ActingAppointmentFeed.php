<?php

namespace App\Contracts\EMemo;

/**
 * ISACS seam (FR-7.5): a source of acting appointments from the HR system.
 * Each row has external_reference, position_id, user_id, starts_on, ends_on
 * (Y-m-d) and reason. Bind a real implementation when ISACS is available.
 */
interface ActingAppointmentFeed
{
    /** @return iterable<array<string, mixed>> */
    public function appointments(): iterable;
}
