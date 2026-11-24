<?php

use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\Printing\DocumentPdf;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Documents\PdfDocuments;
use Tests\Support\Pdf\Poppler;

/*
 * PDF vystaveného dokladu ze šablony `resources/typst/document` (#1450), skutečným Typstem a poppler-utils z obrazu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | neplátce | „neplátce DPH“, bez DIČ, bez rekapitulace |
 * | plátce | DIČ, DUZP, rekapitulace, „daňový doklad“ |
 * | § 92e | věta o přenesení; bez řádků „Základ daně“ a DPH v součtech |
 * | přiložené ISDOC | bajtově shodné s `IsdocWriter` |
 * | QR v PDF | přečte se jako řetězec `DocumentQr` |
 * | hotovost | bez QR, bez účtu a VS |
 * | tentýž doklad dvakrát | stejný otisk; PDF/A-3b; písma jen z repa |
 */

it('neplátce: „neplátce DPH“, bez DIČ a bez rekapitulace', function () {
    $text = Poppler::flat(Poppler::text(PdfDocuments::pdf(...PdfDocuments::issue(false, PdfDocuments::input('non-payer', 2), false))));

    expect($text)->toContain('Faktura', 'daňový doklad není · neplátce DPH', 'Není plátce DPH', 'Dodavatel není plátcem DPH.')
        ->not->toContain('DIČ', 'REKAPITULACE', 'Základ daně');
});

it('plátce: DIČ, DUZP, rekapitulace a „daňový doklad“', function () {
    $text = Poppler::flat(Poppler::text(PdfDocuments::pdf(...PdfDocuments::issue(true, PdfDocuments::input('payer-net-split', 2, ['standard', 'reduced'])))));

    expect($text)->toContain('Faktura – daňový doklad', 'DIČ CZ12345678', 'DIČ CZ08812349', 'Datum uskut. plnění', '5. 11. 2026', 'REKAPITULACE DPH', '21 %', '12 %', 'Základ daně')
        ->not->toContain('neplátce');
});

it('§ 92e: věta o přenesení a bez řádků základu a DPH v součtech', function () {
    $text = Poppler::flat(Poppler::text(PdfDocuments::pdf(...PdfDocuments::issue(true, PdfDocuments::input('reverse-charge-92e', 2)))));

    expect($text)->toContain('Daň odvede zákazník (přenesení daňové povinnosti podle § 92e zákona o DPH).', 'přenesená daňová povinnost')
        ->not->toContain('Základ daně', ' 0 %');
});

it('přiložené ISDOC je bajtově shodné s IsdocWriter', function () {
    [$company, $document] = PdfDocuments::issue(true, PdfDocuments::input('payer-net-split', 2));
    $pdf = PdfDocuments::pdf($company, $document);

    expect(Poppler::run($pdf, 'pdfdetach', '-list'))->toContain('attachments/2026000001.isdoc')
        ->and(Poppler::run($pdf, 'pdfdetach', '-save', '1', '-o', 'saved'))->toBe(CompanyContext::run($company->id, fn () => IsdocWriter::write($document)));
});

it('QR v PDF se přečte jako řetězec QR Platby dokladu', function () {
    [$company, $document] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 2), false);

    expect(Poppler::qr(PdfDocuments::pdf($company, $document), 1))->toBe(CompanyContext::run($company->id, fn () => DocumentQr::of($document)))
        ->not->toBeNull();
});

it('hotovost: bez QR, bez účtu a VS', function () {
    $pdf = PdfDocuments::pdf(...PdfDocuments::issue(false, PdfDocuments::input('cash', 2), false));

    expect(Poppler::qr($pdf, 1))->toBeNull()
        ->and(Poppler::flat(Poppler::text($pdf)))->toContain('hotově', 'Celkem k úhradě')
        ->not->toContain('QR Platba', 'Číslo účtu', 'Variabilní symbol');
});

it('tentýž doklad dá dvakrát stejné PDF/A-3b s písmy jen z repa a časem vystavení', function () {
    [$company, $document] = PdfDocuments::issue(true, PdfDocuments::input('payer-net-split', 2));
    $pdf = PdfDocuments::pdf($company, $document);

    expect(hash('sha256', PdfDocuments::pdf($company, $document)))->toBe(hash('sha256', $pdf))
        ->and(Poppler::run($pdf, 'pdfinfo', '-meta'))->toContain('<pdfaid:part>3</pdfaid:part>', '<pdfaid:conformance>B</pdfaid:conformance>')
        ->and(Poppler::run($pdf, 'pdffonts'))->toContain('BricolageGrotesque', 'PlusJakartaSans')->not->toContain('Libertinus', 'DejaVu', 'NewCM')
        ->and(CompanyContext::run($company->id, fn () => DocumentPdf::source($document))->createdAt->getTimestamp())->toBe($document->issued_at?->getTimestamp());
});
