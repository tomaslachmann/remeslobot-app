<?php

namespace App\Domain\Calendar\Sources;

use App\Support\Time\TimeRange;

/** #79 dodá úplné obsazené časy člena, bez soukromých důvodů. */
interface BusyTimeSource
{
    /** @return list<TimeRange> */
    public function forWorker(string $workerUserId, TimeRange $range): array;
}
