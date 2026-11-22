<?php

use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\DrivingRoute;
use App\Domain\Routing\DrivingRoutes;
use App\Domain\Routing\RouteStatus;

/*
 * Matice dojezdů přes falešný adaptér: pořadí dvojic, polohy mimo ČR a výpadek.
 */

function matrixHome(): GeoPoint
{
    return new GeoPoint(50.0875, 14.4213);
}

function matrixJob(): GeoPoint
{
    return new GeoPoint(49.1951, 16.6068);
}

function matrixCustomer(): GeoPoint
{
    return new GeoPoint(49.7384, 13.3736);
}

function matrixVienna(): GeoPoint
{
    return new GeoPoint(48.2082, 16.3738);
}

it('vrátí dojezd každé dvojice v pořadí, v jakém polohy přišly, jedním dotazem na službu', function () {
    $fake = app(FakeRouting::class);
    $fake->answer(matrixHome(), matrixCustomer(), DrivingRoute::found(3600, 93000));
    $fake->answer(matrixJob(), matrixCustomer(), DrivingRoute::found(10800, 300000));
    $fake->answer(matrixJob(), matrixHome(), DrivingRoute::found(7200, 205000));

    $matrix = app(DrivingRoutes::class)->matrix([matrixHome(), matrixJob()], [matrixCustomer(), matrixHome()]);

    expect($matrix->between(0, 0)->durationSeconds)->toBe(3600)
        ->and($matrix->between(1, 0)->durationSeconds)->toBe(10800)
        ->and($matrix->between(1, 1)->distanceMeters)->toBe(205000)
        ->and($matrix->between(0, 1)->status)->toBe(RouteStatus::NoRoute)
        ->and($fake->matrixQueries())->toHaveCount(1)
        ->and($fake->queries())->toBe([]);
});

it('poloha mimo ČR ke službě nejde a její dvojice jsou outside_coverage, ostatní se spočítají', function () {
    $fake = app(FakeRouting::class);
    $fake->answer(matrixJob(), matrixCustomer(), DrivingRoute::found(10800, 300000));

    $matrix = app(DrivingRoutes::class)->matrix([matrixVienna(), matrixJob()], [matrixCustomer(), matrixVienna()]);

    expect($matrix->between(0, 0)->status)->toBe(RouteStatus::OutsideCoverage)
        ->and($matrix->between(0, 1)->status)->toBe(RouteStatus::OutsideCoverage)
        ->and($matrix->between(1, 1)->status)->toBe(RouteStatus::OutsideCoverage)
        ->and($matrix->between(1, 0)->durationSeconds)->toBe(10800)
        ->and($fake->matrixQueries())->toEqual([[[matrixJob()], [matrixCustomer()]]]);
});

it('když je jedna strana celá mimo ČR nebo prázdná, služba se nevolá', function (array $from, array $to) {
    $fake = app(FakeRouting::class);

    $matrix = app(DrivingRoutes::class)->matrix($from, $to);

    expect($fake->matrixQueries())->toBe([]);
    foreach (array_keys($from) as $row) {
        foreach (array_keys($to) as $column) {
            expect($matrix->between($row, $column)->status)->toBe(RouteStatus::OutsideCoverage);
        }
    }
})->with([
    'výchozí polohy mimo ČR' => [[matrixVienna()], [matrixCustomer(), matrixHome()]],
    'cílové polohy mimo ČR' => [[matrixHome(), matrixJob()], [matrixVienna()]],
    'žádná výchozí poloha' => [[], [matrixCustomer()]],
    'žádná cílová poloha' => [[matrixHome()], []],
]);

it('výpadek služby je unavailable u každé dvojice, ne výjimka', function () {
    app(FakeRouting::class)->unavailable();

    $matrix = app(DrivingRoutes::class)->matrix([matrixHome()], [matrixCustomer(), matrixJob()]);

    expect([$matrix->between(0, 0)->status, $matrix->between(0, 1)->status])->toBe([RouteStatus::Unavailable, RouteStatus::Unavailable])
        ->and($matrix->between(0, 0)->durationSeconds)->toBeNull();
});

it('dvojice mimo rozměr matice je chyba volajícího', function () {
    $matrix = app(DrivingRoutes::class)->matrix([matrixHome()], [matrixCustomer()]);

    expect(fn () => $matrix->between(1, 0))->toThrow(OutOfBoundsException::class);
});
