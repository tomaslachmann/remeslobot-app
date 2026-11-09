<?php

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\Drivers\RoutingEngine;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRoutes;
use App\Domain\Routing\RouteStatus;

/*
 * Trasy přes falešný adaptér: kontrola, že bod leží v ČR, a výsledky, které adaptér vrátí.
 */

function prague(): GeoPoint
{
    return new GeoPoint(50.0875, 14.4213);
}

function brno(): GeoPoint
{
    return new GeoPoint(49.1951, 16.6068);
}

it('vrátí trasu mezi dvěma body v ČR', function () {
    app(FakeRouting::class)->answer(prague(), brno(), DrivingRoute::found(7200, 205000));

    $route = app(DrivingRoutes::class)->between(prague(), brno());

    expect([$route->status, $route->durationSeconds, $route->distanceMeters])->toBe([RouteStatus::Found, 7200, 205000]);
});

it('směr trasy se bere doslova: opačná dvojice bodů má vlastní odpověď', function () {
    app(FakeRouting::class)->answer(prague(), brno(), DrivingRoute::found(7200, 205000));

    expect(app(DrivingRoutes::class)->between(brno(), prague())->status)->toBe(RouteStatus::NoRoute);
});

it('bod mimo ČR je výsledek outside_coverage a ke službě nejde', function (GeoPoint $outside) {
    $fake = app(FakeRouting::class);
    $routes = app(DrivingRoutes::class);

    $fromOutside = $routes->between($outside, brno());
    $toOutside = $routes->between(prague(), $outside);

    expect([$fromOutside->status, $fromOutside->durationSeconds, $fromOutside->distanceMeters])->toBe([RouteStatus::OutsideCoverage, null, null])
        ->and($toOutside->status)->toBe(RouteStatus::OutsideCoverage)
        ->and($fake->queries())->toBe([]);
})->with([
    'Vídeň' => [new GeoPoint(48.2082, 16.3738)],
    'Berlín' => [new GeoPoint(52.5200, 13.4050)],
    'Mnichov' => [new GeoPoint(48.1351, 11.5820)],
    'Krakov' => [new GeoPoint(50.0647, 19.9450)],
    'prohozené pořadí šířka, délka' => [new GeoPoint(14.4213, 50.0875)],
    'NAN' => [new GeoPoint(NAN, 14.4213)],
    'INF' => [new GeoPoint(50.0875, INF)],
]);

it('okraj obálky ČR ještě ke službě jde', function (GeoPoint $edge) {
    $fake = app(FakeRouting::class);

    app(DrivingRoutes::class)->between($edge, brno());

    expect($fake->queries())->toHaveCount(1);
})->with([
    'jih a západ' => [new GeoPoint(48.50, 12.00)],
    'sever a východ' => [new GeoPoint(51.10, 19.00)],
]);

it('výpadek služby je výsledek unavailable, ne výjimka', function () {
    app(FakeRouting::class)->unavailable();

    $route = app(DrivingRoutes::class)->between(prague(), brno());

    expect([$route->status, $route->durationSeconds, $route->distanceMeters])->toBe([RouteStatus::Unavailable, null, null]);
});

it('ovladač se vybírá jménem v konfiguraci', function (string $driver) {
    config(['routing.driver' => $driver]);
    app()->forgetInstance(RoutingEngine::class);

    expect(app(RoutingEngine::class)->name())->toBe($driver);
})->with(['osrm', 'fake']);
