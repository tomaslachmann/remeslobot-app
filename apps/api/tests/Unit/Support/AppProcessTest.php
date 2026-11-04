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

it('SIGTERM dostanou všechny procesy naráz, takže ten, který na něj skončí sám, SIGKILL nedostane', function () {
    $ignoring = termIgnoringProcess();
    // Jako worker, který na SIGTERM dokončí rozpracovaný job (50 ms) a skončí sám. Čeká krátkými
    // úseky: SIGTERM těsně před začátkem dlouhého `sleep()` by obsluha zpracovala až po něm.
    $graceful = new BoundedProcess([PHP_BINARY, '-r', 'pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { usleep(50_000); echo " ukoncen"; exit(0); }); echo "ceka"; while (true) { usleep(10_000); }']);
    $graceful->start();
    $graceful->waitUntil(fn () => str_contains($graceful->getOutput(), 'ceka'));

    AppProcess::stop([$ignoring, $graceful], 1);

    // Kdyby SIGTERM dostal až po lhůtě prvního procesu, zbyla by mu z ní 1 ms a pak SIGKILL.
    // U `$ignoring` jen `isRunning()`: Symfony `stop()` volá `close()` hned po SIGKILL, takže signál
    // neuvede (`hasBeenSignaled()` false, exit −1). Že vyčerpá lhůtu, hlídá časová mez v testu výš.
    expect($ignoring->isRunning())->toBeFalse()
        ->and([$graceful->getOutput(), $graceful->getExitCode(), $graceful->hasBeenSignaled()])->toBe(['ceka ukoncen', 0, false]);
});
