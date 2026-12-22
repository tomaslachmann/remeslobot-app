<?php

namespace App\Domain\Calendar\Entries\BusyTime;

use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Calendar\Stored\BusyTime\MemberBusyTime;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Obsazeno člena (`busy_times`, #313). Zrušení je tvrdé smazání řádku: obsazený čas nemá žádné další stavy a
 * kalendář po něm čas hned vidí volný. Co bylo zapsané, zůstává v logu událostí: `calendar.entry_cancelled` nese
 * stejné id jako `calendar.busy_time_recorded` a čas zrušeného záznamu (důvod se neukládá nikde). Řádek z vnějšího kalendáře se neruší, ten patří svému zdroji.
 */
final readonly class BusyTimeEntries implements CalendarEntryKind
{
    /** Zdroj obsazení, které zapsal řemeslník: větou (#313) nebo ťuknutím v detailu volného okna (#610); `external_calendar` je z vnějšího kalendáře. */
    public const string SAID = 'said';

    public function name(): string
    {
        return 'busy_time';
    }

    public function cancellationWakesAssistant(): bool
    {
        return false;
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
                'sort_unix' => $busy->starts_at->getTimestamp(),
                'starts_at' => IsoTimeRange::instantIn($busy->starts_at, $timezone),
                'ends_at' => IsoTimeRange::instantIn($busy->ends_at, $timezone),
                'cancellable' => $busy->source === self::SAID,
            ])
            ->all());
    }

    public function cancel(string $membershipId, string $id): ?array
    {
        $busy = MemberBusyTime::query()->where('membership_id', $membershipId)->whereKey($id)->lockForUpdate()->first();
        if ($busy === null) {
            return null;
        }
        if ($busy->source !== self::SAID) {
            return ['outcome' => self::EXTERNAL, 'during' => $busy->during()];
        }
        $busy->delete();

        return ['outcome' => self::CANCELLED, 'during' => $busy->during()];
    }
}
