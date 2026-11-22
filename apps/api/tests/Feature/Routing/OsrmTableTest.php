<?php

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\Osrm\OsrmRouting;
use App\Domain\Routing\DrivingRouteMatrix;
use App\Domain\Routing\RouteStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * Matice adaptéru OSRM proti Http::fake s odpověďmi služby `table` ve tvaru HTTP API v5
 * (dokumentace projektu OSRM): `durations` a `distances` jsou pole řádků, dvojice bez spojení `null`.
 */

const OSRM_TABLE = 'http://osrm:5000/table/v1/driving/*';
const OSRM_PROBE = 'http://osrm:5000/route/v1/driving/*';

/** Dvě výchozí polohy (Praha, Brno) a dvě cílové (Plzeň, Lipno). */
function osrmMatrix(): DrivingRouteMatrix
{
    return app(OsrmRouting::class)->matrix(
        [new GeoPoint(50.0875, 14.4213), new GeoPoint(49.1951, 16.6068)],
        [new GeoPoint(49.7384, 13.3736), new GeoPoint(48.6390, 14.2210)],
    );
}

/** @return list<RouteStatus> stavy po řádcích */
function osrmMatrixStatuses(DrivingRouteMatrix $matrix): array
{
    return [$matrix->between(0, 0)->status, $matrix->between(0, 1)->status, $matrix->between(1, 0)->status, $matrix->between(1, 1)->status];
}

/**
 * OSRM, kde bod se souřadnicí `$unreachable` nemá silnici v dosahu: `route` i `table` s ním vrátí
 * `NoSegment`. Tabulka bez něj vrátí `$recomputed`.
 */
function osrmWithUnreachable(string $unreachable, mixed $recomputed): void
{
    Http::fake(function (Request $request) use ($unreachable, $recomputed) {
        $url = urldecode($request->url());
        if (str_contains($url, $unreachable)) {
            return Http::response(['code' => 'NoSegment', 'message' => 'x'], 400);
        }

        return str_contains($url, '/route/v1/')
            ? Http::response(['code' => 'Ok', 'routes' => [['duration' => 0, 'distance' => 0]]])
            : $recomputed;
    });
}

it('vrátí dobu jízdy a vzdálenost každé dvojice zaokrouhlené na celé jednotky', function () {
    Http::fake([OSRM_TABLE => Http::response([
        'code' => 'Ok',
        'durations' => [[3600.4, 9000], [10800.6, 0]],
        'distances' => [[93000.5, 180000], [300000, 0]],
    ])]);

    $matrix = osrmMatrix();

    expect([$matrix->between(0, 0)->durationSeconds, $matrix->between(0, 0)->distanceMeters])->toBe([3600, 93001])
        ->and([$matrix->between(0, 1)->durationSeconds, $matrix->between(1, 0)->durationSeconds])->toBe([9000, 10801])
        ->and([$matrix->between(1, 1)->status, $matrix->between(1, 1)->durationSeconds])->toBe([RouteStatus::Found, 0]);
});

it('posílá výchozí polohy před cílovými, jejich indexy a poloměr pro každý bod', function () {
    config(['routing.osrm.snap_radius_meters' => 1500]);
    Http::fake([OSRM_TABLE => Http::response(['code' => 'Ok', 'durations' => [[1, 1], [1, 1]], 'distances' => [[1, 1], [1, 1]]])]);

    osrmMatrix();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && urldecode($request->url()) === 'http://osrm:5000/table/v1/driving/14.421300,50.087500;16.606800,49.195100;13.373600,49.738400;14.221000,48.639000'
            .'?sources=0;1&destinations=2;3&annotations=duration,distance&radiuses=1500;1500;1500;1500');
});

it('dvojice bez spojení je no_route a ostatní dvojice zůstanou', function () {
    Http::fake([OSRM_TABLE => Http::response([
        'code' => 'Ok',
        'durations' => [[3600, null], [10800, 7200]],
        'distances' => [[93000, null], [300000, 150000]],
    ])]);

    $matrix = osrmMatrix();

    expect(osrmMatrixStatuses($matrix))->toBe([RouteStatus::Found, RouteStatus::NoRoute, RouteStatus::Found, RouteStatus::Found])
        ->and($matrix->between(0, 1)->durationSeconds)->toBeNull();
});

it('bod bez silnice v dosahu je mimo pokrytí a zbytek se spočítá znovu bez něj', function () {
    // Lipno (druhá cílová poloha) nemá silnici v dosahu.
    osrmWithUnreachable('14.221000,48.639000', Http::response(['code' => 'Ok', 'durations' => [[3600], [10800]], 'distances' => [[93000], [300000]]]));

    $matrix = osrmMatrix();

    expect(osrmMatrixStatuses($matrix))->toBe([RouteStatus::Found, RouteStatus::OutsideCoverage, RouteStatus::Found, RouteStatus::OutsideCoverage])
        ->and([$matrix->between(0, 0)->durationSeconds, $matrix->between(1, 0)->durationSeconds])->toBe([3600, 10800]);
    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), '/table/v1/driving/14.421300,50.087500;16.606800,49.195100;13.373600,49.738400?sources=0;1&destinations=2&'));
    // Tabulka, ověření čtyř bodů a tabulka bez Lipna.
    Http::assertSentCount(6);
});

it('poloha, která je mezi výchozími i cílovými, se ověří jednou', function () {
    osrmWithUnreachable('14.221000,48.639000', Http::response(['code' => 'Ok', 'durations' => [[0], [7200]], 'distances' => [[0], [205000]]]));
    $prague = new GeoPoint(50.0875, 14.4213);

    $matrix = app(OsrmRouting::class)->matrix([$prague, new GeoPoint(49.1951, 16.6068)], [$prague, new GeoPoint(48.6390, 14.2210)]);

    expect(osrmMatrixStatuses($matrix))->toBe([RouteStatus::Found, RouteStatus::OutsideCoverage, RouteStatus::Found, RouteStatus::OutsideCoverage]);
    // Tabulka, ověření tří různých poloh a tabulka bez Lipna.
    Http::assertSentCount(5);
});

it('přepočet bez bodu mimo pokrytí, který nevyjde, je unavailable u zbylých dvojic a znovu se nezkouší', function (mixed $recomputed) {
    osrmWithUnreachable('14.221000,48.639000', $recomputed);

    expect(osrmMatrixStatuses(osrmMatrix()))->toBe([RouteStatus::Unavailable, RouteStatus::OutsideCoverage, RouteStatus::Unavailable, RouteStatus::OutsideCoverage]);
    Http::assertSentCount(6);
})->with([
    'druhý NoSegment' => [fn () => Http::response(['code' => 'NoSegment', 'message' => 'x'], 400)],
    'výpadek' => [fn () => Http::response('', 502)],
]);

it('ověřování bodů skončí u prvního výpadku', function () {
    Http::fake([
        OSRM_TABLE => Http::response(['code' => 'NoSegment', 'message' => 'x'], 400),
        OSRM_PROBE => Http::response(['code' => 'InternalError'], 500),
    ]);

    expect(osrmMatrixStatuses(osrmMatrix()))->toBe(array_fill(0, 4, RouteStatus::Unavailable));
    // Tabulka a jediné ověření; další body se už neptají.
    Http::assertSentCount(2);
});

it('když ověření bodů po NoSegment selže nebo nic nevysvětlí, dojezdy neznáme', function (array $probe, int $status) {
    Http::fake([
        OSRM_TABLE => Http::response(['code' => 'NoSegment', 'message' => 'x'], 400),
        OSRM_PROBE => Http::response($probe, $status),
    ]);

    expect(osrmMatrixStatuses(osrmMatrix()))->toBe(array_fill(0, 4, RouteStatus::Unavailable));
})->with([
    'ověření spadlo' => [['code' => 'InternalError'], 500],
    'všechny body silnici mají' => [['code' => 'Ok', 'routes' => [['duration' => 0, 'distance' => 0]]], 200],
]);

it('timeout je unavailable u každé dvojice, ne výjimka', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    expect(osrmMatrixStatuses(osrmMatrix()))->toBe(array_fill(0, 4, RouteStatus::Unavailable));
});

it('nečekaná odpověď je unavailable u každé dvojice', function (array|string $body, int $status) {
    Http::fake([OSRM_TABLE => Http::response($body, $status)]);

    expect(osrmMatrixStatuses(osrmMatrix()))->toBe(array_fill(0, 4, RouteStatus::Unavailable));
})->with([
    'chyba serveru' => ['', 502],
    'víc bodů, než OSRM bere' => [['code' => 'TooBig'], 400],
    'tělo není JSON' => ['<html>', 200],
    'chybí vzdálenosti' => [['code' => 'Ok', 'durations' => [[1, 1], [1, 1]]], 200],
    'chybí řádek' => [['code' => 'Ok', 'durations' => [[1, 1]], 'distances' => [[1, 1]]], 200],
    'kratší řádek' => [['code' => 'Ok', 'durations' => [[1, 1], [1]], 'distances' => [[1, 1], [1]]], 200],
    'řádek navíc' => [['code' => 'Ok', 'durations' => [[1, 1], [1, 1], [1, 1]], 'distances' => [[1, 1], [1, 1], [1, 1]]], 200],
    'sloupec navíc' => [['code' => 'Ok', 'durations' => [[1, 1, 1], [1, 1, 1]], 'distances' => [[1, 1, 1], [1, 1, 1]]], 200],
    'řádky nejsou seznam' => [['code' => 'Ok', 'durations' => ['a' => [1, 1], 'b' => [1, 1]], 'distances' => [[1, 1], [1, 1]]], 200],
    'doba bez vzdálenosti' => [['code' => 'Ok', 'durations' => [[1, 1], [1, 1]], 'distances' => [[1, null], [1, 1]]], 200],
    'záporná doba' => [['code' => 'Ok', 'durations' => [[1, -1], [1, 1]], 'distances' => [[1, 1], [1, 1]]], 200],
]);

it('do logu jde stav a kód, nikdy poloha', function () {
    Log::spy();
    Http::fake([OSRM_TABLE => Http::response(['code' => 'InvalidQuery', 'message' => 'bad 14.4213'], 400)]);

    osrmMatrix();

    Log::shouldHaveReceived('warning')->once()->with('OSRM vrátil nečekanou odpověď.', ['status' => 400, 'code' => 'InvalidQuery']);
});
