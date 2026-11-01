<?php

namespace App\Support\Time;

use Carbon\CarbonImmutable;

/**
 * Státní svátky a dny pracovního klidu v ČR (zákon č. 245/2000 Sb.).
 */
final class CzechHolidays
{
    /**
     * @return array<string, string> datum Y-m-d => název
     */
    public static function forYear(int $year): array
    {
        $easterSunday = self::easterSunday($year);

        $holidays = [
            "{$year}-01-01" => 'Den obnovy samostatného českého státu, Nový rok',
            $easterSunday->subDays(2)->toDateString() => 'Velký pátek',
            $easterSunday->addDay()->toDateString() => 'Velikonoční pondělí',
            "{$year}-05-01" => 'Svátek práce',
            "{$year}-05-08" => 'Den vítězství',
            "{$year}-07-05" => 'Den slovanských věrozvěstů Cyrila a Metoděje',
            "{$year}-07-06" => 'Den upálení mistra Jana Husa',
            "{$year}-09-28" => 'Den české státnosti',
            "{$year}-10-28" => 'Den vzniku samostatného československého státu',
            "{$year}-11-17" => 'Den boje za svobodu a demokracii',
            "{$year}-12-24" => 'Štědrý den',
            "{$year}-12-25" => '1. svátek vánoční',
            "{$year}-12-26" => '2. svátek vánoční',
        ];
        ksort($holidays);

        return $holidays;
    }

    public static function isHoliday(string $date): bool
    {
        return array_key_exists($date, self::forYear((int) substr($date, 0, 4)));
    }

    /**
     * Velikonoční neděle v gregoriánském kalendáři (anonymní algoritmus).
     */
    private static function easterSunday(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($year, $month, $day, 0, 0, 0, 'UTC') ?? throw new \LogicException('Neplatné datum Velikonoc.');
    }
}
