<?php

namespace App\Domain\Appointments\Booking;

use App\Domain\Actions\Rejection;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Části termínu, jak je přinese příkaz: neprázdný seznam úseků `[od, do)` seřazených bez
 * překryvu, každý v jednom dni firmy (ten se uloží jako `local_date`, ADR 0038).
 */
final readonly class AppointmentTimes
{
    /**
     * @param  non-empty-list<array{TimeRange, LocalDate}>  $days
     */
    private function __construct(public array $days) {}

    /**
     * @param  array<mixed>  $during
     *
     * @throws Rejection `invalid_times`
     */
    public static function of(array $during, Timezone $timezone): self
    {
        if ($during === [] || ! array_is_list($during)) {
            throw new Rejection('invalid_times', 'Termín potřebuje aspoň jeden úsek.');
        }
        $days = [];
        $previous = null;
        foreach ($during as $range) {
            if (! $range instanceof TimeRange) {
                throw new Rejection('invalid_times', 'Úsek termínu musí být časový interval.');
            }
            [$date, $lastDay] = $timezone->localDays($range);
            if ((string) $date !== (string) $lastDay) {
                throw new Rejection('invalid_times', 'Každý úsek termínu leží v jednom dni.');
            }
            if ($previous !== null && $range->start < $previous->end) {
                throw new Rejection('invalid_times', 'Úseky termínu jdou po sobě a nepřekrývají se.');
            }
            $days[] = [$range, $date];
            $previous = $range;
        }

        return new self($days);
    }

    /** @return non-empty-list<TimeRange> */
    public function ranges(): array
    {
        return array_map(fn (array $day) => $day[0], $this->days);
    }

    /**
     * Lhůta na potvrzení termínu s tímto časem: lhůta `$deadline` ({@see HoldDeadline}), nejpozději ale
     * začátek termínu (zakladatel k review #185, otázka 6). U přesunu domluveného termínu má strop i začátkem
     * původního termínu `$originalStart` (rozhodnutí orchestrátora k review #1920): na přesun
     * termínu, který už začal, se dál nečeká, po vypršení zůstává původní termín domluvený. Je to jen strop lhůty:
     * potvrzení po ní kód neodmítá.
     */
    public function expiry(CarbonImmutable $deadline, ?CarbonImmutable $originalStart = null): CarbonImmutable
    {
        return min($deadline, $this->days[0][0]->start, $originalStart ?? $deadline);
    }

    /** Celý rozsah od začátku první části do konce poslední. */
    public function span(): TimeRange
    {
        return new TimeRange($this->days[0][0]->start, $this->days[array_key_last($this->days)][0]->end);
    }
}
