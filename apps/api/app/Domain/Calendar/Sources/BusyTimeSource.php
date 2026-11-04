<?php

namespace App\Domain\Calendar\Sources;

use App\Support\Time\TimeRange;

/** #79 dodá úplné obsazené časy člena, bez soukromých důvodů. */
interface BusyTimeSource
{
    /** @return list<TimeRange> Členství náleží aktivní firmě. */
    public function forMember(string $membershipId, TimeRange $range): array;
}
