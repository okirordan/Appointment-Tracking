<?php

namespace App\Services\EMemo;

use App\Contracts\EMemo\ActingAppointmentFeed;

/** The default until ISACS is connected: no appointments come from outside. */
class NullActingAppointmentFeed implements ActingAppointmentFeed
{
    public function appointments(): iterable
    {
        return [];
    }
}
