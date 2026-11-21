<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Appointments\Booking\OfferableWindows;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Location\GeoPoint;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRoutes;
use App\Support\Database\OutsideTransaction;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;

/**
 * Zkrátí volná okna o cestu autem od termínu před oknem a k termínu po něm (#143, zakladatel
 * 2. 11. 2026: „nemuzeme pocitat 15 minut, kdyz bude hodinova vzdalenost mezi misty“). Okno pak
 * začíná nejdřív, kdy člen od předchozího termínu dojede, a končí tak, aby stihl další.
 *
 * Kód dojezd nehádá (CONTEXT: Dojezd). Když ho nejde zjistit (soused nebo cíl bez ověřeného místa,
 * poloha mimo pokrytí, bez spojení, výpadek geocodingu nebo tras), zůstane okno na té straně jen
 * podle kalendáře a {@see TravelCoverage} to řekne, aby se Bára mohla zeptat. Dojezd je čas bez
 * provozu, zaokrouhlený nahoru na minuty.
 *
 * Všechny dojezdy jedním dotazem na matici. Volá síť (geocoding, trasy), proto mimo transakci.
 *
 * TODO(#143): rezervu na špičku a na to, co je kolem cesty, kód nepočítá, určí ji Bára (ADR 0046);
 * cestu od výchozího místa člena na první termín dne a zpět a zarovnání nabízených časů zakladatel
 * ještě nerozhodl.
 */
final readonly class WindowTravel
{
    public function __construct(private Geocoding $geocoding, private DrivingRoutes $routes) {}

    /**
     * @param  string|null  $destinationPlaceId  ověřené místo, kam se jede (místo realizace zákazníka)
     * @param  list<WindowLegs>  $legs  okna z `$free` se sousedy ({@see DayNeighbours})
     */
    public function shorten(string $companyId, OfferableWindows $free, ?string $destinationPlaceId, array $legs): TravelledWindows
    {
        OutsideTransaction::assert('WindowTravel::shorten', 'volá síť (geocoding, trasy), nesmí běžet v otevřené transakci');
        $neighbours = array_values(array_filter(array_merge(...array_map(fn (WindowLegs $leg) => [$leg->before, $leg->after], $legs))));
        if ($neighbours === []) {
            return new TravelledWindows($free, TravelCoverage::Counted);
        }
        if ($destinationPlaceId === null) {
            return new TravelledWindows($free, TravelCoverage::NoDestination);
        }
        $points = $this->points($companyId, [$destinationPlaceId, ...array_map(fn (TravelNeighbour $neighbour) => $neighbour->placeId, $neighbours)]);
        if (! isset($points[$destinationPlaceId])) {
            return new TravelledWindows($free, TravelCoverage::Incomplete);
        }
        $index = array_flip(array_keys($points));
        $matrix = $this->routes->matrix(array_values($points), array_values($points));
        // Minuty cesty mezi místem souseda a cílem; `null` = dojezd neznáme.
        $minutes = function (?string $placeId, bool $toDestination) use ($index, $matrix, $destinationPlaceId): ?int {
            if ($placeId === null || ! isset($index[$placeId])) {
                return null;
            }
            $route = $toDestination ? $matrix->between($index[$placeId], $index[$destinationPlaceId]) : $matrix->between($index[$destinationPlaceId], $index[$placeId]);

            return self::wholeMinutes($route);
        };

        $complete = true;
        $windows = [];
        foreach ($legs as $leg) {
            $arrival = $leg->before === null ? 0 : $minutes($leg->before->placeId, true);
            $departure = $leg->after === null ? 0 : $minutes($leg->after->placeId, false);
            $complete = $complete && $arrival !== null && $departure !== null;
            $start = max($leg->window->start, ($leg->before?->at ?? $leg->window->start)->addMinutes($arrival ?? 0));
            $end = min($leg->window->end, ($leg->after?->at ?? $leg->window->end)->subMinutes($departure ?? 0));
            if ($start < $end && ($free->minutes === null || $start->addMinutes($free->minutes) <= $end)) {
                $windows[] = new TimeRange($start, $end);
            }
        }

        return new TravelledWindows(new OfferableWindows($windows, $free->earliest, $free->minutes), $complete ? TravelCoverage::Counted : TravelCoverage::Incomplete);
    }

    /**
     * Polohy ověřených míst, každé jednou; místo, jehož polohu geocoding teď nevrátí, chybí.
     *
     * @param  list<string|null>  $placeIds
     * @return array<string, GeoPoint>
     */
    private function points(string $companyId, array $placeIds): array
    {
        $points = [];
        foreach (array_unique(array_filter($placeIds, is_string(...))) as $placeId) {
            $point = CompanyContext::actingFor($companyId, fn () => $this->geocoding->location($placeId))->point;
            if ($point !== null) {
                $points[$placeId] = $point;
            }
        }

        return $points;
    }

    private static function wholeMinutes(DrivingRoute $route): ?int
    {
        return $route->durationSeconds === null ? null : (int) ceil($route->durationSeconds / 60);
    }
}
