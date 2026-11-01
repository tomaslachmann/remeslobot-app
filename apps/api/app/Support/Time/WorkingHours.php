<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Pracovní doba firmy po dnech v týdnu v jejím časovém pásmu.
 * Ve státní svátek pracovní doba neexistuje.
 */
final readonly class WorkingHours
{
    /**
     * @param  array<int, list<array{string, string}>>  $week  ISO den (1 = pondělí) => úseky ['07:00', '17:00']
     */
    public function __construct(
        public string $timezone,
        public array $week,
    ) {
        foreach ($week as $day => $ranges) {
            if ($day < 1 || $day > 7) {
                throw new InvalidArgumentException("Neplatný den v týdnu: {$day}.");
            }
            foreach ($ranges as [$from, $to]) {
                if (! preg_match('/^\d{2}:\d{2}$/', $from) || ! preg_match('/^\d{2}:\d{2}$/', $to) || $from >= $to) {
                    throw new InvalidArgumentException("Neplatný úsek pracovní doby {$from}–{$to}.");
                }
            }
        }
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
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    public function on(string $date): array
    {
        if (CzechHolidays::isHoliday($date)) {
            return [];
        }

        $dayOfWeek = CarbonImmutable::parse($date, $this->timezone)->dayOfWeekIso;

        return array_map(fn (array $range) => [
            CarbonImmutable::parse("{$date} {$range[0]}", $this->timezone)->utc(),
            CarbonImmutable::parse("{$date} {$range[1]}", $this->timezone)->utc(),
        ], $this->week[$dayOfWeek] ?? []);
    }
}
