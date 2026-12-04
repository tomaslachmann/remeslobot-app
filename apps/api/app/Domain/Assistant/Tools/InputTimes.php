<?php

namespace App\Domain\Assistant\Tools;

use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Čas dne ve vstupu nástroje parťáka jako HH:MM v pásmu firmy (konec dne je 24:00), převedený na okamžiky. Jediné
 * místo toho převodu pro nástroje, které z věty řemeslníka zapisují čas do kalendáře (obsazeno `record_busy_time`,
 * domluvený termín `record_agreed_appointment`); dny ze vstupu jsou {@see InputDays}.
 *
 * Při nejednoznačném místním čase (podzimní dvojí hodina) se bere delší úsek, ať Bára nenabídne čas, kdy řemeslník
 * nemůže: začátek je první výskyt, konec druhý (rozhodnutí orchestrátora u #313, ne zakladatele).
 */
final readonly class InputTimes
{
    /** Úsek `$from`–`$to` dne `$date`, nebo `null`, když tvar nebo pořadí nesedí (přes půlnoc ani bez délky ne). */
    public static function range(LocalDate $date, mixed $from, mixed $to, Timezone $timezone): ?TimeRange
    {
        $start = self::time($from);
        $end = self::time($to);
        if ($start === null || $end === null || $start->secondsSinceMidnight() >= $end->secondsSinceMidnight() || $start->secondsSinceMidnight() >= 24 * 3600) {
            return null;
        }
        $day = $timezone->day($date);
        try {
            return new TimeRange($day->occurrences($start)[0], $day->endOccurrences($end)[1]);
        } catch (InvalidArgumentException) {
            // Oba časy v neexistující hodině jarní změny splynou do jednoho okamžiku: úsek nemá délku.
            return null;
        }
    }

    /** Začátek `$from` dne `$date` (první výskyt), nebo `null`, když tvar nesedí nebo je to konec dne. */
    public static function start(LocalDate $date, mixed $from, Timezone $timezone): ?CarbonImmutable
    {
        $start = self::time($from);

        return $start === null || $start->secondsSinceMidnight() >= 24 * 3600 ? null : $timezone->day($date)->occurrences($start)[0];
    }

    private static function time(mixed $value): ?LocalTime
    {
        try {
            return is_string($value) ? LocalTime::fromString($value) : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
