<?php

namespace App\Domain\Calendar\Sources;

use App\Domain\Calendar\BookedTime;
use App\Support\Time\TimeRange;

/** #27 dodá úplné termíny člena pro interval i sousední termíny pro dojezd. */
interface AppointmentSource
{
    /** @return list<BookedTime> */
    public function forWorker(string $workerUserId, TimeRange $range): array;
}
