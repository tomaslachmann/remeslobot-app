<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Pracovní doba firmy po dnech v týdnu v jejím časovém pásmu.
 * Ve svátek pracovní doba neexistuje.
 *
 * Změna času: v jarní mezeře se čas přichytí k okamžiku přechodu, takže se úsek
 * jen zkrátí, a když z něj nic nezbude, vypadne. V podzimní dvojí hodině bere
 * začátek úseku první výskyt. Konec v ní bere druhý výskyt jen u úseku, který začal
 * před ní: ten ji překračuje, a trvá proto o hodinu déle. Úsek, který ve dvojí
 * hodině začal, v ní končí ve stejném výskytu jako začátek.
 * Úsek, který začíná po konci předchozího ve druhém výskytu, začíná také ve druhém,
 * takže se úseky jednoho dne nepřekryjí.
 */
final readonly class WorkingHours
{
    /**
     * @param  array<int, list<array{LocalTime, LocalTime}>>  $week
     */
    private function __construct(
        public Timezone $timezone,
        private array $week,
    ) {}

    /**
     * @param  array<mixed>  $week  ISO den (1 = pondělí) => úseky [['07:00', '17:00'], …]; konec smí být 24:00
     */
    public static function fromArray(Timezone $timezone, array $week): self
    {
        $valid = [];

        foreach ($week as $day => $ranges) {
            if (! is_int($day) || $day < 1 || $day > 7) {
                throw new InvalidArgumentException("Neplatný den v týdnu: {$day}.");
            }
            if (! is_array($ranges) || ! array_is_list($ranges)) {
                throw new InvalidArgumentException("Úseky dne {$day} musí být seznam.");
            }

            $dayRanges = [];

            foreach ($ranges as $range) {
                if (! is_array($range) || ! array_is_list($range) || count($range) !== 2 || ! is_string($range[0]) || ! is_string($range[1])) {
                    throw new InvalidArgumentException("Úsek dne {$day} musí být [od, do].");
                }

                [$from, $to] = [LocalTime::fromString($range[0]), LocalTime::fromString($range[1])];

                if ($from->secondsSinceMidnight() >= $to->secondsSinceMidnight()) {
                    throw new InvalidArgumentException("Neplatný úsek pracovní doby {$from}–{$to}.");
                }

                $dayRanges[] = [$from, $to];
            }

            usort($dayRanges, fn (array $a, array $b) => $a[0]->secondsSinceMidnight() <=> $b[0]->secondsSinceMidnight());

            for ($i = 1; $i < count($dayRanges); $i++) {
                if ($dayRanges[$i][0]->secondsSinceMidnight() < $dayRanges[$i - 1][1]->secondsSinceMidnight()) {
                    throw new InvalidArgumentException("Úseky pracovní doby se překrývají ({$dayRanges[$i][0]} < {$dayRanges[$i - 1][1]}).");
                }
            }

            $valid[$day] = $dayRanges;
        }

        ksort($valid);

        return new self($timezone, $valid);
    }

    /**
     * Výchozí pracovní doba řemeslníka: pondělí až pátek 7:00–17:00.
     */
    public static function default(Timezone $timezone): self
    {
        $weekday = [['07:00', '17:00']];

        return self::fromArray($timezone, [1 => $weekday, 2 => $weekday, 3 => $weekday, 4 => $weekday, 5 => $weekday]);
    }

    /**
     * Týden ve tvaru, který přijme `fromArray`.
     *
     * @return array<int, list<array{string, string}>>
     */
    public function toArray(): array
    {
        return array_map(
            fn (array $ranges) => array_map(fn (array $range) => [(string) $range[0], (string) $range[1]], $ranges),
            $this->week,
        );
    }

    /**
     * Pracovní úseky v daný den jako okamžiky v UTC.
     *
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    public function on(LocalDate $date, HolidayCalendar $holidays): array
    {
        $ranges = $this->week[$date->dayOfWeek()] ?? [];

        // Den bez pracovní doby nepotřebuje svátky (ani pro rok mimo tabulku).
        if ($ranges === [] || $holidays->isHoliday($date)) {
            return [];
        }

        $day = $this->timezone->day($date);
        $result = [];
        $previousEnd = null;

        foreach ($ranges as [$from, $to]) {
            $first = $day->instant($from, Occurrence::First);
            $last = $day->instant($from, Occurrence::Last);

            // Po konci předchozího úseku ve druhém výskytu začne i tento ve druhém.
            $occurrence = $previousEnd !== null && $first < $previousEnd ? Occurrence::Last : Occurrence::First;
            $start = $occurrence === Occurrence::First ? $first : $last;

            // Začátek ve dvojí hodině: konec ve stejném výskytu. Začátek mimo ni: úsek,
            // který v ní končí, ji překračuje, a končí proto ve druhém výskytu.
            $end = $day->instant($to, $first->equalTo($last) ? Occurrence::Last : $occurrence);

            if ($start < $end) {
                $result[] = [$start, $end];
                $previousEnd = $end;
            }
        }

        return $result;
    }
}
