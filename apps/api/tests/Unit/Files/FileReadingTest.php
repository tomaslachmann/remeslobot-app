<?php

use App\Domain\Files\Reading\FileReader;
use App\Domain\Files\Reading\FileText;
use App\Domain\Files\Reading\ReaderProcess;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\OfficeFixtures;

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

/** Přečte pandocem Word se stovkou odstavců `$paragraph`, mimo kontrolu velikosti při příjmu. */
function readLongWord(string $paragraph): ?string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'word');
    file_put_contents($path, OfficeFixtures::docx([
        '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r0" '
            .'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
        'word/document.xml' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            .str_repeat("<w:p><w:r><w:t>{$paragraph}</w:t></w:r></w:p>", 100).'</w:body></w:document>',
    ]));
    try {
        return ReaderProcess::pandoc('docx', $path);
    } finally {
        unlink($path);
    }
}

it('soubor, jehož výstup se utnul a po zrušení čar z něj zbylo málo, nevydává za celý', function () {
    expect(readLongWord('Oddíl '.str_repeat('-', 30_000)))->toBeNull()
        ->and(strlen((string) readLongWord(str_repeat('slovo ', 5_000))))->toBeGreaterThan(FileText::MAX_CHARS);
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
