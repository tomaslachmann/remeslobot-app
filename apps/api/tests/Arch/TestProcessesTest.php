<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Podproces testu vzniká jen přes BoundedProcess (#407). Přímo vytvořený Symfony `Process`
 * (i `PhpProcess`, vlastní podtřída nebo `fromShellCommandline`) by tiše dostal výchozí mez
 * 60 s a její překročení by test shodilo bez výstupu procesu.
 */
const PROCESS_CREATION = '~\bnew\s+\\\\?(?:[\w\\\\]*\\\\)?(?:Php)?Process\b|\bextends\s+\\\\?(?:[\w\\\\]*\\\\)?(?:Php)?Process\b|\b(?:Php)?Process::fromShellCommandline\b~';

/** BoundedProcess sám a tenhle test (vzory v datech). */
const PROCESS_CREATION_ALLOWED = ['tests/Support/BoundedProcess.php', 'tests/Arch/TestProcessesTest.php'];

test('podproces testu vzniká jen přes BoundedProcess', function () {
    $files = PhpFiles::under('tests');
    $violations = [];

    foreach ($files as $path => $code) {
        if (! in_array($path, PROCESS_CREATION_ALLOWED, true)
            && preg_match_all(PROCESS_CREATION, PhpFiles::withoutComments($code), $found) > 0) {
            $violations[$path] = $found[0];
        }
    }

    expect($files)->toHaveKey('tests/Support/AppProcess.php')
        ->and($violations)->toBe([]);
});

test('kontrola podprocesů pozná každý způsob, jak Symfony Process vytvořit', function (string $code) {
    expect($code)->toMatch(PROCESS_CREATION);
})->with([
    'new Process([…])',
    'new \Symfony\Component\Process\Process([…])',
    'new PhpProcess(\'<?php echo 1;\')',
    'new Symfony\Component\Process\PhpProcess($code)',
    'final class Worker extends Process',
    'Process::fromShellCommandline(\'ls\')',
]);

test('kontrola podprocesů nechá projít BoundedProcess', function () {
    expect('new BoundedProcess([…]); new \Tests\Support\BoundedProcess([…]); BoundedProcess::fromShellCommandline(\'ls\')')
        ->not->toMatch(PROCESS_CREATION);
});
