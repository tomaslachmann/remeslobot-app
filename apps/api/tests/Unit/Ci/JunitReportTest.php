<?php

use Tests\Support\Ci\JunitReport;

/*
 * Výsledky JUnit: počet testů pro kontrolu úplnosti a spadlé aserce pro komentář k revertu (#834).
 */

function junitFile(string $cases): string
{
    $path = tempnam(sys_get_temp_dir(), 'junit');
    file_put_contents($path, '<?xml version="1.0"?><testsuites><testsuite name="s" tests="1"><testsuite name="in">'.$cases.'</testsuite></testsuite></testsuites>');

    return $path;
}

it('sečte testy ze všech souborů včetně přeskočených', function () {
    $paths = [junitFile('<testcase name="a"/><testcase name="b"><skipped/></testcase>'), junitFile('<testcase name="c"/>')];

    expect(JunitReport::read($paths)->count())->toBe(3);
    array_map(unlink(...), $paths);
});

it('vrátí spadlé testy s očekávanou a skutečnou hodnotou, chyby i selhání', function () {
    $path = junitFile('<testcase name="ok"/><testcase name="spadl" file="tests/A.php"><failure type="x">Failed asserting that 1 is identical to 2.</failure></testcase><testcase name="vyjimka" file="tests/B.php"><error type="y">Boom</error></testcase>');

    expect(JunitReport::read([$path])->failures())->toBe([
        ['test' => 'spadl', 'file' => 'tests/A.php', 'message' => 'Failed asserting that 1 is identical to 2.'],
        ['test' => 'vyjimka', 'file' => 'tests/B.php', 'message' => 'Boom'],
    ]);
    unlink($path);
});

it('poškozený soubor nahlásí místo tichého nuly', function () {
    $path = tempnam(sys_get_temp_dir(), 'junit');
    file_put_contents($path, 'not xml');

    expect(fn () => JunitReport::read([$path]))->toThrow(RuntimeException::class, 'nejde přečíst');
    unlink($path);
});
