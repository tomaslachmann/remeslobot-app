<?php

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\Osrm\OsrmRouting;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\RouteStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * Adaptér OSRM proti Http::fake s odpověďmi ve tvaru HTTP API v5 (dokumentace projektu OSRM).
 */

const OSRM = 'http://osrm:5000/route/v1/driving/*';

function osrmRoute(): DrivingRoute
{
    return app(OsrmRouting::class)->between(new GeoPoint(50.0875, 14.4213), new GeoPoint(49.1951, 16.6068));
}

it('vrátí dobu jízdy a vzdálenost zaokrouhlené na celé jednotky', function () {
    Http::fake([OSRM => Http::response(['code' => 'Ok', 'routes' => [['duration' => 7265.4, 'distance' => 205480.6]], 'waypoints' => []])]);

    $route = osrmRoute();

    expect([$route->status, $route->durationSeconds, $route->distanceMeters])->toBe([RouteStatus::Found, 7265, 205481]);
});

it('stejné místo je platná trasa s nulovou dobou', function () {
    Http::fake([OSRM => Http::response(['code' => 'Ok', 'routes' => [['duration' => 0, 'distance' => 0]]])]);

    $route = osrmRoute();

    expect([$route->status, $route->durationSeconds, $route->distanceMeters])->toBe([RouteStatus::Found, 0, 0]);
});

it('posílá polohu v pořadí délka, šířka a omezí hledání silnice poloměrem z konfigurace', function () {
    config(['routing.osrm.snap_radius_meters' => 1500]);
    Http::fake([OSRM => Http::response(['code' => 'Ok', 'routes' => [['duration' => 1, 'distance' => 1]]])]);

    osrmRoute();

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && urldecode($request->url()) === 'http://osrm:5000/route/v1/driving/14.421300,50.087500;16.606800,49.195100?overview=false&steps=false&radiuses=1500;1500');
});

it('bod daleko od silnice v mapě ČR je mimo pokrytí, trasa bez spojení no_route', function (string $code, RouteStatus $status) {
    Http::fake([OSRM => Http::response(['code' => $code, 'message' => 'x'], 400)]);

    $route = osrmRoute();

    expect([$route->status, $route->durationSeconds, $route->distanceMeters])->toBe([$status, null, null]);
})->with([
    'NoSegment' => ['NoSegment', RouteStatus::OutsideCoverage],
    'NoRoute' => ['NoRoute', RouteStatus::NoRoute],
]);

it('timeout je výsledek unavailable, ne výjimka', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    expect(osrmRoute()->status)->toBe(RouteStatus::Unavailable);
});

it('nečekaná odpověď je unavailable', function (array|string $body, int $status) {
    Http::fake([OSRM => Http::response($body, $status)]);

    expect(osrmRoute()->status)->toBe(RouteStatus::Unavailable);
})->with([
    'chyba serveru' => ['', 502],
    'jiný kód OSRM' => [['code' => 'TooBig'], 400],
    'tělo není JSON' => ['<html>', 200],
    'chybí trasa' => [['code' => 'Ok', 'routes' => []], 200],
    'doba není číslo' => [['code' => 'Ok', 'routes' => [['duration' => 'x', 'distance' => 1]]], 200],
    'záporná vzdálenost' => [['code' => 'Ok', 'routes' => [['duration' => 1, 'distance' => -1]]], 200],
]);

it('bez adresy služby je unavailable a nikam nevolá', function () {
    config(['routing.osrm.base_url' => '']);
    Http::fake();

    expect(osrmRoute()->status)->toBe(RouteStatus::Unavailable);
    Http::assertNothingSent();
});

it('do logu jde stav a kód, nikdy poloha', function () {
    Log::spy();
    Http::fake([OSRM => Http::response(['code' => 'InvalidUrl', 'message' => 'bad 14.4213'], 400)]);

    osrmRoute();

    Log::shouldHaveReceived('warning')->once()->with('OSRM vrátil nečekanou odpověď.', ['status' => 400, 'code' => 'InvalidUrl']);
});
