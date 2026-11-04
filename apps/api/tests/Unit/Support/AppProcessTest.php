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
