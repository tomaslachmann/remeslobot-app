<?php

use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\Printing\PrintedDocument;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\File;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\PdfDocuments;
use Tests\Support\Pdf\Poppler;

/*
 * Vzorky PDF dokladů pro zakladatele (#1450): skutečné doklady vystavené přes golden harness, smyšlená data.
 * `PDF_SAMPLES=1 vendor/bin/pest tests/Feature/Documents/DocumentPdfSamplesTest.php` zapíše do
 * `storage/app/pdf-samples/` (mimo git) PDF a tabulku `qr-kontrola.md`: co má banka po načtení QR Platby
 * vyplnit (účet, částka, VS, splatnost, zpráva) pro ruční kontrolu ve třech bankovních aplikacích. Bez proměnné se přeskočí.
 */

it('vzorky PDF dokladů do storage/app/pdf-samples', function () {
    // Částka k úhradě 9 999 999,99 Kč: blok částky jde pod rámeček QR (review #1469).
    $large = PdfDocuments::input('non-payer', 1);
    $large['lines'][0] = [...$large['lines'][0], 'description' => 'Rekonstrukce rodinného domu na klíč', 'unit' => 'lump_sum', 'quantity' => '1.000', 'unit_price' => 999_999_999];
    // Údaj o zápisu v rejstříku u dodavatele (#1454), věta z designu sekce 19.
    $company = GoldenDocuments::company(false);
    CompanyActions::run($company, new RunStatement('update companies set registry_entry = ? where id = ?', ['Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6', $company->id]));
    $draft = DocumentDrafts::create($company);
    GoldenDocuments::billedBuyer($company, $draft, false);
    $registered = [$company, GoldenDocuments::issue($company, $draft, PdfDocuments::input('non-payer', 3))];
    $samples = [
        'neplatce-jedna-strana' => PdfDocuments::issue(false, PdfDocuments::input('non-payer', 3), false),
        'platce-dve-sazby' => PdfDocuments::issue(true, PdfDocuments::input('payer-net-split', 3, ['standard', 'reduced'])),
        'paragraf-92e-bez-radku-dph' => PdfDocuments::issue(true, PdfDocuments::input('reverse-charge-92e', 4)),
        'hotovost-bez-qr' => PdfDocuments::issue(false, PdfDocuments::input('cash', 4), false),
        'neplatce-60-polozek' => PdfDocuments::issue(false, PdfDocuments::input('non-payer', 60)),
        'hranice-soucty-na-dalsi-strane' => PdfDocuments::issue(false, PdfDocuments::input('non-payer', PdfDocuments::boundary(false, 'non-payer'))),
        'velka-castka-pod-qr' => PdfDocuments::issue(false, $large, false),
        'neplatce-se-zapisem-v-rejstriku' => $registered,
    ];
    $dir = storage_path('app/pdf-samples');
    File::ensureDirectoryExists($dir);
    $table = ['| Vzorek | Strany | Účet | Částka | VS | Splatnost | Zpráva | QR Platba (SPD) |', '|---|---|---|---|---|---|---|---|'];
    foreach ($samples as $name => [$company, $document]) {
        $pdf = PdfDocuments::pdf($company, $document);
        File::put("{$dir}/{$name}.pdf", $pdf);
        [$qr, $printed] = CompanyContext::run($company->id, fn () => [DocumentQr::of($document), PrintedDocument::of($document)]);
        $table[] = $qr === null
            ? sprintf('| %s.pdf | %d | bez QR | | | | | |', $name, Poppler::pages($pdf))
            : sprintf('| %s.pdf | %d | %s | %s | %s | %s | %s | `%s` |', $name, Poppler::pages($pdf), $printed['payment']['account'], Poppler::flat($printed['payment']['payable']),
                $printed['payment']['variable_symbol'], Poppler::flat($printed['dates']['due']), $printed['number'], $qr);
    }
    File::put("{$dir}/qr-kontrola.md", implode("\n", $table)."\n");

    expect(Poppler::pages(PdfDocuments::pdf(...$samples['hranice-soucty-na-dalsi-strane'])))->toBe(2);
})->skip(fn () => env('PDF_SAMPLES') !== '1', 'Ukázky PDF jen s PDF_SAMPLES=1.');

it('vzorky PDF dobropisů do storage/app/pdf-samples', function () {
    [$payer, $payerInvoice] = PdfDocuments::issue(true, PdfDocuments::input('payer-net-split', 3, ['standard', 'reduced']));
    [$nonPayer, $nonPayerInvoice] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 3), false);
    [$partial, $partialInvoice] = PdfDocuments::issue(false, CreditNotes::INVOICE, false);
    [$long, $longInvoice] = PdfDocuments::issue(false, PdfDocuments::input('non-payer', 2), false);
    $reason = trim(str_repeat('Zákazník reklamoval část pokládky v předsíni, kterou jsme po dohodě nedokončili a neúčtujeme ji. ', 10));
    $samples = [
        'dobropis-platce' => [$payer, PdfDocuments::creditNote($payer, $payerInvoice)],
        'dobropis-neplatce' => [$nonPayer, PdfDocuments::creditNote($nonPayer, $nonPayerInvoice)],
        'dobropis-castecny' => [$partial, PdfDocuments::creditNote($partial, $partialInvoice, [CreditNotes::quantity(2, '1')], -65000)],
        'dobropis-dlouhy-duvod' => [$long, PdfDocuments::creditNote($long, $longInvoice, reason: $reason)],
    ];
    File::ensureDirectoryExists(storage_path('app/pdf-samples'));
    foreach ($samples as $name => [$company, $document]) {
        File::put(storage_path("app/pdf-samples/{$name}.pdf"), PdfDocuments::pdf($company, $document));
    }

    expect(File::exists(storage_path('app/pdf-samples/dobropis-castecny.pdf')))->toBeTrue();
})->skip(fn () => env('PDF_SAMPLES') !== '1', 'Ukázky PDF jen s PDF_SAMPLES=1.');
