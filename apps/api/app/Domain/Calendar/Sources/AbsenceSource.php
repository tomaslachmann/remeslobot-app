<?php

namespace App\Domain\Calendar\Sources;

use App\Domain\Calendar\Absence;
use App\Support\Time\TimeRange;

/** #80 dodá úplné nepřítomnosti člena zasahující do rozsahu. */
interface AbsenceSource
{
    /** @return list<Absence> Členství náleží aktivní firmě. */
    public function forMember(string $membershipId, TimeRange $range): array;
}
