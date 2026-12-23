<?php

use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\Typst\FontCoverage;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Tests\Support\Pdf\DocumentTemplate;
use Tests\Support\Pdf\Poppler;

/*
 * Znak, který písma PDF nemají (oprava chyby nalezené v review #2329): faktura, nabídka i předávací protokol se vytisknou
 * skutečným Typstem jako PDF/A-3b. Data jsou napsaná ručně, aby šlo tisknout bez databáze.
 *
 * | Text dat | V PDF |
 * |---|---|
 * | fajfka, zaškrtávátko, křížek | podobný znak, který písmo má (√, □, ×) |
 * | azbuka (ukrajinská i ruská) | beze změny, záložním písmem Noto Sans ve stejné tučnosti |
 * | emotikona a jiný znak, který písmo nemá | otazník za každý znak |
 * | neviditelný znak, odstín emotikony, samostatná diakritika | nic, písmeno s diakritikou se složí |
 * | běžná čeština, uvozovky, pomlčka, €, m² | beze změny |
 * | příloha (ISDOC) a QR Platba | beze změny |
 */

const UKRAINIAN_CUSTOMER = 'Наталія Ґалаґан-Їжакевич';
const UKRAINIAN_TEXT = 'Укладання плитки у ванній, п’ять днів';

/** Strana dokumentu ve tvaru `PrintedParty`. */
function printableParty(string $name): array
{
    return ['name' => $name, 'street' => 'Dlouhá 12', 'city' => '110 00 Praha', 'country' => null, 'ico' => '12345678', 'dic' => null];
}

/** Tři tištěné dokumenty se zákazníkem `$customer` a textem `$text` (položka, u protokolu předaná práce a výhrady). */
function printablePdf(string $document, string $customer, string $text): string
{
    if ($document === 'document') {
        return DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, $text)], ['buyer' => printableParty($customer)]);
    }
    // Platné PNG 1 × 1 (`FileFixtures::png` má poškozené CRC, které Typst nedekóduje).
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    [$data, $attachments] = match ($document) {
        'quote' => [[
            'title' => 'Nabídka', 'job' => 'Koupelna', 'number' => '1', 'vat_payer' => false,
            'supplier' => [...printableParty('Hájek podlahy'), 'vat_status' => null, 'registry' => null], 'customer' => printableParty($customer),
            'dates' => ['sent' => '12. 12. 2026', 'valid_until' => null], 'lines' => [DocumentTemplate::line(1, $text)],
            'sums' => ['base' => null, 'vat' => null, 'total' => null, 'cash_rounding' => null, 'payable' => '7 000 Kč'],
            'notices' => [], 'total_label' => 'Cena nabídky',
        ], []],
        'handover' => [[
            'title' => 'Předávací protokol', 'job' => 'Koupelna', 'company' => printableParty('Hájek podlahy'), 'customer' => printableParty($customer),
            'signed' => '12. 12. 2026', 'work' => $text, 'reservations' => $text, 'photos' => [], 'photo_notes' => [], 'signature' => 'signature.png',
        ], ['signature.png' => $png]],
    };

    return app(PdfRenderers::class)->get('typst')->render(new PdfSource(resource_path('typst/'.$document), $data, $attachments, new DateTimeImmutable('@1764000000')));
}

dataset('printed documents', ['faktura' => ['document'], 'nabídka' => ['quote'], 'předávací protokol' => ['handover']]);

it('emotikona PDF nezastaví: podobný znak, nebo otazník', function (string $document) {
    $pdf = printablePdf($document, 'Jana 👍🏽', "Hotovo ✓\u{FE0F}, ☐ zbývá, ❌ ne, 🙂 dál");

    expect(Poppler::flat(Poppler::text($pdf)))->toContain('Jana ?', 'Hotovo √, □ zbývá, × ne, ? dál')->not->toContain('??')
        ->and(Poppler::run($pdf, 'pdfinfo', '-meta'))->toContain('<pdfaid:part>3</pdfaid:part>', '<pdfaid:conformance>B</pdfaid:conformance>');
})->with('printed documents');

it('běžná čeština se tiskne beze změny', function (string $document) {
    $czech = 'Příliš žluťoučký kůň úpěl ďábelské ódy – „ĚŠČŘŽÝÁÍÉÚŮĎŤŇ“ 18,5 m² × 2, 50 % = 100 € & #1';
    $text = Poppler::flat(Poppler::text(printablePdf($document, 'Žofie Nováčková', $czech)));

    expect($text)->toContain('Žofie Nováčková', $czech)->not->toContain('?');
})->with('printed documents');

it('čeština a znaky hlavních písem se záložním písmem netisknou', function (string $document) {
    $pdf = printablePdf($document, 'Žofie Nováčková', 'Příliš žluťoučký kůň úpěl ďábelské ódy – „ĚŠČŘŽÝÁÍÉÚŮĎŤŇ“ 18,5 m² × 2 = 100 € □ √');

    expect(Poppler::run($pdf, 'pdffonts'))->toContain('PlusJakartaSans', 'BricolageGrotesque')->not->toContain('NotoSans');
})->with('printed documents');

it('ukrajinské jméno a položka jsou v PDF čitelné, tučně i běžně, a PDF zůstane PDF/A-3b', function (string $document) {
    $pdf = printablePdf($document, UKRAINIAN_CUSTOMER, UKRAINIAN_TEXT);

    expect(Poppler::flat(Poppler::text($pdf)))->toContain(UKRAINIAN_CUSTOMER, UKRAINIAN_TEXT)->not->toContain('?')
        ->and(Poppler::run($pdf, 'pdfinfo', '-meta'))->toContain('<pdfaid:part>3</pdfaid:part>', '<pdfaid:conformance>B</pdfaid:conformance>')
        // Každá tučnost proměnného písma je v PDF vložená zvlášť: tučné jméno a běžný text.
        ->and(substr_count(Poppler::run($pdf, 'pdffonts'), 'NotoSans'))->toBeGreaterThanOrEqual(2);
})->with('printed documents');

it('celá ukrajinská a ruská abeceda se vytiskne i nadpisovým písmem', function () {
    $alphabet = ['АБВГҐДЕ', 'ЄЖЗИІЇЙ', 'КЛМНОПР', 'СТУФХЦЧ', 'ШЩЬЮЯЁЪЫЭ', 'абвгґде', 'єжзиіїй', 'клмнопр', 'стуфхцч', 'шщьюяёъыэ'];
    $line = implode(' ', $alphabet);
    $text = Poppler::text(DocumentTemplate::render('non-payer', [DocumentTemplate::line(1, $line)], ['title' => $line]));

    foreach ($alphabet as $letters) {
        // Jednou v nadpisu, jednou v položce.
        expect(substr_count($text, $letters))->toBe(2, $letters);
    }
});

it('neviditelné znaky zmizí, diakritika se složí a zvláštní mezery, spojovník a konce řádků mají běžnou podobu', function () {
    $text = "Dlaz\u{30C}\u{200D}ba 10\u{202F}000\u{2011}1\tkus\r\nDruhý\u{2028}třetí\u{7}";

    expect(Poppler::flat(Poppler::text(printablePdf('handover', 'Jana Nováková', $text))))->toContain('Dlažba 10 000-1 kus Druhý třetí')->not->toContain('?');
});

it('náhrada je jen v tištěném textu: ISDOC a QR Platba zůstanou, jak přišly', function () {
    $isdoc = '<Invoice>Іван 🙂 ✓</Invoice>';
    $template = resource_path('typst/document');
    $data = [...DocumentTemplate::golden('non-payer'), 'lines' => [DocumentTemplate::line(1, 'Іван 🙂')], 'qr' => QrImage::svg(DocumentTemplate::SPAYD), 'isdoc' => 'doklad.isdoc'];
    $pdf = app(PdfRenderers::class)->get('typst')->render(new PdfSource($template, $data, ['doklad.isdoc' => $isdoc], new DateTimeImmutable('@1764000000')));

    expect(Poppler::run($pdf, 'pdfdetach', '-save', '1', '-o', 'saved'))->toBe($isdoc)
        ->and(Poppler::qr($pdf, 1))->toBe(DocumentTemplate::SPAYD);
});

it('každý znak, který písma podle své tabulky mají, PDF opravdu vytiskne', function () {
    preg_match_all('/\\\\x\{([0-9A-F]+)\}-\\\\x\{([0-9A-F]+)\}/', FontCoverage::characterClass(Config::string('documents.pdf.typst.fonts')), $ranges, PREG_SET_ORDER);
    $characters = array_merge(...array_map(fn (array $range): array => array_map(mb_chr(...), range((int) hexdec($range[1]), (int) hexdec($range[2]))), $ranges));

    expect(count($characters))->toBeGreaterThan(3000)
        ->and($characters)->toContain('ř', 'Ů', '€', '„', '–', '√', '□', '×', 'я', 'ї', 'Ґ')->not->toContain('✓', '☐', '🙂')
        ->and(Poppler::text(printablePdf('handover', 'Jana Nováková', implode(' ', $characters))))->toContain('ř', '€', '√');
});

it('co jde vytisknout, určují písma ve složce, ne seznam v šabloně', function () {
    $fonts = sys_get_temp_dir().'/fonts-'.bin2hex(random_bytes(4));
    File::copyDirectory(Config::string('documents.pdf.typst.fonts').'/bricolage-grotesque', $fonts);
    try {
        // Bricolage Grotesque sama prázdný čtvereček nemá, Plus Jakarta Sans ano.
        expect(FontCoverage::characterClass($fonts))->not->toBe(FontCoverage::characterClass(Config::string('documents.pdf.typst.fonts')));
        Config::set('documents.pdf.typst.fonts', $fonts);

        expect(Poppler::flat(Poppler::text(printablePdf('handover', 'Jana Nováková', 'Hotovo □ √'))))->toContain('Hotovo ? √');
    } finally {
        File::deleteDirectory($fonts);
    }
});

it('tabulka znaků celého Unicode (formát 12) se čte také a znak bez tvaru se nepočítá', function () {
    $fonts = sys_get_temp_dir().'/fonts-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists($fonts);
    // Nejmenší soubor OpenType s jedinou tabulkou `cmap`: U+0040 bez tvaru (0), U+0041–U+0042 a U+1F642 s tvarem.
    $groups = pack('N3', 0x40, 0x42, 0).pack('N3', 0x1F642, 0x1F642, 7);
    $cmap = pack('n2', 0, 1).pack('n2N', 3, 10, 12).pack('n2N3', 12, 0, 16 + strlen($groups), 0, 2).$groups;
    File::put($fonts.'/symbols.ttf', pack('Nn4', 0x00010000, 1, 0, 0, 0).'cmap'.pack('N3', 0, 28, strlen($cmap)).$cmap);
    try {
        expect(FontCoverage::characterClass($fonts))->toBe('\x{41}-\x{42}\x{1F642}-\x{1F642}');
    } finally {
        File::deleteDirectory($fonts);
    }
});

// Ukázky pro zakladatele: `PDF_SAMPLES=1 vendor/bin/pest --filter='ukázka azbuky'` zapíše `storage/app/pdf-samples/cyrillic-*.pdf`.
it('ukázka azbuky', function (string $document) {
    $pdf = printablePdf($document, UKRAINIAN_CUSTOMER, UKRAINIAN_TEXT.' / Pokládka dlažby v koupelně, příliš žluťoučký kůň');
    File::ensureDirectoryExists(storage_path('app/pdf-samples'));
    File::put(storage_path("app/pdf-samples/cyrillic-{$document}.pdf"), $pdf);

    expect(Poppler::pages($pdf))->toBe(1);
})->with('printed documents')->skip(fn () => env('PDF_SAMPLES') !== '1', 'Ukázky PDF jen s PDF_SAMPLES=1.');
