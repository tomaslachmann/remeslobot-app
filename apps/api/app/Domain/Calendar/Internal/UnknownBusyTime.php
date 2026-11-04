<?php

namespace App\Domain\Calendar\Internal;

use App\Domain\Calendar\KnownSnapshot;
use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Support\Time\TimeRange;

/**
 * Místo nenapojeného zdroje „obsazeno“ (#311–#313) jen ve snímku {@see KnownSnapshot}, který zdroj vede
 * mezi neznámými. Globálně se nebinduje: úplný snímek bez zdroje nevznikne.
 */
final readonly class UnknownBusyTime implements BusyTimeSource
{
    public function forMembership(string $membershipId, TimeRange $range): array
    {
        return [];
    }
}
