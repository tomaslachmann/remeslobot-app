<?php

use Tests\Support\AppProcess;
use Tests\Support\BoundedProcess;

/*
 * Selhané čekání zastaví procesy, na které se čekalo (#417): výjimka drží odkaz na pole procesů,
 * takže by je nezastavil ani destruktor a běžely by do dalších testů.
 */

/** Proces, který jen čeká a sám neskončí. */
function sleepingProcess(): BoundedProcess
{
    $process = new BoundedProcess([PHP_BINARY, '-r', 'sleep(60);']);
    $process->start();

    return $process;
}

/** Proces, který SIGTERM ignoruje (jako worker zaseknutý v jobu); vrátí ho, až ignoruje. */
function termIgnoringProcess(): BoundedProcess
{
    $process = new BoundedProcess([PHP_BINARY, '-r', 'pcntl_signal(SIGTERM, SIG_IGN); echo "ignoruje"; sleep(60);']);
    $process->start();
    $process->waitUntil(fn () => str_contains($process->getOutput(), 'ignoruje'));

    return $process;
}

it('po vypršení zastaví všechny procesy, na které čekal', function () {
    $processes = [sleepingProcess(), sleepingProcess()];

    expect(fn () => AppProcess::waitUntil(fn () => false, $processes, 'Podmínka nesplněna', 1))
        ->toThrow(RuntimeException::class, 'Podmínka nesplněna do 1 s.')
        ->and(array_map(fn ($process) => $process->isRunning(), $processes))->toBe([false, false]);
});

it('když jeden proces skončí dřív, zastaví ostatní', function () {
    $finished = new BoundedProcess([PHP_BINARY, '-r', 'echo "hotovo";']);
    $finished->run();
    $sleeping = sleepingProcess();

    expect(fn () => AppProcess::waitUntil(fn () => false, [$sleeping, $finished], 'Podmínka nesplněna'))
        ->toThrow(RuntimeException::class, 'Podmínka nesplněna: proces skončil. hotovo')
        ->and($sleeping->isRunning())->toBeFalse();
});

it('když podmínka sama vyhodí výjimku, zastaví procesy a výjimku nechá projít', function () {
    $sleeping = sleepingProcess();

    expect(fn () => AppProcess::waitUntil(fn () => throw new LogicException('Podmínka spadla'), [$sleeping], 'Podmínka nesplněna'))
        ->toThrow(LogicException::class, 'Podmínka spadla')
        ->and($sleeping->isRunning())->toBeFalse();
});

it('proces, který SIGTERM ignoruje, po lhůtě ukončí SIGKILL; lhůta platí pro všechny najednou', function () {
    $processes = [termIgnoringProcess(), termIgnoringProcess(), termIgnoringProcess()];

    $started = microtime(true);
    AppProcess::stop($processes, 1);
    $took = microtime(true) - $started;

    // Bez SIGKILL by zastavení čekalo, až procesy po 60 s skončí samy; s lhůtou postupně na každý
    // proces by trvalo aspoň 3 s.
    expect(array_map(fn ($process) => $process->isRunning(), $processes))->toBe([false, false, false])
        ->and($took)->toBeGreaterThanOrEqual(1.0)->toBeLessThan(2.5);
});
