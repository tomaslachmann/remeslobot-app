<?php

use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Pdf\Typst\TypstRenderer;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Tests\Support\BoundedProcess;

/*
 * Render PDF skutečným Typstem z obrazu (#1448) na testovací šabloně `tests/Fixtures/Typst/sample`.
 * PDF čte poppler-utils (`pdfinfo`, `pdftotext`, `pdfdetach`, `pdffonts`), také z obrazu.
 */

beforeEach(function () {
    $this->renderer = app(PdfRenderers::class)->get('typst');
    $this->source = fn (array $data = [], array $attachments = [], int $createdAt = 1764000000): PdfSource => new PdfSource(
        base_path('tests/Fixtures/Typst/sample'),
        ['title' => 'Faktura 2026000015', 'body' => 'Text dokladu.', 'lines' => ['Montáž'], 'attachments' => array_keys($attachments), ...$data],
        $attachments,
        new DateTimeImmutable('@'.$createdAt),
    );
    // Nástroj poppler-utils nad PDF v dočasném souboru; vrací jeho výstup, nebo uložený soubor.
    $this->poppler = function (string $pdf, string $tool, string ...$arguments): string {
        $dir = sys_get_temp_dir().'/poppler-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($dir);
        try {
            File::put($dir.'/document.pdf', $pdf);
            $process = new BoundedProcess([$tool, ...$arguments, 'document.pdf', ...($tool === 'pdftotext' ? ['-'] : [])], $dir);
            $output = $process->mustRun()->getOutput();

            return is_file($dir.'/saved') ? File::get($dir.'/saved') : $output;
        } finally {
            File::deleteDirectory($dir);
        }
    };
    $this->pages = fn (string $pdf): int => preg_match('/^Pages:\s+(\d+)$/m', ($this->poppler)($pdf, 'pdfinfo'), $found) === 1 ? (int) $found[1] : 0;
});

it('vyrenderuje PDF/A-3b', function () {
    $meta = ($this->poppler)($this->renderer->render(($this->source)()), 'pdfinfo', '-meta');

    expect($meta)->toContain('<pdfaid:part>3</pdfaid:part>', '<pdfaid:conformance>B</pdfaid:conformance>');
});

it('příloha vyjde z PDF bajt po bajtu stejná', function () {
    $isdoc = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Invoice>Příliš žluťoučký kůň</Invoice>\n\x00\xFF";
    $pdf = $this->renderer->render(($this->source)(attachments: ['2026000015.isdoc' => $isdoc]));

    expect(($this->poppler)($pdf, 'pdfdetach', '-list'))->toContain('attachments/2026000015.isdoc')
        ->and(($this->poppler)($pdf, 'pdfdetach', '-save', '1', '-o', 'saved'))->toBe($isdoc);
});

it('česká diakritika je v PDF čitelná jako text a písma jsou jen z repa', function () {
    $pdf = $this->renderer->render(($this->source)(['body' => 'Příliš žluťoučký kůň úpěl ďábelské ódy. ĚŠČŘŽÝÁÍÉÚŮĎŤŇ']));

    expect(($this->poppler)($pdf, 'pdftotext'))->toContain('Příliš žluťoučký kůň úpěl ďábelské ódy. ĚŠČŘŽÝÁÍÉÚŮĎŤŇ')
        ->and(($this->poppler)($pdf, 'pdffonts'))->toContain('BricolageGrotesque', 'PlusJakartaSans')
        ->not->toContain('Libertinus', 'DejaVu', 'NewCM');
});

it('stejný zdroj dá stejný otisk, jiný čas vzniku jiný', function () {
    $first = hash('sha256', $this->renderer->render(($this->source)()));

    expect(hash('sha256', $this->renderer->render(($this->source)())))->toBe($first)
        ->and(hash('sha256', $this->renderer->render(($this->source)(createdAt: 1764000001))))->not->toBe($first);
});

it('obsah přes víc stran: strany sedí s patičkou a každý řádek je v PDF právě jednou', function (int $count, bool $morePages) {
    $lines = array_map(fn (int $i) => sprintf('Položka %03d žluťoučký kůň', $i), range(1, $count));
    $pdf = $this->renderer->render(($this->source)(['lines' => $lines]));
    $text = ($this->poppler)($pdf, 'pdftotext');
    $pages = ($this->pages)($pdf);

    expect($pages > 1)->toBe($morePages)
        ->and(substr_count($text, " z {$pages}\n"))->toBe($pages)
        ->and($text)->toContain("Strana {$pages} z {$pages}");
    foreach ($lines as $line) {
        expect(substr_count($text, $line))->toBe(1, $line);
    }
})->with([
    'jeden řádek, jedna strana' => [1, false],
    '200 řádků, víc stran' => [200, true],
]);

it('chyba v šabloně je RenderFailed bez dat dokladu ve zprávě', function () {
    $template = sys_get_temp_dir().'/typst-broken-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($template);
    File::put($template.'/main.typ', "#let data = json(\"data.json\")\n#panic(data.title)\n");
    try {
        $this->renderer->render(new PdfSource($template, ['title' => 'Jan Novák, Hlavní 12'], [], new DateTimeImmutable('@1764000000')));
        $this->fail('Render rozbité šablony prošel.');
    } catch (RenderFailed $e) {
        expect($e->getMessage())->toBe('Typst šablonu PDF nevyrenderoval (kód 1).')
            ->and($e->diagnostics)->toContain('panicked');
    } finally {
        File::deleteDirectory($template);
    }
});

it('render přes mez času je RenderFailed', function () {
    $stub = sys_get_temp_dir().'/typst-slow-'.bin2hex(random_bytes(8));
    File::put($stub, "#!/bin/sh\nsleep 30\n");
    chmod($stub, 0700);
    Config::set('documents.pdf.typst.binary', $stub);
    Config::set('documents.pdf.typst.timeout', 1);
    try {
        expect(fn () => $this->renderer->render(($this->source)()))->toThrow(RenderFailed::class, 'Render PDF nedoběhl do 1 s.');
    } finally {
        File::delete($stub);
    }
});

it('dočasný kořen po renderu zmizí, i když render nebo zápis dat selže', function () {
    $roots = fn (): array => glob(sys_get_temp_dir().'/typst-*-*-*-*-*') ?: [];
    $before = $roots();
    $this->renderer->render(($this->source)());
    expect(fn () => $this->renderer->render(($this->source)(['body' => "neplatné UTF-8 \xB1"])))->toThrow(RenderFailed::class, 'Data PDF nejdou zapsat jako JSON.');
    Config::set('documents.pdf.typst.binary', '/bin/false');
    expect(fn () => $this->renderer->render(($this->source)()))->toThrow(RenderFailed::class);

    expect($roots())->toBe($before);
});

it('mez času pod 1 s je chyba konfigurace, ne render bez meze', function () {
    Config::set('documents.pdf.typst.timeout', 0);

    expect(fn () => $this->renderer->render(($this->source)()))->toThrow(LogicException::class, 'aspoň 1 s');
});

it('Typst dostane jen PATH, ne prostředí PHP s klíči', function () {
    $stub = sys_get_temp_dir().'/typst-env-'.bin2hex(random_bytes(8));
    // Místo Typstu vypíše své prostředí do výstupního PDF v kořeni renderu.
    File::put($stub, "#!/bin/sh\nenv > document.pdf\n");
    chmod($stub, 0700);
    Config::set('documents.pdf.typst.binary', $stub);
    putenv('TYPST_FONT_PATHS=/unikla/cesta');
    $_ENV['RENDER_SECRET_KEY'] = 'tajny-klic';
    try {
        $environment = $this->renderer->render(($this->source)());
    } finally {
        putenv('TYPST_FONT_PATHS');
        unset($_ENV['RENDER_SECRET_KEY']);
        File::delete($stub);
    }

    $names = array_map(fn (string $line) => strstr($line, '=', true), array_filter(explode("\n", $environment)));

    // `PWD` doplní sám shell náhradní binárky, z PHP nepřišla.
    expect(array_values(array_diff($names, ['PWD'])))->toBe(['PATH'])
        ->and($environment)->not->toContain('tajny-klic', '/unikla/cesta');
});

it('příloha s cestou, tečkou nebo koncem řádku ve jménu je chyba zdroje', function (string $name) {
    expect(fn () => ($this->source)(attachments: [$name => 'x']))->toThrow(InvalidArgumentException::class, 'jméno souboru bez cesty');
})->with(['../faktura.isdoc', '..', '.skryty', 'a/b', "a.isdoc\n"]);

it('složka šablony bez main.typ nebo s vyhrazeným jménem je chyba zdroje', function (?string $reserved) {
    $template = sys_get_temp_dir().'/typst-reserved-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($template);
    try {
        if ($reserved !== null) {
            File::put($template.'/main.typ', '');
            $reserved === 'attachments' ? File::ensureDirectoryExists($template.'/attachments') : File::put($template.'/'.$reserved, '');
        }

        expect(fn () => new PdfSource($template, [], [], new DateTimeImmutable))->toThrow(InvalidArgumentException::class, $reserved ?? 'main.typ');
    } finally {
        File::deleteDirectory($template);
    }
})->with([null, ...PdfSource::RESERVED]);

// Ukázka písem pro zakladatele: `PDF_SAMPLES=1 vendor/bin/pest --filter='ukázka písem'` zapíše
// `storage/app/pdf-samples/typst-sample.pdf` (storage je mimo git). Bez proměnné se přeskočí.
it('ukázka písem a stránkování do storage/app/pdf-samples', function () {
    $lines = array_map(fn (int $i) => sprintf('Položka %03d: montáž sádrokartonu, příliš žluťoučký kůň úpěl ďábelské ódy', $i), range(1, 80));
    $pdf = $this->renderer->render(($this->source)(['body' => 'Příliš žluťoučký kůň úpěl ďábelské ódy. ĚŠČŘŽÝÁÍÉÚŮĎŤŇ', 'lines' => $lines], ['ukazka.isdoc' => '<Invoice/>']));
    File::ensureDirectoryExists(storage_path('app/pdf-samples'));
    File::put(storage_path('app/pdf-samples/typst-sample.pdf'), $pdf);

    expect(($this->pages)($pdf))->toBeGreaterThan(1);
})->skip(fn () => env('PDF_SAMPLES') !== '1', 'Ukázky PDF jen s PDF_SAMPLES=1.');

it('render se vybírá jménem; fake jen v testech a lokálním vývoji', function () {
    expect(app(PdfRenderer::class))->toBeInstanceOf(FakeRenderer::class)
        ->and($this->renderer)->toBeInstanceOf(TypstRenderer::class);

    Config::set('documents.pdf.renderer', 'typst');
    expect(app(PdfRenderer::class))->toBeInstanceOf(TypstRenderer::class);

    Config::set('documents.pdf.renderer', 'fake');
    app()->detectEnvironment(fn () => 'production');
    expect(fn () => app(PdfRenderer::class))->toThrow(LogicException::class, 'DOCUMENTS_PDF_RENDERER=fake');
});
