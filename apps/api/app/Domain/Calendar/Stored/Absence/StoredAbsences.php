<?php

namespace App\Domain\Calendar\Stored\Absence;

use App\Domain\Calendar\Sources\AbsenceSource;
use App\Domain\Company\Company;
use App\Support\Time\TimeRange;

/**
 * Nepřítomnosti člena z `absences`, ve firmě z kontextu (#603), včetně ukončených (ty žádný den
 * nezabírají). Nepřítomnost je ve dnech firmy, proto se rozsah převede na místní dny v pásmu
 * firmy, do kterých zasahuje. Prázdná tabulka znamená „nic v kalendáři“.
 */
final readonly class StoredAbsences implements AbsenceSource
{
    public function forMembership(string $membershipId, TimeRange $range): array
    {
        $timezone = Company::current()->timezone;
        $first = $timezone->localDate($range->start);
        $last = $timezone->localDate($range->end->subMicrosecond());

        return array_values(MemberAbsence::query()
            ->where('membership_id', $membershipId)
            ->whereRaw("during && daterange(?::date, ?::date, '[]')", [(string) $first, (string) $last])
            ->orderByRaw('lower(during)')
            ->get()
            ->map(fn (MemberAbsence $absence) => $absence->absence())
            ->all());
    }
}
