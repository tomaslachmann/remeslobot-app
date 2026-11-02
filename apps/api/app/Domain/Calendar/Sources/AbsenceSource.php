<?php

namespace App\Domain\Calendar\Sources;

use App\Domain\Calendar\Absence;
use App\Support\Time\TimeRange;

/** #80 dodá úplné nepřítomnosti člena zasahující do rozsahu. */
interface AbsenceSource
{
    /** @return list<Absence> */
    public function forWorker(string $workerUserId, TimeRange $range): array;
}
