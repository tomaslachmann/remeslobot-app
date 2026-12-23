<?php

use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\Typst\TypstRenderer;
use App\Domain\Papers\Content\Blocks\PaperBlockTypes;
use App\Domain\Papers\Content\PaperContent;
use Tests\Support\Pdf\Poppler;

/*
 * Šablona dokumentu `resources/typst/paper` se skutečným Typstem (#2286). Zdroj skládá `PaperPdf` (`PaperPdfTest`), tady je
 * napsaný ručně, aby šlo tisknout bez databáze.
 */

/** @param  list<array{type: string, slots: array<string, mixed>}>  $blocks */
function paperSource(array $blocks, array $with = [], array $attachments = []): PdfSource
{
    $party = fn (string $name): array => ['name' => $name, 'street' => 'Dlouhá 12', 'city' => '110 00 Praha', 'country' => null, 'ico' => '12345678', 'dic' => null];

    return new PdfSource(resource_path('typst/paper'), [
        'title' => 'Záruční list', 'date' => '12. 12. 2026', 'company' => $party('Hájek podlahy'), 'customer' => $party('Jana Nováková'),
        'blocks' => $blocks, 'images' => [], 'signatures' => [], ...$with,
    ], $attachments, new DateTimeImmutable('2026-12-12 15:30:00'));
}

it('každý druh bloku má svou šablonu a vytiskne se v pořadí, i se stranami a místem na podpis', function () {
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    $blocks = [
        ['type' => 'heading', 'slots' => ['text' => 'Rozsah záruky', 'level' => 1]],
        ['type' => 'heading', 'slots' => ['text' => 'Obklad', 'level' => 3]],
        ['type' => 'paragraph', 'slots' => ['text' => "Na práci je záruka 24 měsíců.\nPlatí od předání."]],
        ['type' => 'list', 'slots' => ['items' => ['obklad', 'spáry'], 'ordered' => false]],
        ['type' => 'list', 'slots' => ['items' => ['nahlásit vadu', 'domluvit termín'], 'ordered' => true]],
        ['type' => 'table', 'slots' => ['columns' => ['Materiál', 'Počet'], 'rows' => [['Dlažba', '12 m²'], ['Lepidlo', '']]]],
        ['type' => 'photos', 'slots' => ['file_ids' => ['a', 'b']]],
    ];
    $names = array_values(array_unique(array_column($blocks, 'type')));

    $pdf = app(TypstRenderer::class)->render(paperSource($blocks, [
        'images' => ['a' => ['file' => 'photo-01.png', 'note' => null], 'b' => ['file' => null, 'note' => 'Fotku č. 2 se nepodařilo vložit do PDF.']],
        'signatures' => [['caption' => 'Podpis zhotovitele', 'name' => 'Hájek podlahy'], ['caption' => 'Podpis zákazníka', 'name' => 'Jana Nováková']],
    ], ['photo-01.png' => $png]));

    // Nový druh bloku bez šablony nesmí projít: musí přibýt i do bloků výše.
    expect($names)->toEqualCanonicalizing(app(PaperBlockTypes::class)->names());
    $text = Poppler::flat(Poppler::text($pdf));
    $position = 0;
    foreach (['Záruční list', 'ZHOTOVITEL', 'Rozsah záruky', 'Obklad', 'Na práci je záruka 24 měsíců.', 'Platí od předání.', '• obklad', '• spáry',
        '1. nahlásit vadu', '2. domluvit termín', 'MATERIÁL', 'Dlažba', '12 m²', 'Lepidlo', 'Fotku č. 2', 'PODPIS ZHOTOVITELE'] as $expected) {
        $found = mb_strpos($text, $expected, $position);
        expect($found)->not->toBeFalse("Chybí nebo je mimo pořadí: {$expected}");
        $position = (int) $found;
    }
    expect($text)->toContain('12. 12. 2026', 'ZÁKAZNÍK', 'Jana Nováková', 'IČO 12345678', 'PODPIS ZÁKAZNÍKA')
        ->and(Poppler::run($pdf, 'pdfimages', '-list'))->toContain('image')
        ->and(Poppler::run($pdf, 'pdfinfo'))->toContain('Záruční list');
});

it('dlouhá tabulka jde přes strany s opakovaným záhlavím a nic z ní nezmizí; dokument bez podpisu místo na podpis nemá', function () {
    $rows = array_map(fn (int $row): array => ["Položka {$row}", "{$row} ks"], range(1, 120));

    $pdf = app(TypstRenderer::class)->render(paperSource([['type' => 'table', 'slots' => ['columns' => ['Materiál', 'Počet'], 'rows' => $rows]]]));

    $text = Poppler::flat(Poppler::text($pdf));
    expect(Poppler::pages($pdf))->toBeGreaterThan(1)
        ->and(substr_count($text, 'MATERIÁL'))->toBe(Poppler::pages($pdf))
        ->and($text)->toContain('Položka 1 ', 'Položka 60 ', 'Položka 120 ')->not->toContain('PODPIS');
});

it('největší povolený dokument se stihne vykreslit v limitu renderu', function () {
    $paragraph = trim(str_repeat('Na práci je záruka 24 měsíců od předání díla. ', 217));
    $row = array_fill(0, 12, 'Dlažba matná 60 × 60');
    $blocks = [
        ['type' => 'table', 'slots' => ['columns' => array_fill(0, 12, 'Sloupec'), 'rows' => array_fill(0, 500, $row)]],
        ...array_fill(0, 8, ['type' => 'paragraph', 'slots' => ['text' => $paragraph]]),
    ];
    // Mez délky ({@see PaperContent::MAX_LENGTH}) skoro celá, tabulka na maximu řádků i sloupců.
    expect(500 * 12 * mb_strlen($row[0]) + 8 * mb_strlen($paragraph))->toBeGreaterThan(PaperContent::MAX_LENGTH * 0.95)->toBeLessThanOrEqual(PaperContent::MAX_LENGTH);

    // Limit `documents.pdf.typst.timeout` hlídá sám renderer.
    expect(Poppler::pages(app(TypstRenderer::class)->render(paperSource($blocks))))->toBeGreaterThan(20);
});

it('text delší než sloupec nepřeteče přes okraj stránky', function () {
    $word = str_repeat('https-dlouhy-odkaz-', 12);
    $columns = array_map(fn (int $column): string => "Nejdelšísloupec{$column}", range(1, 12));

    $pdf = app(TypstRenderer::class)->render(paperSource([
        ['type' => 'heading', 'slots' => ['text' => $word, 'level' => 1]],
        ['type' => 'paragraph', 'slots' => ['text' => $word]],
        ['type' => 'list', 'slots' => ['items' => [$word], 'ordered' => false]],
        ['type' => 'table', 'slots' => ['columns' => $columns, 'rows' => [array_fill(0, 12, 'velmidlouhéslovo')]]],
    ], ['title' => $word]));

    foreach (range(1, Poppler::pages($pdf)) as $page) {
        expect(max(array_column(Poppler::words($pdf, $page), 'xMax')))->toBeLessThanOrEqual(546.0);
    }
});

it('znak, který písmo dokumentu nemá, tisk neshodí: zaškrtávátko má podobný znak, ostatní otazník', function () {
    $pdf = app(TypstRenderer::class)->render(paperSource([
        ['type' => 'paragraph', 'slots' => ['text' => "Hotovo ✓\u{FE0F} a 🙂 dál"]],
        ['type' => 'list', 'slots' => ['items' => ['☐ zbývá', "Dlaz\u{030C}ba"], 'ordered' => false]],
        ['type' => 'table', 'slots' => ['columns' => ['✅ stav'], 'rows' => [["10\u{202F}000\u{2011}1"]]]],
    ], ['title' => 'Záruka 👍🏽']));

    expect(Poppler::flat(Poppler::text($pdf)))->toContain('Záruka ?', 'Hotovo √ a ? dál', '□ zbývá', 'Dlažba', '√ STAV', '000-1');
});

it('znak mikro v záhlaví tabulky zůstane malý, i když písmo jeho velkou podobu má, a znak bez velké podoby PDF nezastaví', function () {
    $pdf = app(TypstRenderer::class)->render(paperSource([
        ['type' => 'table', 'slots' => ['columns' => ["Tloušťka \u{B5}m", "Fólie \u{3BC}m", 'Značka ɤ'], 'rows' => [['120', '200', '1']]]],
    ]));

    // Velké řecké mí vypadá jako M, z mikrometrů by v PDF byly „MM“. Znak ɤ písma mají, jeho velkou podobu ne.
    expect(Poppler::flat(Poppler::text($pdf)))->toContain("TLOUŠŤKA \u{B5}M", "FÓLIE \u{B5}M", 'ZNAČKA ɤ');
});

it('dokument s azbukou se vytiskne čitelně ve všech textových blocích, u stran i v místě na podpis', function () {
    $name = 'Наталія Ґалаґан-Їжакевич';
    $pdf = app(TypstRenderer::class)->render(paperSource([
        ['type' => 'heading', 'slots' => ['text' => 'Гарантія на плитку', 'level' => 1]],
        ['type' => 'paragraph', 'slots' => ['text' => 'Укладання плитки у ванній, п’ять днів']],
        ['type' => 'list', 'slots' => ['items' => ['шви та ґрунт'], 'ordered' => false]],
        ['type' => 'table', 'slots' => ['columns' => ['Матеріал'], 'rows' => [['Клей їдкий']]]],
    ], [
        'title' => 'Гарантійний лист',
        'customer' => ['name' => $name, 'street' => 'Dlouhá 12', 'city' => '110 00 Praha', 'country' => null, 'ico' => null, 'dic' => null],
        'signatures' => [['caption' => 'Podpis zákazníka', 'name' => $name]],
    ]));

    $text = Poppler::flat(Poppler::text($pdf));
    expect($text)->toContain('Гарантійний лист', 'Гарантія на плитку', 'Укладання плитки у ванній, п’ять днів', 'шви та ґрунт', 'МАТЕРІАЛ', 'Клей їдкий')
        ->not->toContain('?')
        ->and(substr_count($text, $name))->toBe(2);
});
