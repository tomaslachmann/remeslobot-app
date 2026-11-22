<?php

namespace App\Domain\Routing\Drivers\Fake;

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\RoutingEngine;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRouteMatrix;

/**
 * Trasy bez sítě pro testy. Odpověď se nastaví předem na přesnou dvojici bodů; jiná dvojice
 * trasu nemá. Výpadek nastaví {@see unavailable()}. Matice se skládá ze stejných odpovědí.
 */
final class FakeRouting implements RoutingEngine
{
    /** @var array<string, DrivingRoute> */
    private array $answers = [];

    private bool $down = false;

    /** @var list<array{GeoPoint, GeoPoint}> */
    private array $queries = [];

    /** @var list<array{list<GeoPoint>, list<GeoPoint>}> */
    private array $matrixQueries = [];

    public function name(): string
    {
        return 'fake';
    }

    public function between(GeoPoint $from, GeoPoint $to): DrivingRoute
    {
        $this->queries[] = [$from, $to];

        return $this->route($from, $to);
    }

    public function matrix(array $from, array $to): DrivingRouteMatrix
    {
        $this->matrixQueries[] = [$from, $to];

        return new DrivingRouteMatrix(array_map(
            fn (GeoPoint $start) => array_map(fn (GeoPoint $end) => $this->route($start, $end), $to),
            $from,
        ));
    }

    /** Mezi přesně těmito body v tomto směru služba vrátí tuto odpověď. */
    public function answer(GeoPoint $from, GeoPoint $to, DrivingRoute $route): void
    {
        $this->answers[self::key($from, $to)] = $route;
    }

    /** Služba neodpovídá (výpadek, timeout). */
    public function unavailable(bool $down = true): void
    {
        $this->down = $down;
    }

    /** @return list<array{GeoPoint, GeoPoint}> dotazy v pořadí, jak přišly */
    public function queries(): array
    {
        return $this->queries;
    }

    /** @return list<array{list<GeoPoint>, list<GeoPoint>}> dotazy na matici v pořadí, jak přišly */
    public function matrixQueries(): array
    {
        return $this->matrixQueries;
    }

    private function route(GeoPoint $from, GeoPoint $to): DrivingRoute
    {
        return $this->down
            ? DrivingRoute::unavailable()
            : ($this->answers[self::key($from, $to)] ?? DrivingRoute::noRoute());
    }

    private static function key(GeoPoint $from, GeoPoint $to): string
    {
        return "{$from->latitude},{$from->longitude}>{$to->latitude},{$to->longitude}";
    }
}
