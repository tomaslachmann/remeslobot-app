<?php

namespace App\Domain\Calendar\Entries\Absence;

use App\Domain\Actions\AggregateVersion;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Calendar\Stored\Absence\MemberAbsence;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Nepřítomnost člena (`absences`, #314). Zrušení je ukončení: záznam zůstane se stavem `ended`, žádný den nezabírá
 * (`Absence::includes`) a verze se posune. Nepřítomnost nemá zdroj mimo větu řemeslníka, vnější kalendáře ji nepíšou.
 */
final readonly class AbsenceEntries implements CalendarEntryKind
{
    public function name(): string
    {
        return 'absence';
    }

    public function entries(string $membershipId, TimeRange $range, Timezone $timezone): array
    {
        [$first, $last] = $timezone->localDays($range);

        return array_values(MemberAbsence::query()
            ->where('membership_id', $membershipId)
            ->where('state', MemberAbsence::ACTIVE)
            ->whereRaw("during && daterange(?::date, ?::date, '[]')", [(string) $first, (string) $last])
            ->orderByRaw('lower(during)')
            ->get()
            ->map(fn (MemberAbsence $absence) => [
                'id' => $absence->id,
                'kind' => $this->name(),
                'first_day' => $absence->first_day,
                'return_date' => $absence->return_date,
                'cancellable' => true,
            ])
            ->all());
    }

    public function cancel(string $membershipId, string $id): ?string
    {
        $absence = MemberAbsence::query()->where('membership_id', $membershipId)->whereKey($id)->lockForUpdate()->first();
        if ($absence === null) {
            return null;
        }
        if ($absence->state !== MemberAbsence::ACTIVE) {
            return self::ALREADY_CANCELLED;
        }
        AggregateVersion::advance($absence, $absence->version);
        $absence->newQuery()->whereKey($absence->id)->update(['state' => 'ended']);

        return self::CANCELLED;
    }
}
