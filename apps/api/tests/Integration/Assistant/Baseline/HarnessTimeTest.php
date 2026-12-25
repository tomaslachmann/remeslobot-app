<?php

use Tests\Support\Assistant\Baseline\TurnCost;

it('do režie tahu počítá jen čas mimo volání modelu', function (array $intervals, float $expected) {
    expect(TurnCost::harnessMs(100.0, $intervals))->toBe($expected);
})->with([
    'bez modelu' => [[], 100.0],
    'mezera mezi voláními' => [[[10.0, 20], [40.0, 15]], 65.0],
    'překryv v opačném pořadí' => [[[40.0, 50], [10.0, 60]], 20.0],
    'vnořené a navazující volání' => [[[0.0, 60], [20.0, 10], [60.0, 40]], 0.0],
    'zaokrouhlení za konec tahu' => [[[0.0, 99], [99.5, 1]], 0.5],
]);
