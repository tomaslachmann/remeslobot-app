<?php

namespace App\Domain\Calendar\Entries\Absence;

use App\Domain\Actions\AggregateVersion;
use App\Domain\Calendar\Absence;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Calendar\Stored\Absence\MemberAbsence;
use App\Domain\Company\Company;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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

    /** Zrušená nepřítomnost je podnět: řemeslník je zpátky dřív, nebo ji mění (#1610). */
    public function cancellationWakesAssistant(): bool
    {
        return true;
    }

    public function entries(string $membershipId, TimeRange $range, Timezone $timezone): array
    {
        [$first, $last] = $timezone->localDays($range);

        return array_values($this->overlapping($membershipId, $first, $last)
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

    /**
     * Trvající nepřítomnosti člena, které zasahují do místních dnů `$first`–`$last` (včetně), od nejdřívější.
     *
     * @return Collection<int, MemberAbsence>
     */
    public function overlapping(string $membershipId, LocalDate $first, LocalDate $last): Collection
    {
        return $this->active($membershipId)->whereRaw("during && daterange(?::date, ?::date, '[]')", [(string) $first, (string) $last])->get();
    }

    /**
     * Trvající nepřítomnosti člena, které končí po dni `$day` nebo ho zahrnují (i budoucí), od nejdřívější.
     *
     * @return Collection<int, MemberAbsence>
     */
    public function notEndedBy(string $membershipId, LocalDate $day): Collection
    {
        return $this->active($membershipId)->whereRaw("during && daterange(?::date, null, '[)')", [(string) $day])->get();
    }

    /**
     * Kdo z členů je pryč dnes (`returns_today: false`), nebo se dnes vrátil (`returns_today: true`), pro složku myšlení
     * (#1610). Den návratu je konec řetězu překrývajících se a navazujících nepřítomností ({@see Absence::returnFrom()}),
     * `first_day` první nepřítomnost řetězu, která dne dosahuje. Ukončená nepřítomnost nikoho nevrací ani nedrží.
     *
     * @return list<array{first_day: string, return_date: string, returns_today: bool}>
     */
    public function around(LocalDate $today): array
    {
        $yesterday = $today->previous();
        $found = [];
        foreach ($this->activeFrom($yesterday)->groupBy('membership_id') as $rows) {
            $days = array_values($rows->map(fn (MemberAbsence $row) => $row->absence())->all());
            $stays = Absence::returnFrom($days, $today) !== null;
            $day = $stays ? $today : $yesterday;
            $first = $rows->first(fn (MemberAbsence $row) => $row->absence()->includes($day));
            $return = Absence::returnFrom($days, $day);
            if ($first !== null && $return !== null && ($stays || $return->compare($today) === 0)) {
                $found[] = ['first_day' => $first->first_day, 'return_date' => (string) $return, 'returns_today' => ! $stays];
            }
        }

        return $found;
    }

    /**
     * Je den návratu téhle nepřítomnosti opravdu návrat? Ne, když byla ukončena, nebo když člen ten den pořád drží
     * jiná (navazující) nepřítomnost: skutečný návrat je pak až konec té druhé (#1610).
     */
    public function returnsOnItsDay(string $absenceId): bool
    {
        $absence = MemberAbsence::query()->whereKey($absenceId)->first();
        if ($absence === null || $absence->state !== MemberAbsence::ACTIVE) {
            return false;
        }
        $return = LocalDate::fromString($absence->return_date);

        // Dvě nepřítomnosti téhož člena se stejným návratem dají jeden podnět: ten s nejmenším ID.
        return ! $this->active($absence->membership_id)->get()->contains(fn (MemberAbsence $row) => $row->absence()->includes($return)
            || ($row->id !== $absence->id && $row->return_date === $absence->return_date && $row->id < $absence->id));
    }

    /**
     * Trvající nepřítomnosti všech členů firmy, které zasahují do dne `$day` nebo po něm.
     *
     * @return Collection<int, MemberAbsence>
     */
    private function activeFrom(LocalDate $day): Collection
    {
        return MemberAbsence::query()->where('state', MemberAbsence::ACTIVE)->whereRaw("during && daterange(?::date, null, '[)')", [(string) $day])->orderByRaw('lower(during)')->get();
    }

    /** @return Builder<MemberAbsence> */
    private function active(string $membershipId): Builder
    {
        return MemberAbsence::query()->where('membership_id', $membershipId)->where('state', MemberAbsence::ACTIVE)->orderByRaw('lower(during)');
    }

    public function cancel(string $membershipId, string $id): ?array
    {
        $absence = MemberAbsence::query()->where('membership_id', $membershipId)->whereKey($id)->lockForUpdate()->first();
        if ($absence === null) {
            return null;
        }
        $days = $absence->absence();
        $timezone = Company::current()->timezone;
        $during = $timezone->days($days->firstDay, $days->returnDate->previous());
        if ($absence->state !== MemberAbsence::ACTIVE) {
            return ['outcome' => self::ALREADY_CANCELLED, 'during' => $during];
        }
        AggregateVersion::advance($absence, $absence->version);
        $absence->newQuery()->whereKey($absence->id)->update(['state' => self::ENDED]);

        return ['outcome' => self::CANCELLED, 'during' => $during];
    }
}
