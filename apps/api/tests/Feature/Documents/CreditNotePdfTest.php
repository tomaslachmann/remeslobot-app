<?php

use App\Domain\Documents\Printing\Typeset;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\PdfDocuments;
use Tests\Support\Pdf\DocumentTemplate;
use Tests\Support\Pdf\Poppler;

/*
 * PDF dobropisu (#1451): šablona dokladu se podle typu nevětví, blok opravy a titul dodává `PrintedDocument`
 * a modul typu. Skutečné doklady, skutečný Typst a poppler-utils.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dobropis neplátce i plátce | titul, „Opravuje fakturu č. … ze dne …“, důvod opravy, záporné částky s „−“ |
 * | dobropis | „Částka dobropisu“ místo „Celkem k úhradě“; bez QR, účtu a VS; způsob úhrady a data zůstávají |
 * | vložené ISDOC | nese odkaz na původní fakturu |
 * | důvod opravy o 1 000 znacích | celý v PDF, zalomený, před tabulkou položek |
 * | důvod se slovem o 120 znacích | slovo se zalomí, nic za pravým okrajem tiskové plochy |
 * | důvod se znaky Typstu a 60 konci řádků | vytiskne se doslova, každý řádek právě jednou, nic pod spodním okrajem |
 * | dobropis k faktuře s 60 položkami | víc stran, každá položka právě jednou, blok opravy na první straně |
 */

it('dobropis: titul, opravovaná faktura s datem, důvod opravy, „Částka dobropisu“ a záporné částky; bez QR, účtu a VS', function (bool $vatPayer, string $fixture, string $title) {
    [$company, $invoice] = PdfDocuments::issue($vatPayer, PdfDocuments::input($fixture, 3));
    $pdf = PdfDocuments::pdf($company, PdfDocuments::creditNote($company, $invoice));
    $text = Poppler::flat(Poppler::text($pdf));

    expect($text)->toContain($title, 'D'.DiscountedInvoices::number($company, 1), 'OPRAVA DOKLADU', 'Opravuje fakturu č. 2026000001 ze dne 5. 11. 2026', 'Důvod opravy: '.CreditNotes::REASON, 'Částka dobropisu', Typeset::MINUS)
        ->toContain('Způsob úhrady převodem', 'Datum vystavení', 'Datum uskut. plnění', 'Datum splatnosti')
        ->not->toContain('QR Platba', 'Celkem k úhradě', 'Číslo účtu', 'Variabilní symbol', '19-2000145399/0800')
        ->and(Poppler::qr($pdf, 1))->toBeNull();
})->with([
    'neplátce' => [false, 'non-payer', 'Dobropis'],
    'plátce' => [true, 'payer-net-split', 'Dobropis – opravný daňový doklad'],
]);

it('vložené ISDOC dobropisu nese odkaz na opravovanou fakturu', function () {
    [$company, $invoice] = PdfDocuments::issue(true, PdfDocuments::input('payer-net-split', 2));
    $pdf = PdfDocuments::pdf($company, PdfDocuments::creditNote($company, $invoice));
    $isdoc = simplexml_load_string(Poppler::run($pdf, 'pdfdetach', '-save', '1', '-o', 'saved'));

    expect(Poppler::run($pdf, 'pdfdetach', '-list'))->toContain('attachments/D'.DiscountedInvoices::number($company, 1).'.isdoc')
        ->and((string) $isdoc->OriginalDocumentReferences->OriginalDocumentReference->ID)->toBe('2026000001')
        ->and((string) $isdoc->OriginalDocumentReferences->OriginalDocumentReference->IssueDate)->toBe('2026-11-05');
});

it('důvod opravy o 1 000 znacích se zalomí celý před tabulkou položek', function () {
    $reason = mb_substr(str_repeat('Účtováno o hodinu práce víc, než bylo dohodnuto na místě. ', 20), 0, 1000);
    [$company, $invoice] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 2), false);
    $pdf = PdfDocuments::pdf($company, PdfDocuments::creditNote($company, $invoice, reason: $reason));
    $text = Poppler::flat(Poppler::text($pdf));

    expect(mb_strlen($reason))->toBe(1000)
        ->and($text)->toContain('Důvod opravy: '.Poppler::flat($reason))
        ->and(strpos($text, 'POLOŽKA'))->toBeGreaterThan(strpos($text, 'Důvod opravy'))
        ->and(substr_count($text, 'Částka dobropisu'))->toBe(1);
});

it('dobropis k faktuře s 60 položkami se stránkuje jako faktura', function () {
    [$company, $invoice] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 60));
    $pdf = PdfDocuments::pdf($company, PdfDocuments::creditNote($company, $invoice));
    $pages = array_map(fn (int $page) => Poppler::flat(Poppler::text($pdf, $page)), range(1, Poppler::pages($pdf)));
    $text = implode(' ', $pages);

    expect(count($pages))->toBeGreaterThan(1)
        ->and($pages[0])->toContain('Opravuje fakturu č. 2026000001')
        ->and(array_map(fn (int $i) => substr_count($text, "({$i})"), range(1, 60)))->each->toBe(1)
        ->and(array_map(fn (string $page) => str_contains($page, 'Dobropis · D'.DiscountedInvoices::number($company, 1)), array_slice($pages, 1)))->each->toBeTrue()
        ->and(end($pages))->toContain('Částka dobropisu');
});

it('slovo v důvodu opravy širší než strana se zalomí a nepřeteče za pravý okraj', function () {
    $word = str_repeat('reklamace', 14).'konec';
    $reason = 'Viz https://www.example.cz/reklamace/'.$word.' a fotky.';
    [$company, $invoice] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 2), false);
    $pdf = PdfDocuments::pdf($company, PdfDocuments::creditNote($company, $invoice, reason: $reason));
    // Kousky dlouhého slova po zalomení (bez mezer nulové šířky).
    $pieces = array_filter(Poppler::words($pdf, 1), fn (array $piece) => mb_strlen($text = str_replace("\u{200B}", '', $piece['text'])) > 3 && str_contains($word, $text));

    expect(mb_strlen($word))->toBe(131)
        ->and(str_replace(' ', '', Poppler::flat(Poppler::text($pdf))))->toContain(str_replace(' ', '', $reason))
        ->and(count($pieces))->toBeGreaterThan(1)
        ->and(array_filter($pieces, fn (array $piece) => $piece['xMax'] > 595 - 50 + 1))->toBe([]);
});

it('důvod opravy se znaky Typstu a konci řádků se vytiskne doslova a nic nezmizí', function () {
    $raw = '#panic("x") #read("data.json") $x^2$ *tučně* _kurzíva_ \\ <tag> @ref "uvozovky" \'apostrof\'';
    $reason = $raw."\n".implode("\n", array_map(fn (int $i) => sprintf('řádek %02d', $i), range(1, 60)));
    [$company, $invoice] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 2), false);
    $pdf = PdfDocuments::pdf($company, PdfDocuments::creditNote($company, $invoice, reason: $reason));
    $text = Poppler::flat(Poppler::text($pdf));

    expect($text)->toContain(Poppler::flat($raw))
        ->and(array_map(fn (int $i) => substr_count($text, sprintf('řádek %02d', $i)), range(1, 60)))->each->toBe(1)
        ->and(DocumentTemplate::belowPrintArea($pdf))->toBe([]);
});
