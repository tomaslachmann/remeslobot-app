<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pracovní doba firmy po dnech v týdnu v jejím časovém pásmu.
 * Ve státní svátek pracovní doba neexistuje.
 *
 * Změna času: úsek nebo jeho část v jarní mezeře (neexistující hodina) se zkrátí,
 * a když po převodu nezbude nic, vypadne. V podzimní dvojí hodině bere PHP druhý
 * výskyt (zimní čas), takže úsek 01:00–02:30 v den změny trvá 2,5 h.
 */
final readonly class WorkingHours
{
    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /** @var array<int, list<array{string, string}>> */
    public array $week;

    /**
     * @param  array<int, list<array{string, string}>>  $week  ISO den (1 = pondělí) => úseky ['07:00', '17:00']
     */
    public function __construct(
        public string $timezone,
        array $week,
    ) {
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException("Neznámé časové pásmo {$timezone}.");
        }

        foreach ($week as $day => $ranges) {
            if ($day < 1 || $day > 7) {
                throw new InvalidArgumentException("Neplatný den v týdnu: {$day}.");
            }

            usort($ranges, fn (array $a, array $b) => strcmp($a[0], $b[0]));
            $previousEnd = null;

            foreach ($ranges as [$from, $to]) {
                if (! preg_match(self::TIME, $from) || ! preg_match(self::TIME, $to) || $from >= $to) {
                    throw new InvalidArgumentException("Neplatný úsek pracovní doby {$from}–{$to}.");
                }
                if ($previousEnd !== null && $from < $previousEnd) {
                    throw new InvalidArgumentException("Úseky pracovní doby se překrývají ({$from} < {$previousEnd}).");
                }
                $previousEnd = $to;
            }

            $week[$day] = $ranges;
        }

        $this->week = $week;
    }

    /**
     * Výchozí pracovní doba řemeslníka: pondělí až pátek 7:00–17:00.
     */
    public static function default(string $timezone): self
    {
        $weekday = [['07:00', '17:00']];

        return new self($timezone, [1 => $weekday, 2 => $weekday, 3 => $weekday, 4 => $weekday, 5 => $weekday]);
    }

    /**
     * Pracovní úseky v daný den jako okamžiky v UTC.
     *
     * @param  string  $date  Y-m-d
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    public function on(string $date, HolidayCalendar $holidays): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);

        if (! $day instanceof CarbonImmutable || $day->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("Neplatné datum {$date}, čekám Y-m-d.");
        }

        if ($holidays->isHoliday($date)) {
            return [];
        }

        $result = [];

        foreach ($this->week[$day->dayOfWeekIso] ?? [] as [$from, $to]) {
            $start = CarbonImmutable::parse("{$date} {$from}", $this->timezone)->utc();
            $end = CarbonImmutable::parse("{$date} {$to}", $this->timezone)->utc();

            if ($start < $end) {
                $result[] = [$start, $end];
            }
        }

        return $result;
    }
}
