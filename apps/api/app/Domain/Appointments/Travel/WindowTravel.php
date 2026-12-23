<?php

namespace App\Domain\Appointments\Travel;

use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\HomeBase\MemberHomeBases;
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
 * začíná nejdřív, kdy člen od předchozího termínu dojede, a končí tak, aby stihl další. Na straně,
 * kde okno ten den termín nemá, jede člen z výchozího místa nebo se do něj vrací (zakladatel
 * 3. 11. 2026: „podle vzdálenosti od domu/ostatbivh zakazek“): vyjíždí nejdřív na začátku prvního
 * volného okna dne a zpět je nejpozději na konci posledního ({@see WindowLegs}).
 *
 * Kód dojezd nehádá (CONTEXT: Dojezd). Když ho nejde zjistit (soused, cíl nebo výchozí místo bez
 * polohy, poloha mimo pokrytí, bez spojení, výpadek geocodingu nebo tras), zůstane okno na té straně
 * jen podle kalendáře a výsledek to řekne, aby se Bára mohla zeptat. Dojezd je čas bez provozu,
 * zaokrouhlený nahoru na minuty; okna kód nezarovnává a rezervu nepočítá, obojí určí Bára z minut
 * u okna (ADR 0046).
 *
 * Všechny dojezdy jedním dotazem na matici, jen potřebné směry: od míst před okny a z výchozího
 * místa k cíli a od cíle k místům po oknech a do výchozího místa. Volá síť (geocoding, trasy),
 * proto mimo transakci. Polohy se zjišťují po jedné, cíl první, výchozí místo hned po něm; skončí
 * u prvního výpadku geocodingu a po `routing.travel_lookup_budget` sekundách se na další místo,
 * ani na výchozí, už neptá, aby volání nedrželo rozhovor.
 *
 * Volná okna zkracuje `list_free_slots` přímo; konkrétní časy (podržení a jiné časy místo něj) bere {@see ReachableTimes}.
 * TODO(#143), díl 2: volné časy scénáře, řešení srážky, `suggest_other_time`, `alternative_slots`, omluva se dvěma časy a portál zákazníka.
 */
final readonly class WindowTravel
{
    public function __construct(private Geocoding $geocoding, private DrivingRoutes $routes, private MemberHomeBases $homeBases) {}

    /**
     * @param  list<WindowLegs>  $legs  okna se sousedními termíny ({@see DayNeighbours})
     * @param  int|null  $minutes  délka času, který se do okna musí vejít; `null` = délku druh neurčuje
     * @param  string|null  $destinationPlaceId  ověřené místo, kam se jede (místo realizace zákazníka)
     * @param  HomeBase|null  $home  výchozí místo člena, kterému okna patří; `null` = ještě ho neřekl
     * @param  float|null  $lookupUntil  dokdy se smí hledat polohy míst, když jeden dotaz počítá okna po částech
     *                                   ({@see self::lookupUntil()}); `null` = rozpočet platí jen pro tohle volání
     */
    public function shorten(string $companyId, array $legs, ?int $minutes, ?string $destinationPlaceId, ?HomeBase $home, ?float $lookupUntil = null): TravelledWindows
    {
        OutsideTransaction::assert('WindowTravel::shorten', 'volá síť (geocoding, trasy), nesmí běžet v otevřené transakci');
        if ($legs === []) {
            return new TravelledWindows([], TravelCoverage::NoWindows, HomeTravel::NoSides);
        }
        $unchanged = array_map(fn (WindowLegs $leg) => new TravelledWindow($leg->window), $legs);
        // Proč dojezd od sousedních termínů a z výchozího místa není z čeho počítat; `null` = je.
        $noNeighbours = array_all($legs, fn (WindowLegs $leg) => $leg->before === null && $leg->after === null) ? TravelCoverage::NoNeighbours : null;
        $noHome = match (true) {
            array_all($legs, fn (WindowLegs $leg) => $leg->before !== null && $leg->after !== null) => HomeTravel::NoSides,
            $home === null => HomeTravel::NoHomeBase,
            $home->placeId === null && $home->point === null => HomeTravel::NoPosition,
            default => null,
        };
        if ($destinationPlaceId === null) {
            return new TravelledWindows($unchanged, $noNeighbours ?? TravelCoverage::NoDestination, $noHome ?? HomeTravel::NoDestination);
        }
        if ($noNeighbours !== null && $noHome !== null) {
            return new TravelledWindows($unchanged, $noNeighbours, $noHome);
        }
        $drive = $this->drive(
            $companyId,
            $destinationPlaceId,
            self::placeIds(array_map(fn (WindowLegs $leg) => $leg->before, $legs)),
            self::placeIds(array_map(fn (WindowLegs $leg) => $leg->after, $legs)),
            $noHome === null ? $home : null,
            $lookupUntil ?? self::lookupUntil(),
        );

        $unknown = [];
        $windows = [];
        foreach ($legs as $leg) {
            $from = $leg->before === null ? TravelledWindow::FROM_HOME : TravelledWindow::FROM_PREVIOUS;
            $to = $leg->after === null ? TravelledWindow::TO_HOME : TravelledWindow::TO_NEXT;
            $minutesOf = [];
            if ($leg->before !== null || $noHome === null) {
                $minutesOf[$from] = $drive($leg->before, true);
            }
            if ($leg->after !== null || $noHome === null) {
                $minutesOf[$to] = $drive($leg->after, false);
            }
            $unknown = [...$unknown, ...array_keys($minutesOf, null, true)];
            $start = max($leg->window->start, ($leg->before->at ?? $leg->day->start)->addMinutes($minutesOf[$from] ?? 0));
            $end = min($leg->window->end, ($leg->after->at ?? $leg->day->end)->subMinutes($minutesOf[$to] ?? 0));
            if ($start < $end && ($minutes === null || $start->addMinutes($minutes) <= $end)) {
                $windows[] = new TravelledWindow(new TimeRange($start, $end), $minutesOf);
            }
        }
        $missing = fn (string ...$sides): bool => array_intersect($sides, $unknown) !== [];

        return new TravelledWindows(
            $windows,
            $noNeighbours ?? ($missing(TravelledWindow::FROM_PREVIOUS, TravelledWindow::TO_NEXT) ? TravelCoverage::Incomplete : TravelCoverage::Counted),
            $noHome ?? ($missing(TravelledWindow::FROM_HOME, TravelledWindow::TO_HOME) ? HomeTravel::Incomplete : HomeTravel::Counted),
        );
    }

    /** Dokdy se smí hledat polohy míst, když dotaz začíná teď (`routing.travel_lookup_budget`). */
    public static function lookupUntil(): float
    {
        $budget = config('routing.travel_lookup_budget');

        return microtime(true) + (is_numeric($budget) ? (float) $budget : 0.0);
    }

    /**
     * Minuty jízdy mezi místem sousedního termínu a cílem: s `true` od místa k cíli, s `false`
     * od cíle k místu. Bez sousedního termínu je tím místem výchozí místo člena. `null` = dojezd neznáme.
     *
     * @param  list<string>  $before  místa termínů před okny
     * @param  list<string>  $after  místa termínů po oknech
     * @param  HomeBase|null  $home  výchozí místo s polohou, když se z něj nebo do něj jede
     * @return Closure(TravelNeighbour|null, bool): (int|null)
     */
    private function drive(string $companyId, string $destinationPlaceId, array $before, array $after, ?HomeBase $home, float $lookupUntil): Closure
    {
        [$points, $homePoint] = $this->points($companyId, [$destinationPlaceId, ...$before, ...$after], $home, $lookupUntil);
        $destination = $points[$destinationPlaceId] ?? null;
        $from = array_values(array_filter($before, fn (string $placeId) => isset($points[$placeId])));
        $to = array_values(array_filter($after, fn (string $placeId) => isset($points[$placeId])));
        if ($destination === null || ($from === [] && $to === [] && $homePoint === null)) {
            return fn (?TravelNeighbour $neighbour, bool $toDestination): ?int => null;
        }
        // Řádek i sloupec 0 je cíl, za ním místa před okny (řádky) a po oknech (sloupce), poslední výchozí místo.
        $ends = $homePoint === null ? [] : [$homePoint];
        $matrix = $this->routes->matrix(
            [$destination, ...array_map(fn (string $placeId) => $points[$placeId], $from), ...$ends],
            [$destination, ...array_map(fn (string $placeId) => $points[$placeId], $to), ...$ends],
        );
        $rows = array_flip($from);
        $columns = array_flip($to);

        return function (?TravelNeighbour $neighbour, bool $toDestination) use ($matrix, $rows, $columns, $homePoint): ?int {
            $places = $toDestination ? $rows : $columns;
            $index = $neighbour === null ? ($homePoint === null ? null : count($places)) : $places[$neighbour->placeId ?? ''] ?? null;
            if ($index === null) {
                return null;
            }
            $seconds = ($toDestination ? $matrix->between($index + 1, 0) : $matrix->between(0, $index + 1))->durationSeconds;

            return $seconds === null ? null : (int) ceil($seconds / 60);
        };
    }

    /**
     * Polohy ověřených míst v pořadí `$placeIds`, každé jednou, a poloha výchozího místa. Místo, které
     * geocoding nezná, chybí. U prvního výpadku geocodingu nebo po vyčerpání času končí; místa, na
     * která nedošlo, chybí taky. Výchozí místo se hledá hned po prvním místě (cíli), jen když ten polohu má;
     * vlastní souřadnice výchozího místa síť nepotřebují, proto platí i po vyčerpání času.
     *
     * @param  non-empty-list<string>  $placeIds
     * @return array{array<string, GeoPoint>, GeoPoint|null}
     */
    private function points(string $companyId, array $placeIds, ?HomeBase $home, float $lookupUntil): array
    {
        $points = [];
        $homePoint = null;
        foreach (array_values(array_unique($placeIds)) as $order => $placeId) {
            if ($order > 0 && microtime(true) >= $lookupUntil) {
                break;
            }
            $location = CompanyContext::actingFor($companyId, fn () => $this->geocoding->location($placeId));
            if ($location->status === GeocodingStatus::Unavailable) {
                break;
            }
            if ($location->point !== null) {
                $points[$placeId] = $location->point;
            }
            if ($order === 0 && $location->point !== null && $home !== null && ($home->placeId === null || microtime(true) < $lookupUntil)) {
                $homePoint = $this->homeBases->location($companyId, $home);
            }
        }

        return [$points, $homePoint];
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
