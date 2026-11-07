<?php

namespace App\Domain\Calendar\Stored\BusyTime;

use App\Domain\Calendar\Sources\BusyTimeSource;
use App\Support\Time\TimeRange;

/**
 * Obsazené časy člena z `busy_times`, ve firmě z kontextu (#603). Vrací celé obsazení, které do
 * rozsahu zasahuje, ne jen jeho průnik. Prázdná tabulka znamená „nic v kalendáři“.
 */
final readonly class StoredBusyTimes implements BusyTimeSource
{
    public function forMembership(string $membershipId, TimeRange $range): array
    {
        return array_values(MemberBusyTime::query()
            ->where('membership_id', $membershipId)
            ->whereRaw("during && tstzrange(?, ?, '[)')", [$range->start, $range->end])
            ->orderByRaw('lower(during)')
            ->get()
            ->map(fn (MemberBusyTime $busy) => $busy->during())
            ->all());
    }
}
