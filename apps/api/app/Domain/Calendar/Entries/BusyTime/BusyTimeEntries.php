<?php

namespace App\Domain\Calendar\Entries\BusyTime;

use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Calendar\Stored\BusyTime\MemberBusyTime;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Obsazeno člena (`busy_times`, #313). Zrušení je tvrdé smazání řádku: obsazený čas nemá žádné další stavy a
 * kalendář po něm čas hned vidí volný. Že záznam existoval, zůstává v logu událostí (`calendar.busy_time_recorded`
 * a `calendar.entry_cancelled` se stejným id). Řádek z vnějšího kalendáře se neruší, ten patří svému zdroji.
 */
final readonly class BusyTimeEntries implements CalendarEntryKind
{
    public function name(): string
    {
        return 'busy_time';
    }

    public function entries(string $membershipId, TimeRange $range, Timezone $timezone): array
    {
        return array_values(MemberBusyTime::query()
            ->where('membership_id', $membershipId)
            ->whereRaw("during && tstzrange(?, ?, '[)')", [$range->start, $range->end])
            ->orderByRaw('lower(during)')
            ->get()
            ->map(fn (MemberBusyTime $busy) => [
                'id' => $busy->id,
                'kind' => $this->name(),
                'starts_at' => IsoTimeRange::instantIn($busy->starts_at, $timezone),
                'ends_at' => IsoTimeRange::instantIn($busy->ends_at, $timezone),
                'cancellable' => $busy->source === 'said',
            ])
            ->all());
    }

    public function cancel(string $membershipId, string $id): ?string
    {
        $busy = MemberBusyTime::query()->where('membership_id', $membershipId)->whereKey($id)->lockForUpdate()->first();
        if ($busy === null) {
            return null;
        }
        if ($busy->source !== 'said') {
            return self::EXTERNAL;
        }
        $busy->delete();

        return self::CANCELLED;
    }
}
