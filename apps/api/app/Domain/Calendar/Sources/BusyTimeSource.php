<?php

namespace App\Domain\Calendar\Sources;

use App\Support\Time\TimeRange;

/** Úplné obsazené časy člena, bez soukromých důvodů. V aplikaci je dodává databáze (#603), #311 až #313 do ní jen zapisují. */
interface BusyTimeSource
{
    /**
     * @param  string  $membershipId  členství firmy z CompanyContext
     * @return list<TimeRange>
     */
    public function forMembership(string $membershipId, TimeRange $range): array;
}
