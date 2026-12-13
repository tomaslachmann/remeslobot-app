<?php

use App\Domain\Company\Company;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Printing\Typeset;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Pdf\QuotePdf;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\File;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Jobs;
use Tests\Support\Pdf\Poppler;
use Tests\Support\People;
use Tests\Support\Quotes;

/*
 * PDF verze nabídky (#1457): šablona `resources/typst/quote` ve vzhledu faktury nad zdrojem `QuotePdf`, skutečný
 * Typst a poppler-utils. Obsah je snímek odeslané verze (nic se nepřepočítává); nabídka není daňový doklad.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nabídka neplátce | titul „Nabídka“, verze, zakázka, dodavatel a zákazník, datum odeslání, „Platí do“, položky, „Cena nabídky“ a věta o neplátci; bez QR, účtu, VS a příloh |
 * | nabídka plátce (golden „payer-net-split“) | cena bez DPH, sazba a základ v položkách, součty „Základ daně“ a „DPH“; bez věty o neplátci |
 * | firma po odeslání změní plátcovství | PDF drží snímek verze: neplátce dál „Dodavatel není plátcem DPH.“ bez DPH, plátce dál s DPH a „Cena nabídky vč. DPH“ |
 * | zakázka bez zákazníka, firma se zápisem v rejstříku | sloupec zákazníka chybí, údaj o zápisu je vytištěný |
 * | nabídka bez platnosti | řádek „Platí do“ chybí |
 * | tatáž verze podruhé | tytéž bajty |
 * | koncept, který neodešel | zdroj PDF nevznikne |
 * | nabídka o 60 položkách | víc stran, každá položka právě jednou, cena nabídky na poslední straně |
 * | všechny strany | text uvnitř bočních okrajů 50 pt |
 * | `PDF_SAMPLES=1` | vzorky PDF do `storage/app/pdf-samples` (mimo git) |
 */

/** @return array{Company, string} firma a ID nabídky, jejíž verze 1 odešla */
function quotePdfSent(bool $vatPayer, ?QuoteContent $content = null): array
{
    $company = GoldenDocuments::company($vatPayer);
    $job = Jobs::create($company, People::create($company, 'Jan Novák', '777123456'));
    $id = CompanyActions::run($company, new CreateQuote($job, $content ?? quotePdfContent()))->data['quote_id'];
    Quotes::run($company, SendQuote::direct($id, 1));

    return [$company, $id];
}

/** Nabídka na 20 m² po 350 Kč, platná 30 dní po odeslání (platnost je po dni odeslání). */
function quotePdfContent(): QuoteContent
{
    return new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', now()->addDays(30)->format('Y-m-d'));
}

function quotePdfOf(Company $company, string $quoteId): string
{
    $source = CompanyContext::run($company->id, fn () => QuotePdf::source(Quote::query()->findOrFail($quoteId)->latestRevision()));

    return app(PdfRenderers::class)->get('typst')->render($source);
}

function quotePdfText(string $pdf, ?int $page = null): string
{
    return Poppler::flat(Poppler::text($pdf, $page));
}

it('nabídka neplátce: titul, strany, platnost, položky a cena nabídky; bez QR, účtu, VS a příloh', function () {
    [$company, $id] = quotePdfSent(false);
    $pdf = quotePdfOf($company, $id);
    $text = quotePdfText($pdf);

    expect($text)->toContain('Nabídka', 'VERZE', 'Koupelna Nováková', 'DODAVATEL', 'Hájek podlahy', 'ZÁKAZNÍK', 'Jan Novák', 'Datum odeslání', 'Pokládka vinylu', 'Cena nabídky', 'Dodavatel není plátcem DPH.', 'Strana 1 z 1')
        ->not->toContain('vč. DPH')
        ->toContain('Platí do', Poppler::flat(Typeset::number(now()->addDays(30)->format('j. n. Y'))), Poppler::flat(Typeset::number('7 000 Kč')))
        ->not->toContain('QR Platba', 'Variabilní symbol', 'Číslo účtu', 'Základ daně', 'Rekapitulace')
        ->and(Poppler::pages($pdf))->toBe(1)
        ->and(Poppler::run($pdf, 'pdfdetach', '-list'))->toContain('0 embedded files')
        ->and(Poppler::qr($pdf, 1))->toBeNull();
});

it('nabídka plátce: cena bez DPH, sazba, základ a součty; bez věty o neplátci', function () {
    $content = Quotes::fixture(GoldenTotals::all()['payer-net-split']['input']);
    [$company, $id] = quotePdfSent(true, $content);
    $text = quotePdfText(quotePdfOf($company, $id));

    expect($text)->toContain('Nabídka', 'CENA BEZ DPH', 'SAZBA', 'ZÁKLAD', 'Základ daně', 'DPH', 'Cena nabídky vč. DPH', 'DIČ CZ12345678')
        ->not->toContain('Dodavatel není plátcem DPH.', 'Není plátce DPH', 'Variabilní symbol');
});

it('nabídka bez platnosti nemá řádek „Platí do“', function () {
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05');
    [$company, $id] = quotePdfSent(false, $content);

    expect(quotePdfText(quotePdfOf($company, $id)))->toContain('Datum odeslání')->not->toContain('Platí do');
});

it('firma po odeslání změní plátcovství: PDF drží snímek verze, ne živý údaj firmy', function (bool $payerAtSend) {
    $content = $payerAtSend ? Quotes::fixture(GoldenTotals::all()['payer-net-split']['input']) : null;
    [$company, $id] = quotePdfSent($payerAtSend, $content);
    CompanyActions::run($company, new RunStatement('update companies set vat_payer = ? where id = ?', [! $payerAtSend, $company->id]));
    $text = quotePdfText(quotePdfOf($company, $id));

    expect($text)->when($payerAtSend, fn ($t) => $t->toContain('Základ daně', 'Cena nabídky vč. DPH')->not->toContain('Dodavatel není plátcem DPH.', 'Není plátce DPH'))
        ->when(! $payerAtSend, fn ($t) => $t->toContain('Dodavatel není plátcem DPH.')->not->toContain('Základ daně', 'vč. DPH'));
})->with(['plátce se stane neplátcem' => [true], 'neplátce se stane plátcem' => [false]]);

it('zákazník chybí: sloupec zákazníka se nevytiskne; údaj o zápisu v rejstříku dodavatele je na PDF', function () {
    [$company, $id] = quotePdfSent(false);
    $entry = 'Fyzická osoba zapsaná v živnostenském rejstříku, ÚMČ Praha 6';
    CompanyActions::run($company, new RunStatement('update companies set registry_entry = ? where id = ?', [$entry, $company->id]));
    $source = CompanyContext::run($company->id, fn () => QuotePdf::source(Quote::query()->findOrFail($id)->latestRevision()));
    $withoutCustomer = new PdfSource($source->template, [...$source->data, 'customer' => null], $source->attachments, $source->createdAt);
    $text = quotePdfText(app(PdfRenderers::class)->get('typst')->render($withoutCustomer));

    expect($text)->toContain(Poppler::flat($entry), 'DODAVATEL')->not->toContain('ZÁKAZNÍK', 'Jan Novák');
});

it('tatáž verze dá podruhé tytéž bajty a koncept PDF nemá', function () {
    [$company, $id] = quotePdfSent(false);
    $company2 = GoldenDocuments::company(false);
    $draft = CompanyActions::run($company2, new CreateQuote(Jobs::create($company2, People::create($company2, 'Eva Dvořáková', '777123457')), Quotes::content()))->data['quote_id'];

    expect(quotePdfOf($company, $id))->toBe(quotePdfOf($company, $id))
        ->and(fn () => quotePdfOf($company2, $draft))->toThrow(LogicException::class, 'odeslané verze');
});

it('nabídka o 60 položkách se stránkuje jako faktura a cena nabídky je na poslední straně', function () {
    $lines = array_map(fn (int $i) => new QuoteLine("Položka ({$i}) pokládka podlahy", '1.000', Unit::Hour, 10000, 'non_payer', null, 'said'), range(1, 60));
    [$company, $id] = quotePdfSent(false, new QuoteContent($lines, 'net', '2026-11-05', now()->addDays(30)->format('Y-m-d')));
    $pdf = quotePdfOf($company, $id);
    $pages = array_map(fn (int $page) => quotePdfText($pdf, $page), range(1, Poppler::pages($pdf)));
    $text = implode(' ', $pages);

    expect(count($pages))->toBeGreaterThan(1)
        ->and(array_map(fn (int $i) => substr_count($text, "({$i})"), range(1, 60)))->each->toBe(1)
        ->and(array_map(fn (string $page) => str_contains($page, 'Nabídka · Koupelna Nováková'), array_slice($pages, 1)))->each->toBeTrue()
        ->and(end($pages))->toContain('Cena nabídky');
});

it('žádný text nepřesáhne boční okraje 50 pt', function () {
    $name = str_repeat('nanášení', 12).'konec';
    $content = new QuoteContent([new QuoteLine("Viz https://www.example.cz/{$name} a fotky", '2.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', now()->addDays(30)->format('Y-m-d'));
    [$company, $id] = quotePdfSent(false, $content);
    $pdf = quotePdfOf($company, $id);
    $words = array_merge(...array_map(fn (int $page) => Poppler::words($pdf, $page), range(1, Poppler::pages($pdf))));

    $outside = array_values(array_filter($words, fn (array $word) => $word['xMin'] < 49.5 || $word['xMax'] > 545.5));

    expect($outside)->toBe([]);
});

it('vzorky PDF nabídek do storage/app/pdf-samples', function () {
    $lines = array_map(fn (int $i) => new QuoteLine("Položka ({$i}) pokládka podlahy", '1.000', Unit::Hour, 10000, 'non_payer', null, 'said'), range(1, 40));
    $samples = [
        'nabidka-neplatce' => quotePdfSent(false),
        'nabidka-platce' => quotePdfSent(true, Quotes::fixture(GoldenTotals::all()['payer-net-split']['input'])),
        'nabidka-40-polozek' => quotePdfSent(false, new QuoteContent($lines, 'net', '2026-11-05', now()->addDays(30)->format('Y-m-d'))),
    ];
    File::ensureDirectoryExists(storage_path('app/pdf-samples'));
    foreach ($samples as $name => [$company, $id]) {
        File::put(storage_path("app/pdf-samples/{$name}.pdf"), quotePdfOf($company, $id));
    }

    expect(count($samples))->toBe(3);
})->skip(fn () => env('PDF_SAMPLES') !== '1', 'Ukázky PDF jen s PDF_SAMPLES=1.');
