<?php

use Illuminate\Filesystem\Filesystem;
use Tests\Support\BoundedProcess;

/*
 * Přehled chyb jobu (`tests/ci/failures.php`): čte ho tiket nočního běhu a revert červeného main.
 */

beforeEach(function () {
    $this->directory = sys_get_temp_dir().'/failures-'.bin2hex(random_bytes(6));
    mkdir($this->directory);
});

afterEach(fn () => (new Filesystem)->deleteDirectory($this->directory));

/** @return array{failures: list<array{test: string, file: string, message: string}>, unfinished: list<string>} */
function failuresOf(string $directory): array
{
    $process = new BoundedProcess([PHP_BINARY, dirname(__DIR__, 2).'/ci/failures.php', $directory]);

    return json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('prázdný výsledek zabitého procesu je nedoběhlý a spadlé testy ostatních se neztratí', function () {
    $junit = fn (string $test) => "<?xml version=\"1.0\"?><testsuites><testsuite name=\"s\"><testcase name=\"{$test}\" file=\"tests/{$test}.php\"><failure>zpráva</failure></testcase></testsuite></testsuites>";
    file_put_contents("{$this->directory}/integration-1.xml", $junit('A'));
    file_put_contents("{$this->directory}/integration-2.xml", '');
    file_put_contents("{$this->directory}/integration-3.xml", $junit('B'));

    expect(failuresOf($this->directory))->toBe([
        'failures' => [
            ['test' => 'A', 'file' => 'tests/A.php', 'message' => 'zpráva'],
            ['test' => 'B', 'file' => 'tests/B.php', 'message' => 'zpráva'],
        ],
        'unfinished' => ['integration-2'],
    ]);
});

it('bez výsledků je přehled prázdný', function () {
    expect(failuresOf($this->directory))->toBe(['failures' => [], 'unfinished' => []]);
});
