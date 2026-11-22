<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Calendar\Availability;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Calendar\WindowExtent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Volná okna člena pro bloky rozhovoru s řemeslníkem (volno #219, mezery dne #602): celá okna z kalendáře
 * ({@see Availability}, #26) od teď, každé s tím, jakou část pracovního dne zabírá ({@see WindowExtent}).
 * Jediné místo, které okno do bloku skládá, aby vypadalo v obou blocích stejně. Čas převádí {@see IsoTimeRange}.
 *
 * @phpstan-type FreeWindow array{start: string, end: string, extent: string}
 */
final class TradesmanFreeTime
{
    /**
     * Okna člena `$memberId` v `$days` (konec musí být po `$now`): okno, které už začalo, je od teď. Vedle nich
     * jména zdrojů, které kalendář nezná (`unknown`): neznámé není volné. Firma bez pracovní doby okna nemá.
     *
     * @return array{windows: list<FreeWindow>, unknown: list<string>}|CalendarNotConfigured
     */
    public static function windows(ToolRun $run, string $memberId, TimeRange $days, CarbonImmutable $now, Timezone $timezone): array|CalendarNotConfigured
    {
        $range = new TimeRange(max($days->start, $now), $days->end);
        $known = CompanyContext::run($run->turn->companyId, fn () => app(CompanyCalendar::class)->known($memberId, $range));
        if ($known instanceof CalendarNotConfigured) {
            return $known;
        }
        $availability = app(Availability::class);
        $windows = [];
        foreach ($availability->slots($known->snapshot, $range) as $free) {
            $window = new TimeRange(max($free->start, $now), $free->end);
            $windows[] = [
                'start' => IsoTimeRange::instantIn($window->start, $timezone),
                'end' => IsoTimeRange::instantIn($window->end, $timezone),
                'extent' => WindowExtent::of($window, $availability->workingRanges($known->snapshot, $timezone->localDate($window->start)))->value,
            ];
        }

        return ['windows' => $windows, 'unknown' => $known->unknown];
    }
}
