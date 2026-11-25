<?php

use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Printing\Typeset;
use Illuminate\Support\Facades\File;
use Tests\Support\Pdf\DocumentTemplate;
use Tests\Support\Pdf\Poppler;

/*
 * Šablona dokladu nad krajními daty (review #1469): nic nepřeteče, nepřekryje se ani nezmizí. Polohy slov
 * z `pdftotext -bbox` v bodech; strana A4 má 595 × 842 bodů, okraje 50 bodů vlevo a vpravo a 64 dole.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | částka k úhradě kolem milionu a víc, i záporná | blok částky pod rámečkem QR, nic se nepřekrývá, QR čitelné |
 * | běžná částka | vedle QR |
 * | řádek vyšší než strana (250 řádků v názvu) | zlomí se, nic pod spodním okrajem, vše vytištěné, částka a QR na poslední straně |
 * | slovo o 80 znacích v položce, názvu firmy a ulici | zalomí se ve svém sloupci |
 * | dlouhý údaj o zápisu v rejstříku (dlouhá spisová značka, dlouhý název úřadu) | zalomí se ve sloupci dodavatele, nic nezmizí |
 * | slovo o 25 znacích, které se do sloupce vejde | v textu PDF celé, bez mezery nulové šířky |
 * | „lišta 3x25 mm“ v položce, stranách, údaji o zápisu a poznámce | vytiskne se „3x25“, písmo z něj neudělá „3×25“ |
 * | znaky Typstu v textech od uživatele (i v údaji o zápisu) | vytisknou se doslova |
 */

beforeEach(function () {
    // Pravý okraj rámečku QR: levý okraj strany a šířka bloku QR (`billing/payment.typ`).
    $this->qrRight = 50 + 264;
    // Rámeček QR je vysoký 128 bodů (QR 104 a vnitřní okraj 12) a text „QR Platba … samy.“ je uprostřed.
    $this->qrFrame = function (array $words): array {
        $middle = (collect($words)->firstWhere('text', 'QR')['yMin'] + collect($words)->firstWhere('text', 'samy.')['yMax']) / 2;

        return [$middle - 64, $middle + 64];
    };
    $this->payable = fn (string $spoken): array => ['payment' => [...DocumentTemplate::golden('non-payer')['payment'], 'payable' => Typeset::number($spoken)]];
    $this->long = str_repeat('ABCDEFGHIJ', 8);
    // Slova, která jsou kusem dlouhého slova (po nouzovém zalomení).
    $this->pieces = fn (array $words): array => array_values(array_filter($words, fn (array $word) => strlen(str_replace("\u{200B}", '', $word['text'])) > 2
        && str_contains($this->long, str_replace("\u{200B}", '', $word['text']))));
});

it('částka k úhradě nevjede do rámečku QR a QR se přečte', function (string $spoken, bool $beside) {
    $pdf = DocumentTemplate::render('non-payer', DocumentTemplate::lines(1), ($this->payable)($spoken));
    $words = Poppler::words($pdf, 1);
    [$qrTop, $qrBottom] = ($this->qrFrame)($words);
    // Částka je jediný text písmem 34 bodů v bloku platby (nadpis dokladu je nahoře).
    $amount = array_values(array_filter($words, fn (array $word) => $word['yMax'] - $word['yMin'] > 25 && $word['yMin'] > $qrTop));

    expect(Poppler::flat(implode(' ', array_column($amount, 'text'))))->toBe(Poppler::flat(Typeset::number($spoken)))
        ->and(array_map(fn (array $word) => $word['xMin'] >= $this->qrRight + 16 || $word['yMin'] >= $qrBottom, $amount))->each->toBeTrue()
        ->and(array_map(fn (array $word) => $word['yMin'] < $qrBottom, $amount))->each->toBe($beside)
        ->and(array_map(fn (array $word) => $word['xMax'] <= 595 - 50 + 1, $amount))->each->toBeTrue()
        ->and(Poppler::qr($pdf, 1))->toBe(DocumentTemplate::SPAYD);
})->with([
    'běžná vedle QR' => ['7 000 Kč', true],
    'přes milion' => ['1 234 567,89 Kč', false],
    'skoro deset milionů' => ['9 999 999,99 Kč', false],
    'dobropis se záporným znaménkem' => ['-9 999 999,99 Kč', false],
]);

it('řádek vyšší než strana se zlomí: nic pod spodním okrajem, nic nezmizí, částka a QR na poslední straně', function () {
    $name = implode("\n", array_map(fn (int $i) => sprintf('řádek %03d', $i), range(1, 250)));
    $pdf = DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, $name), DocumentTemplate::line(2)]);
    $pages = Poppler::pages($pdf);
    $text = implode(' ', DocumentTemplate::pageTexts($pdf));

    expect($pages)->toBeGreaterThan(2)
        ->and(DocumentTemplate::belowPrintArea($pdf))->toBe([])
        ->and(array_map(fn (int $i) => substr_count($text, sprintf('řádek %03d', $i)), range(1, 250)))->each->toBe(1)
        ->and(DocumentTemplate::pageTexts($pdf)[$pages - 1])->toContain('Položka 002', 'Celkem k úhradě', '7 000 Kč')
        ->and(Poppler::qr($pdf, $pages))->toBe(DocumentTemplate::SPAYD);
});

it('slovo o 80 znacích se zalomí ve sloupci položky i v názvu a ulici firmy', function () {
    $supplier = [...DocumentTemplate::golden('non-payer')['supplier'], 'name' => 'Firma '.$this->long, 'street' => $this->long];
    $pdf = DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, 'Kód '.$this->long)], ['supplier' => $supplier]);
    $words = collect(Poppler::words($pdf, 1));
    $quantity = $words->firstWhere('text', '18,5')['xMin'];
    $buyer = $words->firstWhere('text', 'Jan')['xMin'];
    $pieces = ($this->pieces)($words->all());
    [$parties, $item] = collect($pieces)->partition(fn (array $word) => $word['yMax'] < $words->firstWhere('text', '18,5')['yMin'] - 30);

    expect(str_replace(' ', '', Poppler::flat(Poppler::text($pdf))))->toContain('Firma'.$this->long, 'Kód'.$this->long)
        ->and($parties->count())->toBeGreaterThan(1)
        ->and($item->count())->toBeGreaterThan(1)
        ->and($parties->every(fn (array $word) => $word['xMax'] < $buyer))->toBeTrue()
        ->and($item->every(fn (array $word) => $word['xMax'] < $quantity))->toBeTrue();
});

it('dlouhý údaj o zápisu v rejstříku se zalomí ve sloupci dodavatele a nic z něj nezmizí', function () {
    $office = 'Úřad městské části Praha 6, odbor živnostenský a občanskosprávní, oddělení registrace podnikatelů a kontroly, pracoviště Čs. armády 23';
    $registry = 'Zapsáno v obchodním rejstříku vedeném Krajským soudem v Ústí nad Labem, pobočka v Liberci, sp. zn. C '.$this->long.'/KSUL; '.$office;
    $supplier = [...DocumentTemplate::golden('non-payer')['supplier'], 'registry' => $registry];
    $pdf = DocumentTemplate::render('non-payer', DocumentTemplate::lines(1), ['supplier' => $supplier]);
    $words = collect(Poppler::words($pdf, 1));
    $buyer = $words->firstWhere('text', 'Jan')['xMin'];
    $pieces = ($this->pieces)($words->all());
    // Slova údaje: slova věty a kusy dlouhé spisové značky po nouzovém zalomení.
    $tokens = explode(' ', $registry);
    $entry = $words->filter(fn (array $word) => in_array($word['text'], $tokens, true))->merge($pieces);

    expect(str_replace(' ', '', Poppler::flat(Poppler::text($pdf))))->toContain(str_replace(' ', '', $registry))
        ->and(count($pieces))->toBeGreaterThan(1)
        ->and($entry->count())->toBeGreaterThan(count($tokens))
        ->and($entry->every(fn (array $word) => $word['xMax'] < $buyer))->toBeTrue()
        ->and($entry->pluck('yMin')->unique()->count())->toBeGreaterThan(3)
        ->and(DocumentTemplate::belowPrintArea($pdf))->toBe([]);
});

it('slovo, které se do sloupce vejde, zůstane v textu PDF celé, bez mezery nulové šířky', function () {
    $word = 'https://example.cz/kabely';
    $supplier = [...DocumentTemplate::golden('non-payer')['supplier'], 'name' => $word, 'street' => $word];
    $text = Poppler::text(DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, 'Kabel '.$word)], ['supplier' => $supplier]));

    expect(mb_strlen($word))->toBe(25)
        ->and(substr_count($text, $word))->toBe(3)
        ->and($text)->not->toContain("\u{200B}");
});

it('text od uživatele se tiskne, jak ho napsal: z „3x25“ písmo neudělá „3×25“', function () {
    $written = 'lišta 3x25 mm';
    $golden = DocumentTemplate::golden('non-payer');
    $pdf = DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, $written)], [
        'supplier' => [...$golden['supplier'], 'name' => $written, 'street' => $written, 'registry' => $written],
        'buyer' => [...$golden['buyer'], 'name' => $written],
        'notices' => [$written],
    ]);
    // Text PDF nese, co se napsalo, i když písmo nakreslí „×“; záměnu prozradí jen šířka slova (znak „×“ je širší).
    $widths = fn (string $pdf): array => collect(Poppler::words($pdf, 1))->where('text', '3x25')
        ->map(fn (array $word) => round($word['xMax'] - $word['xMin'], 1))->sort()->values()->all();
    // Vzor: „x“ v samostatném boxu písmo s číslicemi nespojí, takže je obyčejné; velikosti a řezy jako v šabloně
    // (položka, jméno dodavatele, ulice, údaj o zápisu, jméno odběratele, poznámka).
    $dir = sys_get_temp_dir().'/written-'.bin2hex(random_bytes(8));
    File::ensureDirectoryExists($dir);
    File::put($dir.'/main.typ', '#set text(font: "Plus Jakarta Sans")'."\n"
        .'#for (size, weight) in ((11pt, "regular"), (13pt, 700), (10.5pt, "regular"), (10pt, "regular"), (13pt, 700), (10pt, "regular")) [#text(size: size, weight: weight)[3#box[x]25] \\ ]');
    try {
        $reference = app(PdfRenderers::class)->get('typst')->render(new PdfSource($dir, [], [], new DateTimeImmutable('@1762333200')));
    } finally {
        File::deleteDirectory($dir);
    }

    expect(substr_count(Poppler::text($pdf), '3x25'))->toBe(6)
        ->and($widths($pdf))->toHaveCount(6)
        ->and($widths($pdf))->toBe($widths($reference));
});

it('znaky Typstu v textech od uživatele se vytisknou doslova a render nespadne', function () {
    $raw = '#panic("x") #read("data.json") $x^2$ *tučně* _kurzíva_ \\ \\n <tag> @ref "uvozovky" „české“ \'apostrof\'';
    $golden = DocumentTemplate::golden('non-payer');
    $pdf = DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, $raw."\ndruhý řádek")], [
        'supplier' => [...$golden['supplier'], 'name' => $raw, 'street' => $raw, 'registry' => $raw],
        'buyer' => [...$golden['buyer'], 'name' => $raw],
        'notices' => [$raw],
    ]);
    $text = Poppler::flat(Poppler::text($pdf));

    expect(substr_count($text, Poppler::flat($raw)))->toBe(6)
        ->and($text)->toContain('druhý řádek');
});
