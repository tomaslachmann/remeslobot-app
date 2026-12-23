<?php

use App\Domain\Files\Reading\FileReader;
use App\Domain\Files\Reading\FileText;
use App\Domain\Files\Reading\ReaderProcess;
use Tests\Support\Files\FileFixtures;

/*
 * Meze čtení cizího souboru (#2284): nástroj, který čte moc dlouho, vezme moc paměti nebo vypíše moc textu, a co
 * z textu zbude po zkrácení. Čtení skutečných souborů je v `ReadFileToolTest`.
 */

/** Přečte `$text` čtečkou, která ho vrátí tak, jak je. */
function readText(string $text): FileText
{
    $reader = new class($text) implements FileReader
    {
        public function __construct(private readonly string $text) {}

        public function name(): string
        {
            return 'fixed';
        }

        public function mimes(): array
        {
            return ['text/plain'];
        }

        public function read(string $path): string
        {
            return $this->text;
        }
    };

    return FileText::read($reader, 'text/plain', FileFixtures::stream('obsah'));
}

it('moc dlouhý výstup nástroje utne a nečeká na jeho konec', function () {
    expect(strlen((string) ReaderProcess::output(['yes'])))->toBeGreaterThan(2 * 1024 * 1024)->toBeLessThan(4 * 1024 * 1024);
});

it('nástroj, který nestihne limit, chce víc paměti, než smí, nebo skončí chybou, nevrátí nic', function () {
    $allocate = ['php', '-n', '-d', 'memory_limit=-1', '-r', 'echo strlen(str_repeat("a", 1100 * 1024 * 1024));'];

    expect(ReaderProcess::output(['sleep', '10'], timeout: 0.3))->toBeNull()
        ->and(ReaderProcess::output($allocate))->toBeNull()
        ->and(ReaderProcess::output(['sh', '-c', 'echo text; exit 1']))->toBeNull();
});

it('chybějící nástroj je výpadek prostředí, ne nečitelný soubor', function () {
    ReaderProcess::output(['no-such-reader']);
})->throws(RuntimeException::class, 'no-such-reader');

it('text zkrátí na celé řádky, jen když tím nezmizí jeho většina', function (string $text, int $length) {
    $read = readText($text);

    expect($read->truncated)->toBeTrue()->and(mb_strlen((string) $read->text))->toBe($length);
})->with([
    'řádky' => [str_repeat(str_repeat('a', 99)."\n", 400), FileText::MAX_CHARS - 1],
    'krátký nadpis a jeden dlouhý odstavec' => ["Nadpis\n".str_repeat('a', FileText::MAX_CHARS), FileText::MAX_CHARS],
]);

it('smaže starou dočasnou kopii po ukončeném workeru, čerstvou jiného workeru nechá', function () {
    $old = (string) tempnam(sys_get_temp_dir(), 'read-file-');
    $fresh = (string) tempnam(sys_get_temp_dir(), 'read-file-');
    touch($old, time() - 7200);
    try {
        readText('text');

        expect(file_exists($old))->toBeFalse()->and(file_exists($fresh))->toBeTrue();
    } finally {
        array_map(unlink(...), array_filter([$old, $fresh], file_exists(...)));
    }
});
