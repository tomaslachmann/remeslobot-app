<?php

use Tests\Support\Pdf\DocumentTemplate;
use Tests\Support\Pdf\PageOverflow;
use Tests\Support\Pdf\Poppler;

/*
 * Stránkování šablony dokladu `resources/typst/document` (#1450, požadavek zakladatele v komentáři ticketu),
 * skutečným Typstem a poppler-utils nad syntetickými daty ({@see DocumentTemplate}).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | 1 položka | jedna strana, QR a částka pod tabulkou |
 * | tabulka končí těsně před koncem strany | celý blok součtů, QR a platby na další straně s poslední položkou a záhlavím |
 * | 60 a 200 položek | víc stran, záhlaví na každé, „Strana X z Y“ sedí, každá položka právě jednou a v pořadí |
 * | název položky přes 300 znaků | zalomí se v buňce, ostatní sloupce drží řádek |
 * | plátce se 3 sazbami a větou § 92e | rekapitulace i věta celé, QR čitelné |
 * | hotovost s mnoha položkami | bez QR, částka k úhradě na poslední straně |
 */

it('1 položka: jedna strana, QR a částka pod tabulkou', function () {
    $pdf = DocumentTemplate::render('non-payer', DocumentTemplate::lines(1));
    [$page] = DocumentTemplate::pageTexts($pdf);

    expect(Poppler::pages($pdf))->toBe(1)
        ->and(strpos($page, 'Celkem k úhradě'))->toBeGreaterThan(strpos($page, 'Položka 001'))
        ->and(Poppler::qr($pdf, 1))->toBe(DocumentTemplate::SPAYD);
});

it('tabulka končí těsně před koncem strany: blok součtů a platby přejde celý s poslední položkou', function () {
    $low = PageOverflow::first(fn (int $count) => DocumentTemplate::render('non-payer', DocumentTemplate::lines($count)));
    $pdf = DocumentTemplate::render('non-payer', DocumentTemplate::lines($low));
    [$first, $second] = DocumentTemplate::pageTexts($pdf);
    $last = sprintf('Položka %03d', $low);

    expect(Poppler::pages($pdf))->toBe(2)
        ->and($first)->toContain(sprintf('Položka %03d', $low - 1))->not->toContain($last, 'Celkem k úhradě', 'QR Platba')
        ->and($second)->toContain('Faktura · 2026000001', 'POLOŽKA', $last, 'Celkem k úhradě', 'QR Platba', 'Strana 2 z 2')
        ->and(Poppler::qr($pdf, 2))->toBe(DocumentTemplate::SPAYD);
});

it('víc stran: záhlaví na každé, strany sedí a každá položka je v PDF právě jednou a v pořadí', function (int $count) {
    $pdf = DocumentTemplate::render('non-payer', DocumentTemplate::lines($count));
    $pages = DocumentTemplate::pageTexts($pdf);
    $text = implode(' ', $pages);
    $positions = array_map(fn (int $i) => strpos($text, sprintf('Položka %03d ', $i)), range(1, $count));

    expect(count($pages))->toBeGreaterThan(1)
        ->and(array_map(fn (string $page) => substr_count($page, 'POLOŽKA'), $pages))->each->toBe(1)
        ->and(array_map(fn (string $page, int $i) => str_contains($page, 'Strana '.($i + 1).' z '.count($pages)), $pages, array_keys($pages)))->each->toBeTrue()
        ->and(array_map(fn (string $page) => str_contains($page, 'Faktura · 2026000001'), array_slice($pages, 1)))->each->toBeTrue()
        ->and(array_map(fn (int $i) => substr_count($text, sprintf('Položka %03d ', $i)), range(1, $count)))->each->toBe(1)
        ->and($positions)->toBe(array_values(array_unique($positions)))
        ->and($positions)->toEqual(collect($positions)->sort()->values()->all())
        ->and(end($pages))->toContain('Celkem k úhradě');
})->with([60, 200]);

it('název položky přes 300 znaků se zalomí v buňce, ostatní sloupce drží řádek', function () {
    $name = trim(str_repeat('Pokládka vinylové podlahy v obývacím pokoji, ', 8)).' konec názvu';
    $pdf = DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, $name), DocumentTemplate::line(2)]);
    $layout = Poppler::run($pdf, 'pdftotext', '-layout');
    $row = collect(explode("\n", $layout))->first(fn (string $line) => str_contains($line, 'Pokládka vinylové podlahy v obývacím'));

    expect(mb_strlen($name))->toBeGreaterThan(300)
        ->and(Poppler::pages($pdf))->toBe(1)
        ->and(Poppler::flat(Poppler::text($pdf)))->toContain(Poppler::flat($name))
        ->and($row)->toContain('18,5', 'm²', '349', '6 456,50')
        ->and(substr_count($layout, '6 456,50'))->toBe(2);
});

it('plátce se 3 sazbami a větou § 92e: rekapitulace i věta celé, QR čitelné', function () {
    $notice = 'Daň odvede zákazník (přenesení daňové povinnosti podle § 92e zákona o DPH).';
    $recap = [
        ['label' => null, 'vat_rate' => '21 %', 'base' => '10 000', 'vat' => '2 100', 'total' => '12 100'],
        ['label' => null, 'vat_rate' => '12 %', 'base' => '5 000', 'vat' => '600', 'total' => '5 600'],
        ['label' => null, 'vat_rate' => '10 %', 'base' => '1 000', 'vat' => '100', 'total' => '1 100'],
        ['label' => 'přenesená daňová povinnost', 'vat_rate' => null, 'base' => '7 000', 'vat' => null, 'total' => '7 000'],
    ];
    $pdf = DocumentTemplate::render('payer-net-split', DocumentTemplate::lines(12), ['recap' => $recap, 'notices' => [$notice]]);
    $pages = DocumentTemplate::pageTexts($pdf);

    expect(end($pages))->toContain('REKAPITULACE DPH', '21 % 10 000 2 100 12 100', '12 % 5 000 600 5 600', '10 % 1 000 100 1 100', 'přenesená daňová povinnost 7 000', $notice, 'Základ daně')
        ->and(Poppler::qr($pdf, count($pages)))->toBe(DocumentTemplate::SPAYD);
});

it('hotovost s mnoha položkami: bez QR, částka k úhradě na poslední straně', function () {
    $pdf = DocumentTemplate::render('cash', DocumentTemplate::lines(60));
    $pages = DocumentTemplate::pageTexts($pdf);

    expect(count($pages))->toBeGreaterThan(1)
        ->and(implode(' ', $pages))->not->toContain('QR Platba', 'Číslo účtu')
        ->and(end($pages))->toContain('Celkem k úhradě', Poppler::flat(DocumentTemplate::golden('cash')['payment']['payable']), 'Zaokrouhlení')
        ->and(Poppler::qr($pdf, count($pages)))->toBeNull();
});
