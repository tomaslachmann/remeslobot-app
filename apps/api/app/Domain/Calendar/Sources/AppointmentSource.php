<?php

namespace App\Domain\Calendar\Sources;

use App\Domain\Calendar\BookedTime;
use App\Support\Time\TimeRange;

/** #27 dodá všechny části termínů člena, které zasahují do rozsahu. */
interface AppointmentSource
{
    /** @return list<BookedTime> */
    public function forWorker(string $workerUserId, TimeRange $range): array;
}
