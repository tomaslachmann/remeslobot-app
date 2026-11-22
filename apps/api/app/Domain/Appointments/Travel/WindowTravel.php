<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Location\GeoPoint;
use App\Domain\Routing\DrivingRoutes;
use App\Support\Database\OutsideTransaction;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Closure;

/**
 * Zkrátí volná okna o dojezd autem od termínu před oknem a k termínu po něm (#143, zakladatel
 * 2. 11. 2026: „nemuzeme pocitat 15 minut, kdyz bude hodinova vzdalenost mezi misty“). Okno pak
 * začíná nejdřív, kdy člen od předchozího termínu dojede, a končí tak, aby stihl další.
 *
 * Kód dojezd nehádá (CONTEXT: Dojezd). Když ho nejde zjistit (soused nebo cíl bez ověřeného místa,
 * poloha mimo pokrytí, bez spojení, výpadek geocodingu nebo tras), zůstane okno na té straně jen
 * podle kalendáře a výsledek to řekne, aby se Bára mohla zeptat. Dojezd je čas bez provozu,
 * zaokrouhlený nahoru na minuty; okna kód nezarovnává a rezervu nepočítá, obojí určí Bára z minut
 * u okna (ADR 0046).
 *
 * Všechny dojezdy jedním dotazem na matici, jen potřebné směry: od míst před okny k cíli a od cíle
 * k místům po oknech. Volá síť (geocoding, trasy), proto mimo transakci. Polohy se zjišťují po
 * jedné, cíl první; skončí u prvního výpadku geocodingu a po `routing.travel_lookup_budget`
 * sekundách se další místo už neptá, aby volání nedrželo rozhovor.
 *
 * TODO(#143): dojezd z výchozího místa člena na první termín dne a zpět; výchozí místa naplní
 * seznámení (#870). Dojezdy zatím nebere podržení termínu, `AlternativeSlots::surveys()` ani jiné
 * časy po srážce, a `stillFree()` u tvrzení `free_window` ověřuje čas jen proti kalendáři: okno
 * vydané před změnou sousedního termínu tak projde se starým dojezdem.
 */
final readonly class WindowTravel
{
    public function __construct(private Geocoding $geocoding, private DrivingRoutes $routes) {}

    /**
     * @param  list<WindowLegs>  $legs  okna se sousedními termíny ({@see DayNeighbours})
     * @param  int|null  $minutes  délka času, který se do okna musí vejít; `null` = délku druh neurčuje
     * @param  string|null  $destinationPlaceId  ověřené místo, kam se jede (místo realizace zákazníka)
     */
    public function shorten(string $companyId, array $legs, ?int $minutes, ?string $destinationPlaceId): TravelledWindows
    {
        OutsideTransaction::assert('WindowTravel::shorten', 'volá síť (geocoding, trasy), nesmí běžet v otevřené transakci');
        if ($legs === []) {
            return new TravelledWindows([], TravelCoverage::NoWindows);
        }
        $unchanged = array_map(fn (WindowLegs $leg) => new TravelledWindow($leg->window), $legs);
        if (array_all($legs, fn (WindowLegs $leg) => $leg->before === null && $leg->after === null)) {
            return new TravelledWindows($unchanged, TravelCoverage::NoNeighbours);
        }
        if ($destinationPlaceId === null) {
            return new TravelledWindows($unchanged, TravelCoverage::NoDestination);
        }
        $drive = $this->drive(
            $companyId,
            $destinationPlaceId,
            self::placeIds(array_map(fn (WindowLegs $leg) => $leg->before, $legs)),
            self::placeIds(array_map(fn (WindowLegs $leg) => $leg->after, $legs)),
        );

        $complete = true;
        $windows = [];
        foreach ($legs as $leg) {
            $minutesOf = [];
            if ($leg->before !== null) {
                $minutesOf[TravelledWindow::FROM_PREVIOUS] = $drive($leg->before->placeId, true);
            }
            if ($leg->after !== null) {
                $minutesOf[TravelledWindow::TO_NEXT] = $drive($leg->after->placeId, false);
            }
            $complete = $complete && ! in_array(null, $minutesOf, true);
            $start = max($leg->window->start, ($leg->before->at ?? $leg->window->start)->addMinutes($minutesOf[TravelledWindow::FROM_PREVIOUS] ?? 0));
            $end = min($leg->window->end, ($leg->after->at ?? $leg->window->end)->subMinutes($minutesOf[TravelledWindow::TO_NEXT] ?? 0));
            if ($start < $end && ($minutes === null || $start->addMinutes($minutes) <= $end)) {
                $windows[] = new TravelledWindow(new TimeRange($start, $end), $minutesOf);
            }
        }

        return new TravelledWindows($windows, $complete ? TravelCoverage::Counted : TravelCoverage::Incomplete);
    }

    /**
     * Minuty jízdy mezi místem sousedního termínu a cílem: s `true` od místa k cíli, s `false`
     * od cíle k místu. `null` = dojezd neznáme.
     *
     * @param  list<string>  $before  místa termínů před okny
     * @param  list<string>  $after  místa termínů po oknech
     * @return Closure(string|null, bool): (int|null)
     */
    private function drive(string $companyId, string $destinationPlaceId, array $before, array $after): Closure
    {
        $points = $this->points($companyId, [$destinationPlaceId, ...$before, ...$after]);
        $destination = $points[$destinationPlaceId] ?? null;
        $from = array_values(array_filter($before, fn (string $placeId) => isset($points[$placeId])));
        $to = array_values(array_filter($after, fn (string $placeId) => isset($points[$placeId])));
        if ($destination === null || ($from === [] && $to === [])) {
            return fn (?string $placeId, bool $toDestination): ?int => null;
        }
        // Řádek i sloupec 0 je cíl, za ním místa před okny (řádky) a po oknech (sloupce).
        $matrix = $this->routes->matrix(
            [$destination, ...array_map(fn (string $placeId) => $points[$placeId], $from)],
            [$destination, ...array_map(fn (string $placeId) => $points[$placeId], $to)],
        );
        $rows = array_flip($from);
        $columns = array_flip($to);

        return function (?string $placeId, bool $toDestination) use ($matrix, $rows, $columns): ?int {
            $index = $placeId === null ? null : ($toDestination ? $rows : $columns)[$placeId] ?? null;
            if ($index === null) {
                return null;
            }
            $seconds = ($toDestination ? $matrix->between($index + 1, 0) : $matrix->between(0, $index + 1))->durationSeconds;

            return $seconds === null ? null : (int) ceil($seconds / 60);
        };
    }

    /**
     * Polohy ověřených míst v pořadí `$placeIds`, každé jednou. Místo, které geocoding nezná, chybí.
     * U prvního výpadku geocodingu nebo po vyčerpání času končí; místa, na která nedošlo, chybí taky.
     *
     * @param  list<string>  $placeIds
     * @return array<string, GeoPoint>
     */
    private function points(string $companyId, array $placeIds): array
    {
        $budget = config('routing.travel_lookup_budget');
        $deadline = microtime(true) + (is_numeric($budget) ? (float) $budget : 0.0);
        $points = [];
        foreach (array_values(array_unique($placeIds)) as $order => $placeId) {
            if ($order > 0 && microtime(true) >= $deadline) {
                break;
            }
            $location = CompanyContext::actingFor($companyId, fn () => $this->geocoding->location($placeId));
            if ($location->status === GeocodingStatus::Unavailable) {
                break;
            }
            if ($location->point !== null) {
                $points[$placeId] = $location->point;
            }
        }

        return $points;
    }

    /**
     * @param  list<TravelNeighbour|null>  $neighbours
     * @return list<string> ověřená místa sousedních termínů, každé jednou
     */
    private static function placeIds(array $neighbours): array
    {
        return array_values(array_unique(array_filter(array_map(fn (?TravelNeighbour $neighbour) => $neighbour?->placeId, $neighbours), is_string(...))));
    }
}
