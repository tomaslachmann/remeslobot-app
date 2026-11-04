<?php

namespace App\Domain\Calendar\Sources;

use App\Support\Time\TimeRange;

/** #311–#313 dodají úplné obsazené časy člena, bez soukromých důvodů. */
interface BusyTimeSource
{
    /**
     * @param  string  $membershipId  členství firmy z CompanyContext
     * @return list<TimeRange>
     */
    public function forMembership(string $membershipId, TimeRange $range): array;
}
