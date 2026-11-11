<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Průběh rozdělané zakázky (#949, návrh 11c „2. den ze 3 · zítra 7:30“): kolikátý den z kolika
 * a kdy se pokračuje. Počítá se ze všech naplánovaných návštěv zakázky v kalendáři firmy, bez
 * ohledu na to, kdo jede (zakladatel 10. 11. 2026). Dny jsou dny firmy v jejím pásmu: dvě části
 * téhož dne jsou jeden den.
 *
 * TODO(#596): s rolemi se průběh omezí podle toho, kdo čte.
 */
final class JobProgress
{
    /**
     * `day` je počet dnů, kdy už některá část začala (dokud nezačala žádná, je to 0), `days` počet
     * všech dnů s návštěvou a `next_at` začátek nejbližší části, která ještě nezačala (`null`,
     * když už žádná nepřijde). Bez naplánované návštěvy průběh není.
     *
     * @param  list<TimeRange>  $parts  části domluvených termínů zakázky
     * @return array{day: int, days: int, next_at: string|null}|null
     */
    public static function of(array $parts, CarbonImmutable $now, Timezone $timezone): ?array
    {
        if ($parts === []) {
            return null;
        }
        $days = [];
        $started = [];
        $next = null;

        foreach ($parts as $part) {
            $date = (string) $timezone->localDate($part->start);
            $days[$date] = true;
            if ($part->start <= $now) {
                $started[$date] = true;
            } elseif ($next === null || $part->start < $next) {
                $next = $part->start;
            }
        }

        return [
            'day' => count($started),
            'days' => count($days),
            'next_at' => $next === null ? null : IsoTimeRange::instantIn($next, $timezone),
        ];
    }
}
