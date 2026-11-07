<?php

namespace App\Domain\Calendar\Sources;

use App\Domain\Calendar\Absence;
use App\Support\Time\TimeRange;

/** Úplné nepřítomnosti člena zasahující do rozsahu. V aplikaci je dodává databáze (#603), #314 do ní jen zapisuje. */
interface AbsenceSource
{
    /**
     * @param  string  $membershipId  členství firmy z CompanyContext
     * @return list<Absence>
     */
    public function forMembership(string $membershipId, TimeRange $range): array;
}
