<?php

namespace App\Domain\Calendar\Internal;

use App\Domain\Calendar\KnownSnapshot;
use App\Domain\Calendar\Sources\AbsenceSource;
use App\Support\Time\TimeRange;

/**
 * Místo nenapojeného zdroje nepřítomností (#314) jen ve snímku {@see KnownSnapshot}, který zdroj
 * vede mezi neznámými. Globálně se nebinduje: úplný snímek bez zdroje nevznikne.
 */
final readonly class UnknownAbsences implements AbsenceSource
{
    public function forMembership(string $membershipId, TimeRange $range): array
    {
        return [];
    }
}
