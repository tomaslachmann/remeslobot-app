<?php

namespace Tests\Support\Calendar;

use App\Domain\Calendar\TravelStatus;
use App\Domain\Calendar\TravelTimes;
use App\Support\Time\TimeRange;

/** Výslovný testovací adaptér: při výpočtu v testech neuvažuje dojezd. */
final class FakeTravelTimes implements TravelTimes
{
    public function check(string $workerUserId, TimeRange $candidate, ?string $destination, array $appointments): TravelStatus
    {
        return TravelStatus::Reachable;
    }
}
