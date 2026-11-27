<?php

namespace App\Domain\Calendar\Entries\Absence;

use App\Domain\Actions\AggregateVersion;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Calendar\Stored\Absence\MemberAbsence;
use App\Domain\Company\Company;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Nepřítomnost člena (`absences`, #314). Zrušení je ukončení: záznam zůstane se stavem `ended`, žádný den nezabírá
 * (`Absence::includes`) a verze se posune. Nepřítomnost nemá zdroj mimo větu řemeslníka, vnější kalendáře ji nepíšou.
 */
final readonly class AbsenceEntries implements CalendarEntryKind
{
    /** Stav ukončené nepřítomnosti ({@see MemberAbsence::ACTIVE} je trvající). */
    public const string ENDED = 'ended';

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
                'sort_unix' => $timezone->days(LocalDate::fromString($absence->first_day), LocalDate::fromString($absence->first_day))->start->getTimestamp(),
                'first_day' => $absence->first_day,
                'return_date' => $absence->return_date,
                'cancellable' => true,
            ])
            ->all());
    }

    public function cancel(string $membershipId, string $id): ?array
    {
        $absence = MemberAbsence::query()->where('membership_id', $membershipId)->whereKey($id)->lockForUpdate()->first();
        if ($absence === null) {
            return null;
        }
        $during = self::span($absence);
        if ($absence->state !== MemberAbsence::ACTIVE) {
            return ['outcome' => self::ALREADY_CANCELLED, 'during' => $during];
        }
        AggregateVersion::advance($absence, $absence->version);
        $absence->newQuery()->whereKey($absence->id)->update(['state' => self::ENDED]);

        return ['outcome' => self::CANCELLED, 'during' => $during];
    }

    public function during(string $id): ?TimeRange
    {
        $absence = MemberAbsence::query()->find($id);

        return $absence === null ? null : self::span($absence);
    }

    /** Dny nepřítomnosti jako čas od půlnoci prvního dne do půlnoci dne návratu v pásmu firmy. */
    private static function span(MemberAbsence $absence): TimeRange
    {
        $days = $absence->absence();

        return Company::current()->timezone->days($days->firstDay, $days->returnDate->previous());
    }
}
