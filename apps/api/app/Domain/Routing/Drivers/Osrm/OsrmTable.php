<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRouteMatrix;
use App\Domain\Routing\RouteStatus;
use Illuminate\Http\Client\Response;

/**
 * Matice dojezdů službou OSRM `table`: `GET /table/v1/driving/{body}` se `sources`, `destinations`
 * a `annotations=duration,distance`. Dvojice bez spojení má v odpovědi `null` a je
 * {@see DrivingRoute::noRoute()}.
 *
 * Bod bez silnice v dosahu shodí celý dotaz kódem `NoSegment` a odpověď neříká strojově, který
 * to byl. Proto se pak každý bod ověří zvlášť (trasou z bodu do něj samého, {@see OsrmRoute})
 * a matice se spočítá znovu jen z těch, které silnici mají; ostatní dvojice jsou mimo pokrytí.
 * Ověřuje se každý bod jednou a jen do prvního výpadku.
 *
 * OSRM odmítne kódem `TooBig` dotaz, kde počet výchozích krát počet cílových poloh přesáhne
 * `max-table-size` na druhou (výchozí 100, tedy 10 000 dvojic; `src/engine/plugins/table.cpp`
 * ve v26.11.0). Takový dotaz skončí jako výpadek.
 */
final readonly class OsrmTable
{
    public function __construct(private OsrmClient $client, private OsrmRoute $route) {}

    /**
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     */
    public function matrix(array $from, array $to): DrivingRouteMatrix
    {
        $response = $this->send($from, $to);
        if ($response !== null && $response->json('code') === 'NoSegment') {
            return $this->withoutUnreachable($from, $to);
        }

        return $this->read($response, count($from), count($to));
    }

    /**
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     */
    private function withoutUnreachable(array $from, array $to): DrivingRouteMatrix
    {
        $reachable = $this->reachable([...$from, ...$to]);
        // Výpadek při ověřování, nebo `NoSegment`, který žádný bod nevysvětlí: dojezdy neznáme.
        if ($reachable === null || ! in_array(false, $reachable, true)) {
            return DrivingRouteMatrix::filled(count($from), count($to), DrivingRoute::unavailable());
        }

        return DrivingRouteMatrix::amongCovered(
            $from,
            $to,
            array_slice($reachable, 0, count($from)),
            array_slice($reachable, count($from)),
            fn (array $keptFrom, array $keptTo) => $this->read($this->send($keptFrom, $keptTo), count($keptFrom), count($keptTo)),
        );
    }

    /**
     * Má bod silnici v dosahu? Stejná poloha se ptá jednou.
     *
     * @param  list<GeoPoint>  $points
     * @return list<bool>|null pro každý bod ve stejném pořadí; `null`, když ověření některého selhalo
     */
    private function reachable(array $points): ?array
    {
        $known = [];
        $reachable = [];
        foreach ($points as $point) {
            $key = "{$point->latitude},{$point->longitude}";
            $known[$key] ??= $this->route->between($point, $point)->status;
            if ($known[$key] === RouteStatus::Unavailable) {
                return null;
            }
            $reachable[] = $known[$key] !== RouteStatus::OutsideCoverage;
        }

        return $reachable;
    }

    /**
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     */
    private function send(array $from, array $to): ?Response
    {
        return $this->client->get('table', [...$from, ...$to], [
            'sources' => implode(';', array_keys($from)),
            'destinations' => implode(';', range(count($from), count($from) + count($to) - 1)),
            'annotations' => 'duration,distance',
        ]);
    }

    private function read(?Response $response, int $fromCount, int $toCount): DrivingRouteMatrix
    {
        $rows = $response !== null && $response->json('code') === 'Ok'
            ? self::rows($response->json('durations'), $response->json('distances'), $fromCount, $toCount)
            : null;
        if ($rows !== null) {
            return new DrivingRouteMatrix($rows);
        }
        if ($response !== null) {
            $this->client->logUnexpected($response);
        }

        return DrivingRouteMatrix::filled($fromCount, $toCount, DrivingRoute::unavailable());
    }

    /** @return list<list<DrivingRoute>>|null `null`, když odpověď nemá přesně rozměry dotazu */
    private static function rows(mixed $durations, mixed $distances, int $fromCount, int $toCount): ?array
    {
        if (! self::hasShape($durations, $fromCount, $toCount) || ! self::hasShape($distances, $fromCount, $toCount)) {
            return null;
        }
        $rows = [];
        foreach ($durations as $row => $cells) {
            $routes = [];
            foreach ($cells as $column => $duration) {
                $distance = $distances[$row][$column];
                $route = $duration === null && $distance === null ? DrivingRoute::noRoute() : OsrmMeasure::route($duration, $distance);
                if ($route === null) {
                    return null;
                }
                $routes[] = $route;
            }
            $rows[] = $routes;
        }

        return $rows;
    }

    /** @phpstan-assert-if-true list<list<mixed>> $table */
    private static function hasShape(mixed $table, int $rows, int $columns): bool
    {
        return is_array($table) && array_is_list($table) && count($table) === $rows
            && array_all($table, fn (mixed $row): bool => is_array($row) && array_is_list($row) && count($row) === $columns);
    }
}
