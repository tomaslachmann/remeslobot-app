<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Podproces testu vzniká jen přes BoundedProcess (#407). Přímo vytvořený Symfony `Process`
 * (i `PhpProcess`, `PhpSubprocess`, vlastní podtřída nebo `fromShellCommandline`) nebo fasáda
 * `Process` z Laravelu by tiše dostaly výchozí mez 60 s a její překročení by test shodilo bez
 * výstupu procesu. Jiné třídy ze `Symfony\Component\Process\…` (výjimky, `ExecutableFinder`)
 * jsou v pořádku. Alias (`use … as`) ani dynamické `new $class` regex nepokryje; to už je
 * úmyslné obcházení (review #412).
 */
const PROCESS_CREATION = '~'
    .'\bnew\s+\\\\?(?:[\w\\\\]*\\\\)?(?:Php)?(?:Subp|P)rocess\b(?!\\\\)'
    .'|\bextends\s+\\\\?(?:[\w\\\\]*\\\\)?(?:Php)?(?:Subp|P)rocess\b(?!\\\\)'
    .'|\b(?:Php)?(?:Subp|P)rocess::fromShellCommandline\b'
    .'|\bIlluminate\\\\(?:Support\\\\Facades\\\\Process|Process\\\\Factory)\b'
    .'~';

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

test('kontrola podprocesů pozná každý způsob, jak podproces vytvořit', function (string $code) {
    expect($code)->toMatch(PROCESS_CREATION);
})->with([
    'new Process([…])',
    'new \Symfony\Component\Process\Process([…])',
    'new PhpProcess(\'<?php echo 1;\')',
    'new Symfony\Component\Process\PhpProcess($code)',
    'final class Worker extends Process',
    'new PhpSubprocess([\'-v\'])',
    'new \Symfony\Component\Process\PhpSubprocess([\'-v\'])',
    'Process::fromShellCommandline(\'ls\')',
    'use Illuminate\Support\Facades\Process;',
    'app(\Illuminate\Process\Factory::class)->run([\'ls\'])',
]);

test('kontrola podprocesů nechá projít BoundedProcess a jiné třídy Symfony Process', function (string $code) {
    expect($code)->not->toMatch(PROCESS_CREATION);
})->with([
    'new BoundedProcess([…])',
    'new \Tests\Support\BoundedProcess([…])',
    'BoundedProcess::fromShellCommandline(\'ls\')',
    'throw new \Symfony\Component\Process\Exception\ProcessFailedException($process)',
    'new \Symfony\Component\Process\ExecutableFinder()',
    'use Symfony\Component\Process\Process;',
]);
