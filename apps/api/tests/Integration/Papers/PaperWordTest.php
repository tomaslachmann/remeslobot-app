<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Reading\ReaderProcess;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Content\Blocks\PaperBlockTypes;
use App\Domain\Papers\Content\PaperContent;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Papers\Formats\Word\WordFormat;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\People;

/*
 * Word dokumentu (#2287) se skutečným pandocem: šablony `resources/views/papers/word` a uložení stejným krokem jako PDF.
 * Obsah Wordu čte zpátky tentýž pandoc, kterým Bára čte soubory. Výmaz je v `ErasePersonPaperPdfTest` a `EraseAccountTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | každý druh bloku | je ve Wordu v pořadí jako nadpis, odstavec, seznam, tabulka, fotka |
 * | čeština, azbuka, značky HTML kdekoli v dokumentu | beze změny jako text |
 * | stejný zdroj | stejné bajty |
 * | největší povolený dokument | vznikne v limitu |
 * | fotky nebo Word nad 20 MB, podklad nejde zapsat, pandoc selže | chyba k opakování, dočasná složka zmizí |
 * | Word verze | soubor dokumentu vedle PDF, opakovaný job nic nezdvojí, úprava má vlastní Word |
 * | řádek vykreslení | nejde změnit, u zamčeného dokumentu ani smazat |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->source = function (array $blocks, array $with = [], array $attachments = []): PdfSource {
        $party = fn (string $name): array => ['name' => $name, 'street' => 'Dlouhá 12', 'city' => '110 00 Praha', 'country' => null, 'ico' => '12345678', 'dic' => null];

        return new PdfSource(resource_path('typst/paper'), [
            'title' => 'Záruční list', 'date' => '12. 12. 2026', 'company' => $party('Hájek podlahy'), 'customer' => $party('Jana Nováková'),
            'blocks' => $blocks, 'images' => [], 'signatures' => [], ...$with,
        ], $attachments, new DateTimeImmutable('2026-12-12 15:30:00'));
    };
    $this->word = fn (PdfSource $source): string => app(PaperFormats::class)->get('docx')->render($source)[0];
    // `$read` dostane cestu k Wordu na disku.
    $onDisk = function (string $docx, Closure $read): string {
        $path = (string) tempnam(sys_get_temp_dir(), 'word');
        try {
            file_put_contents($path, $docx);

            return (string) $read($path);
        } finally {
            unlink($path);
        }
    };
    // Text Wordu v Markdownu (bez názvu, ten je pro pandoc vlastnost dokumentu), jména souborů v balíku a jeden z nich.
    $this->read = fn (string $docx): string => $onDisk($docx, fn (string $path) => ReaderProcess::pandoc('docx', $path));
    $this->part = fn (string $docx, string $name): string => $onDisk($docx, fn (string $path) => file_get_contents("zip://{$path}#{$name}"));
    $this->names = fn (string $docx): string => $onDisk($docx, function (string $path): string {
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();

        return implode("\n", array_map(fn (int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1)));
    });
});

it('každý druh bloku má svou šablonu a je ve Wordu v pořadí, i se stranami', function () {
    $blocks = [
        ['type' => 'heading', 'slots' => ['text' => 'Rozsah záruky', 'level' => 1]],
        ['type' => 'heading', 'slots' => ['text' => 'Obklad', 'level' => 3]],
        ['type' => 'paragraph', 'slots' => ['text' => "Na práci je záruka 24 měsíců.\nPlatí od předání."]],
        ['type' => 'list', 'slots' => ['items' => ['obklad', 'spáry'], 'ordered' => false]],
        ['type' => 'list', 'slots' => ['items' => ['nahlásit vadu', 'domluvit termín'], 'ordered' => true]],
        ['type' => 'table', 'slots' => ['columns' => ['Materiál', 'Počet'], 'rows' => [['Dlažba', '12 m²'], ['Lepidlo', '']]]],
        ['type' => 'photos', 'slots' => ['file_ids' => ['a', 'b']]],
    ];

    $docx = ($this->word)(($this->source)($blocks, ['images' => ['a' => ['file' => 'photo-01.png', 'note' => null], 'b' => ['file' => null, 'note' => 'PDF']]], ['photo-01.png' => FileFixtures::png()]));

    // Nový druh bloku bez šablony nesmí projít: musí přibýt i do bloků výše.
    expect(array_values(array_unique(array_column($blocks, 'type'))))->toEqualCanonicalizing(app(PaperBlockTypes::class)->names());
    $text = ($this->read)($docx);
    $position = 0;
    foreach (['12. 12. 2026', 'Zhotovitel', 'Hájek podlahy', 'IČO 12345678', 'Zákazník', 'Jana Nováková', '# Rozsah záruky', '### Obklad',
        'Na práci je záruka 24 měsíců.', 'Platí od předání.', '- obklad', '- spáry', '1. nahlásit vadu', '2. domluvit termín',
        '| Materiál | Počet |', '| Dlažba | 12 m² |', 'Lepidlo', 'Fotku č. 2 se nepodařilo vložit do Wordu.'] as $expected) {
        $found = mb_strpos($text, $expected, $position);
        expect($found)->not->toBeFalse("Chybí nebo je mimo pořadí: {$expected}\n{$text}");
        $position = (int) $found;
    }
    expect(($this->names)($docx))->toContain('word/media/')->not->toContain('vbaProject')
        ->and(($this->part)($docx, 'word/document.xml'))->toContain('Záruční list');
});

it('čeština, azbuka i značky HTML projdou jako text a na soubor serveru text neukáže', function () {
    $markup = '<img src="/etc/hostname"> & <script>alert(1)</script>';
    $docx = ($this->word)(($this->source)([
        ['type' => 'heading', 'slots' => ['text' => 'Гарантія на плитку', 'level' => 2]],
        ['type' => 'paragraph', 'slots' => ['text' => $markup]],
        ['type' => 'list', 'slots' => ['items' => ['příliš žluťoučký kůň'], 'ordered' => false]],
        ['type' => 'table', 'slots' => ['columns' => ['Матеріал'], 'rows' => [['Клей їдкий 🙂']]]],
    ], ['title' => 'Гарантійний лист <b>&amp;</b>']));

    $text = ($this->read)($docx);
    expect(strip_tags(($this->part)($docx, 'word/document.xml')))->toContain('Гарантійний лист &lt;b&gt;&amp;amp;&lt;/b&gt;')
        ->and($text)->toContain('Гарантія на плитку', 'příliš žluťoučký kůň', 'Матеріал', 'Клей їдкий 🙂', '/etc/hostname', 'alert(1)')
        ->and(($this->names)($docx))->not->toContain('word/media/');
});

it('značky HTML zůstanou textem i v nadpisu, seznamu, tabulce a u stran', function (Closure $place) {
    $markup = '<img src="/etc/hostname"> & <b>tučně</b>';
    [$blocks, $with] = $place($markup);

    $docx = ($this->word)(($this->source)($blocks, $with));

    expect(html_entity_decode(strip_tags(($this->part)($docx, 'word/document.xml')), ENT_QUOTES | ENT_XML1))->toContain($markup);
})->with([
    'nadpis' => [fn (string $markup): array => [[['type' => 'heading', 'slots' => ['text' => $markup, 'level' => 2]]], []]],
    'položka seznamu' => [fn (string $markup): array => [[['type' => 'list', 'slots' => ['items' => [$markup], 'ordered' => false]]], []]],
    'sloupec tabulky' => [fn (string $markup): array => [[['type' => 'table', 'slots' => ['columns' => [$markup], 'rows' => [['x']]]]], []]],
    'buňka tabulky' => [fn (string $markup): array => [[['type' => 'table', 'slots' => ['columns' => ['x'], 'rows' => [[$markup]]]]], []]],
    'jméno firmy' => [fn (string $markup): array => [[], ['company' => ['name' => $markup, 'street' => '', 'city' => '', 'country' => null, 'ico' => null, 'dic' => null]]]],
    'adresa zákazníka' => [fn (string $markup): array => [[], ['customer' => ['name' => 'Jana', 'street' => $markup, 'city' => '', 'country' => null, 'ico' => null, 'dic' => null]]]],
]);

it('stejný zdroj dá stejné bajty a záznam ví, čím Word vznikl', function () {
    $source = ($this->source)([['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]]);
    $format = app(PaperFormats::class)->get('docx');

    $first = $format->render($source);
    sleep(2);

    expect($format->render($source))->toBe($first)
        ->and(($this->part)($first[0], 'docProps/core.xml'))->toContain('2026-12-12T15:30:00Z')->not->toContain('1970')
        ->and($first[1])->toMatch('/^[0-9a-f]{64}$/')
        ->and($first[2])->toStartWith('pandoc ');
});

it('největší povolený dokument vznikne v limitu', function () {
    $paragraph = trim(str_repeat('Na práci je záruka 24 měsíců od předání díla. ', 217));
    $row = array_fill(0, 12, 'Dlažba matná 60 × 60');
    $blocks = [
        ['type' => 'table', 'slots' => ['columns' => array_fill(0, 12, 'Sloupec'), 'rows' => array_fill(0, 500, $row)]],
        ...array_fill(0, 8, ['type' => 'paragraph', 'slots' => ['text' => $paragraph]]),
    ];
    expect(500 * 12 * mb_strlen($row[0]) + 8 * mb_strlen($paragraph))->toBeGreaterThan(PaperContent::MAX_LENGTH * 0.95)->toBeLessThanOrEqual(PaperContent::MAX_LENGTH);

    expect(($this->word)(($this->source)($blocks)))->toStartWith('PK');
});

it('fotky do 20 MB projdou, Word nad 20 MB nevznikne', function () {
    $photo = fn (int $bytes): PdfSource => ($this->source)([['type' => 'photos', 'slots' => ['file_ids' => ['a']]]],
        ['images' => ['a' => ['file' => 'photo-01.png', 'note' => null]]], ['photo-01.png' => FileFixtures::png(random_bytes($bytes - strlen(FileFixtures::png())))]);

    expect(strlen(($this->word)($photo(19_900_000))))->toBeGreaterThan(19_900_000)
        ->and(fn () => ($this->word)($photo(20_000_000)))->toThrow(RenderFailed::class, 'Word dokumentu je větší než 20 MB.')
        ->and(fn () => ($this->word)($photo(20_000_001)))->toThrow(RenderFailed::class, 'Fotky dokumentu jsou pro Word moc velké');
});

it('když podklad nejde zapsat nebo pandoc selže, Word nevznikne a dočasná složka zmizí', function (int $written, string $message) {
    // Disk, na který se nic nezapíše: buď to přizná, nebo pandoc vstup nenajde.
    $disk = new class($written) extends Filesystem
    {
        public string $root = '';

        public function __construct(private readonly int $written) {}

        public function put($path, $contents, $lock = false): int
        {
            $this->root = dirname($path);

            return $this->written === 0 ? 0 : strlen($contents);
        }
    };

    expect(fn () => (new WordFormat($disk))->render(($this->source)([['type' => 'paragraph', 'slots' => ['text' => 'Záruka']]])))->toThrow(RenderFailed::class, $message)
        ->and($disk->root)->toContain('/word-')
        ->and(is_dir($disk->root))->toBeFalse();
})->with([[0, 'Podklad pro Word nejde zapsat'], [1, 'Pandoc Word nevytvořil']]);

it('Word verze se uloží vedle PDF jako soubor dokumentu, nezdvojí se a nejde změnit; úprava má vlastní', function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class, RenderPaperPdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $company = Companies::create('Hájek');
    $tradesman = Actor::tradesman($company->id, '0190a000-0000-7000-8000-000000000001');
    $id = CompanyActions::string(CompanyActions::run($company, new CreatePaper(null, People::create($company, 'Jana Nováková', '+420777000111'), 'Záruční list',
        [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]], []), actor: $tradesman)->data['paper_id'] ?? null, 'Dokument nevznikl.');
    $render = fn (int $number, string $format) => app()->call([new RenderPaperPdf($company->id, $id, $number, $format), 'handle']);
    $rows = fn (): array => CompanyContext::run($company->id, fn () => DB::table('paper_renders')->orderBy('rendered_at')->orderBy('format')->get(['id', 'format', 'file_id', 'sha256'])
        ->map(fn ($row) => (array) $row)->all());

    foreach (['docx', 'pdf', 'docx'] as $format) {
        $render(1, $format);
    }

    $first = $rows();
    expect(array_column($first, 'format'))->toEqualCanonicalizing(['docx', 'pdf'])
        ->and(CompanyActions::count($company, 'files'))->toBe(2);
    $word = $first[array_search('docx', array_column($first, 'format'), true)];
    $bytes = FileFixtures::contents(app(Files::class)->read(Actor::system($company->id), $word['file_id'], PaperSubject::NAME, $id));
    expect(hash('sha256', $bytes))->toBe($word['sha256'])
        ->and(($this->read)($bytes))->toContain('Záruka 24 měsíců.');

    expect(CompanyActions::run($company, new EditPaper($id, 1, title: 'Nový název'), actor: $tradesman)->ok())->toBeTrue();
    $render(1, 'docx');
    $render(2, 'docx');
    expect($rows())->toHaveCount(3)->toContain(...$first);

    $sql = fn (string $statement) => CompanyActions::run($company, new RunStatement($statement, [$word['id']]));
    expect(fn () => $sql("update paper_renders set sha256 = repeat('b', 64) where id = ?"))->toThrow(QueryException::class);
    CompanyActions::run($company, new RunStatement('update papers set locked_at = now() where id = ?', [$id]));
    expect(fn () => $sql('delete from paper_renders where id = ?'))->toThrow(QueryException::class)
        ->and($rows())->toHaveCount(3);
});

it('formát, který registr nezná, se nevykreslí', function () {
    expect(fn () => app()->call([new RenderPaperPdf(Companies::create('Hájek')->id, '0190a000-0000-7000-8000-000000000002', 1, 'odt'), 'handle']))->toThrow(Exception::class);
});
