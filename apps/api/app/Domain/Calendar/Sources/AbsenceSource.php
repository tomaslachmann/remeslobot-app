<?php

namespace App\Domain\Calendar\Sources;

use App\Domain\Calendar\Absence;
use App\Support\Time\TimeRange;

/** #314 dodá úplné nepřítomnosti člena zasahující do rozsahu. */
interface AbsenceSource
{
    /**
     * @param  string  $membershipId  členství firmy z CompanyContext
     * @return list<Absence>
     */
    public function forMembership(string $membershipId, TimeRange $range): array;
}
