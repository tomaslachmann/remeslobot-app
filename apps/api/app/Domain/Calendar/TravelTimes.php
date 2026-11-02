<?php

namespace App\Domain\Calendar;

use App\Support\Time\TimeRange;

/**
 * Port pro #143. Bez známé trasy a místa nesmí adaptér potvrdit dosažitelnost.
 * Úložiště ani nulový dojezd nejsou výchozí produkční implementací.
 */
interface TravelTimes
{
    /** @param list<BookedTime> $appointments */
    public function check(string $workerUserId, TimeRange $candidate, ?string $destination, array $appointments): TravelStatus;
}
