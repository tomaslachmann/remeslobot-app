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
            $date = $timezone->localDate($range->start);
            if ((string) $date !== (string) $timezone->localDate($range->end->subMicrosecond())) {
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
     * Lhůta na potvrzení termínu s tímto časem: 12:00 dalšího pracovního dne, nejpozději ale
     * začátek termínu (zakladatel k review #185, otázka 6).
     */
    public function expiry(CarbonImmutable $deadline): CarbonImmutable
    {
        return min($deadline, $this->days[0][0]->start);
    }

    /** Celý rozsah od začátku první části do konce poslední. */
    public function span(): TimeRange
    {
        return new TimeRange($this->days[0][0]->start, $this->days[array_key_last($this->days)][0]->end);
    }
}
