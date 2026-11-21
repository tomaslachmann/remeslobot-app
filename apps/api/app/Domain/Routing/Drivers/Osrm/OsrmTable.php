<?php

namespace App\Domain\Routing\Drivers\Osrm;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRouteMatrix;
use App\Domain\Routing\RouteStatus;
use Closure;
use Illuminate\Http\Client\Response;

/**
 * Matice dojezdů službou OSRM `table`: `GET /table/v1/driving/{body}` se `sources`, `destinations`
 * a `annotations=duration,distance`. Dvojice bez spojení má v odpovědi `null` a je
 * {@see DrivingRoute::noRoute()}.
 *
 * Bod bez silnice v dosahu shodí celý dotaz kódem `NoSegment` a odpověď neříká strojově, který
 * to byl. Proto se pak každý bod ověří zvlášť a matice se spočítá znovu jen z těch, které silnici
 * mají; ostatní dvojice jsou mimo pokrytí. OSRM bere v jednom dotazu nejvýš 100 bodů
 * (`max-table-size`); víc skončí jako výpadek.
 */
final readonly class OsrmTable
{
    public function __construct(private OsrmClient $client) {}

    /**
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     * @param  Closure(GeoPoint): RouteStatus  $probe  stav bodu samotného: `Found`, když má silnici v dosahu
     */
    public function matrix(array $from, array $to, Closure $probe): DrivingRouteMatrix
    {
        $response = $this->send($from, $to);
        if ($response !== null && $response->json('code') === 'NoSegment') {
            return $this->withoutUnreachable($from, $to, $probe);
        }

        return $this->read($response, count($from), count($to));
    }

    /**
     * @param  list<GeoPoint>  $from
     * @param  list<GeoPoint>  $to
     * @param  Closure(GeoPoint): RouteStatus  $probe
     */
    private function withoutUnreachable(array $from, array $to, Closure $probe): DrivingRouteMatrix
    {
        $fromStatuses = array_map($probe, $from);
        $toStatuses = array_map($probe, $to);
        $statuses = [...$fromStatuses, ...$toStatuses];
        // Výpadek při ověřování, nebo `NoSegment`, který žádný bod nevysvětlí: dojezdy neznáme.
        if (in_array(RouteStatus::Unavailable, $statuses, true) || ! in_array(RouteStatus::OutsideCoverage, $statuses, true)) {
            return DrivingRouteMatrix::filled(count($from), count($to), DrivingRoute::unavailable());
        }
        $reachable = fn (RouteStatus $status): bool => $status !== RouteStatus::OutsideCoverage;

        return DrivingRouteMatrix::amongCovered(
            $from,
            $to,
            array_map($reachable, $fromStatuses),
            array_map($reachable, $toStatuses),
            fn (array $keptFrom, array $keptTo) => $this->read($this->send($keptFrom, $keptTo), count($keptFrom), count($keptTo)),
        );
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
        $rows = $response !== null && $response->json('code') === 'Ok' ? self::rows($response, $fromCount, $toCount) : null;
        if ($rows !== null) {
            return new DrivingRouteMatrix($rows);
        }
        if ($response !== null) {
            $this->client->logUnexpected($response);
        }

        return DrivingRouteMatrix::filled($fromCount, $toCount, DrivingRoute::unavailable());
    }

    /** @return list<list<DrivingRoute>>|null `null`, když odpověď nemá tvar matice dotazu */
    private static function rows(Response $response, int $fromCount, int $toCount): ?array
    {
        $rows = [];
        for ($row = 0; $row < $fromCount; $row++) {
            $routes = [];
            for ($column = 0; $column < $toCount; $column++) {
                $route = self::cell($response->json("durations.{$row}.{$column}", false), $response->json("distances.{$row}.{$column}", false));
                if ($route === null) {
                    return null;
                }
                $routes[] = $route;
            }
            $rows[] = $routes;
        }

        return $rows;
    }

    /** Chybějící buňka je `false`, buňka bez spojení `null`. */
    private static function cell(mixed $duration, mixed $distance): ?DrivingRoute
    {
        if ($duration === null && $distance === null) {
            return DrivingRoute::noRoute();
        }

        return OsrmClient::isLength($duration) && OsrmClient::isLength($distance)
            ? DrivingRoute::found((int) round($duration), (int) round($distance))
            : null;
    }
}
