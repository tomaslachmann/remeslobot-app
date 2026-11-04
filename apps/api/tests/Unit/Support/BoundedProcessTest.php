<?php

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Tests\Support\BoundedProcess;

/*
 * Sdílená horní mez podprocesů testů (#407): konečná, a když ji proces překročí, test spadne
 * se zprávou, která ukáže příkaz i celý výstup procesu (standardní i chybový, jako po #392).
 */
it('podproces testu má konečnou sdílenou mez', function () {
    expect((new BoundedProcess([PHP_BINARY, '-v']))->getTimeout())->toBe((float) BoundedProcess::TIMEOUT);
});

it('proces, který překročí mez, shodí test se zprávou a celým výstupem procesu', function () {
    $process = new BoundedProcess([PHP_BINARY, '-r', 'fwrite(STDERR, "chyba procesu"); echo "výstup procesu"; sleep(60);']);
    $process->start();
    // Mez se zkrátí až po výstupu, ať test nezávisí na tom, jak rychle proces pod zátěží nastartuje.
    $process->waitUntil(fn () => str_contains($process->getOutput(), 'výstup procesu')
        && str_contains($process->getErrorOutput(), 'chyba procesu'));
    $process->setTimeout(0.001);

    expect(fn () => $process->wait())->toThrow(function (RuntimeException $e) use ($process) {
        expect($e->getMessage())->toStartWith('Proces nedoběhl do 0.001 s: '.$process->getCommandLine())
            ->toEndWith("Výstup procesu:\nvýstup procesuchyba procesu")
            ->and($e->getPrevious())->toBeInstanceOf(ProcessTimedOutException::class);
    })->and($process->isRunning())->toBeFalse();
});

it('příkazovou řádku shellu odmítne, místo aby tiše zahodila vstup a mez', function () {
    expect(fn () => BoundedProcess::fromShellCommandline('echo 1', input: 'vstup', timeout: 5))
        ->toThrow(LogicException::class, 'Podproces testu se zadává polem argumentů');
});
