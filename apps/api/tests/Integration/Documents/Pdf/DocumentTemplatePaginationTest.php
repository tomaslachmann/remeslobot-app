<?php

use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\PdfSource;
use Tests\Support\Pdf\Poppler;

/*
 * Stránkování šablony dokladu `resources/typst/document` (#1450, požadavek zakladatele v komentáři ticketu),
 * skutečným Typstem a poppler-utils. Data mají tvar `PrintedDocument` z golden tisku (#1449) s vlastními položkami.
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

beforeEach(function () {
    $this->spayd = 'SPD*1.0*ACC:CZ6508000000192000145399*AM:6456.50*CC:CZK*DT:20261119*MSG:2026000001*X-VS:2026000001';
    $golden = json_decode((string) file_get_contents(base_path('tests/Fixtures/Printing/printed-documents.json')), true, flags: JSON_THROW_ON_ERROR);
    $this->golden = $golden;
    $this->line = fn (int $i, ?string $name = null): array => [
        'name' => $name ?? sprintf('Položka %03d pokládka podlahy', $i), 'quantity' => '18,5', 'unit' => 'm²', 'unit_price' => '349',
        'unit_price_net' => '349', 'vat_rate' => '21 %', 'amount' => '6 456,50', 'base' => '6 456,50', 'vat' => '1 355,87', 'total' => '7 812,37',
    ];
    $this->lines = fn (int $count): array => array_map(fn (int $i) => ($this->line)($i), range(1, $count));
    $this->render = fn (string $fixture, array $lines, array $data = []): string => app(PdfRenderers::class)->get('typst')->render(new PdfSource(
        resource_path('typst/document'),
        [...$golden[$fixture], 'lines' => $lines, 'qr' => $fixture === 'cash' ? null : QrImage::svg($this->spayd), 'isdoc' => 'doklad.isdoc', ...$data],
        ['doklad.isdoc' => '<Invoice/>'],
        new DateTimeImmutable('@1762333200'),
    ));
    // Strany PDF jako text bez rozdílu mezer.
    $this->pageTexts = fn (string $pdf): array => array_map(fn (int $page) => Poppler::flat(Poppler::text($pdf, $page)), range(1, Poppler::pages($pdf)));
});

it('1 položka: jedna strana, QR a částka pod tabulkou', function () {
    $pdf = ($this->render)('non-payer', ($this->lines)(1));
    [$page] = ($this->pageTexts)($pdf);

    expect(Poppler::pages($pdf))->toBe(1)
        ->and(strpos($page, 'Celkem k úhradě'))->toBeGreaterThan(strpos($page, 'Položka 001'))
        ->and(Poppler::qr($pdf, 1))->toBe($this->spayd);
});

it('tabulka končí těsně před koncem strany: blok součtů a platby přejde celý s poslední položkou', function () {
    [$low, $high] = [1, 40];
    while ($low < $high) {
        $middle = intdiv($low + $high, 2);
        [$low, $high] = Poppler::pages(($this->render)('non-payer', ($this->lines)($middle))) > 1 ? [$low, $middle] : [$middle + 1, $high];
    }
    $pdf = ($this->render)('non-payer', ($this->lines)($low));
    [$first, $second] = ($this->pageTexts)($pdf);
    $last = sprintf('Položka %03d', $low);

    expect(Poppler::pages($pdf))->toBe(2)
        ->and($first)->toContain(sprintf('Položka %03d', $low - 1))->not->toContain($last, 'Celkem k úhradě', 'QR Platba')
        ->and($second)->toContain('Faktura · 2026000001', 'POLOŽKA', $last, 'Celkem k úhradě', 'QR Platba', 'Strana 2 z 2')
        ->and(Poppler::qr($pdf, 2))->toBe($this->spayd);
});

it('víc stran: záhlaví na každé, strany sedí a každá položka je v PDF právě jednou a v pořadí', function (int $count) {
    $pdf = ($this->render)('non-payer', ($this->lines)($count));
    $pages = ($this->pageTexts)($pdf);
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
    $pdf = ($this->render)('non-payer', [($this->line)(1, $name), ($this->line)(2)]);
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
    $pdf = ($this->render)('payer-net-split', ($this->lines)(12), ['recap' => $recap, 'notices' => [$notice]]);
    $pages = ($this->pageTexts)($pdf);

    expect(end($pages))->toContain('REKAPITULACE DPH', '21 % 10 000 2 100 12 100', '12 % 5 000 600 5 600', '10 % 1 000 100 1 100', 'přenesená daňová povinnost 7 000', $notice, 'Základ daně')
        ->and(Poppler::qr($pdf, count($pages)))->toBe($this->spayd);
});

it('hotovost s mnoha položkami: bez QR, částka k úhradě na poslední straně', function () {
    $pdf = ($this->render)('cash', ($this->lines)(60));
    $pages = ($this->pageTexts)($pdf);

    expect(count($pages))->toBeGreaterThan(1)
        ->and(implode(' ', $pages))->not->toContain('QR Platba', 'Číslo účtu')
        ->and(end($pages))->toContain('Celkem k úhradě', Poppler::flat($this->golden['cash']['payment']['payable']), 'Zaokrouhlení')
        ->and(Poppler::qr($pdf, count($pages)))->toBeNull();
});
