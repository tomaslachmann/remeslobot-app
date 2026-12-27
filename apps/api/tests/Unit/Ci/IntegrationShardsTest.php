<?php

use Illuminate\Filesystem\Filesystem;
use Tests\Support\Ci\IntegrationShards;

/*
 * Návratový kód běhu Integration po částech. Místo Pestu běží náhradní skript: soubor `fail` spadne
 * hned, `ok` projde až po chvíli, `lost` projde, ale výsledek nezapíše.
 */

const FAKE_PEST = <<<'PHP'
<?php
$files = array_values(array_filter(array_slice($argv, 1), fn ($argument) => ! str_starts_with($argument, '--')));
if (in_array('--list-tests', $argv, true)) {
    foreach ($files as $file) {
        echo " - Tests\\{$file}::it\n";
    }
    exit(0);
}
[$file] = $files;
if ($file !== 'fail') {
    usleep(300_000);
}
$report = substr(implode('', preg_grep('/^--log-junit=/', $argv)), strlen('--log-junit='));
file_put_contents($report, '<testsuites>'.($file === 'lost' ? '' : '<testcase name="it"/>').'</testsuites>');
exit($file === 'fail' ? 1 : 0);
PHP;

beforeEach(function () {
    $this->previous = getcwd();
    $this->directory = sys_get_temp_dir().'/shards-'.bin2hex(random_bytes(6));
    mkdir("{$this->directory}/vendor/bin", recursive: true);
    file_put_contents("{$this->directory}/vendor/bin/pest", FAKE_PEST);
    // IntegrationShards pouští `vendor/bin/pest` z aktuální složky.
    chdir($this->directory);
    ob_start();
});

afterEach(function () {
    ob_end_clean();
    chdir($this->previous);
    (new Filesystem)->deleteDirectory($this->directory);
});

it('chyba jedné části shodí celý běh, i když ostatní části skončí později a zeleně', function (array $files) {
    expect((new IntegrationShards([1, 2], $this->directory))->run($files))->toBe(1);
})->with([
    'první část' => [['fail', 'ok']],
    'poslední část' => [['ok', 'fail']],
]);

it('běh projde, když projdou všechny části', function () {
    expect((new IntegrationShards([1, 2], $this->directory))->run(['ok', 'ok']))->toBe(0);
});

it('ztracený test běh shodí i při zelených částech', function () {
    expect(fn () => (new IntegrationShards([1, 2], $this->directory))->run(['ok', 'lost']))
        ->toThrow(RuntimeException::class, 'test se ztratil nebo běžel dvakrát');
});
