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
 * začátek úseku první výskyt a konec druhý, takže úsek přes ni trvá o hodinu déle.
 * Úsek, který začíná po konci předchozího ve druhém výskytu, začíná také ve druhém,
 * takže se úseky jednoho dne nepřekryjí.
 */
final readonly class WorkingHours
{
    /**
     * @param  array<int, list<array{string, string}>>  $week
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

                [$from, $to] = $range;

                if (preg_match(Timezone::TIME, $from) !== 1 || preg_match(Timezone::TIME, $to) !== 1 || $from >= $to) {
                    throw new InvalidArgumentException("Neplatný úsek pracovní doby {$from}–{$to}.");
                }

                $dayRanges[] = [$from, $to];
            }

            usort($dayRanges, fn (array $a, array $b) => strcmp($a[0], $b[0]));

            for ($i = 1; $i < count($dayRanges); $i++) {
                if ($dayRanges[$i][0] < $dayRanges[$i - 1][1]) {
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
        return $this->week;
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

        $result = [];
        $previousEnd = null;

        foreach ($ranges as [$from, $to]) {
            $start = $this->timezone->instant($date, $from, Occurrence::First);

            if ($previousEnd !== null && $start < $previousEnd) {
                $start = $this->timezone->instant($date, $from, Occurrence::Last);
            }

            $end = $this->timezone->instant($date, $to, Occurrence::Last);

            if ($start < $end) {
                $result[] = [$start, $end];
                $previousEnd = $end;
            }
        }

        return $result;
    }
}
