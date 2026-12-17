<?php

use App\Domain\Assistant\Context\Dossier\Observations\SaidPrices\SaidPrices;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Events\CueSubject;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\SaidLines;
use Tests\Support\PriceList;

/*
 * Postřeh „řečená cena jiná než ceník“ (#1224, smyčka učení #1207; zakladatel 25. 11. 2026: „Ano, po faktuře z věty“):
 * řádek `said_prices` ve složce, když faktura nese řádek s řečenou cenou položky ceníku jinou, než je v ceníku teď.
 * Kód položí vedle sebe dvě částky a odkaz na položku; opakování a změnu ceníku posoudí model (ADR 0041).
 *
 * | Situace | Ve složce (`observations.said_prices`) |
 * |---|---|
 * | koncept faktury, řečená cena 380 Kč/m² u položky za 350 Kč/m² | řádek s odkazem na doklad a položku, `said` „380 Kč/m²“, `listed` „350 Kč/m²“, čas vzniku konceptu |
 * | vystavená faktura | řádek s časem vystavení |
 * | totéž ve složce zakázky, člověka a firmy; jiná zakázka | zakázka a člověk jen své, firma všechny |
 * | člověk (místnost) | doklady jeho zakázek, ne jiného zákazníka |
 * | řečená cena shodná s ceníkem | nic |
 * | řádek s původem z ceníku | nic |
 * | řečená cena v jiné jednotce, než má položka | nic |
 * | nepotvrzená položka ceníku | nic |
 * | řádek bez odkazu na položku | nic |
 * | dobropis s řečeným řádkem | nic |
 * | vystavená faktura z doby jiného základu ceny, než má firma teď | nic |
 * | doklad starší než okno složky | nic |
 * | doklad jiné firmy | nikdy |
 * | cena v ceníku se mezitím změnila na řečenou | nic (porovnává se s ceníkem teď) |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    PriceList::acceptSignatures();
    $this->item = PriceList::confirmedItem($this->company, 'Pokládka vinylu', 35000);
});

/** @return list<array<string, mixed>> */
function saidPricesOf(mixed $company, string $type, string $id, string $at = '2026-11-09 12:00'): array
{
    return Dossiers::of($company, $type, $id, Appointments::at($at))['observations'][SaidPrices::NAME] ?? [];
}

it('koncept s řečenou cenou jinou než ceník: řádek se dvěma částkami, odkazem na doklad a položku a časem vzniku', function () {
    $job = DocumentDrafts::job($this->company);
    $document = SaidLines::draft($this->company, $this->item, $job);

    $rows = saidPricesOf($this->company, CueSubject::JOB, $job);

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'ref' => "invoices/{$document}",
            'item' => "price_list/{$this->item}",
            'name' => 'Pokládka vinylu',
            'said' => '380 Kč/m²',
            'listed' => '350 Kč/m²',
        ])
        ->and($rows[0]['at'])->toStartWith('2026-11-09T10:00:00');
});

it('vystavená faktura nese čas vystavení', function () {
    $job = DocumentDrafts::job($this->company);
    $document = DocumentDrafts::create($this->company, job: $job);
    $content = DocumentDrafts::content();
    $line = [...$content->lines[0], 'unit_price' => 38000, 'price_list_item_id' => $this->item];
    $this->travelTo(Appointments::at('2026-11-09 11:00'));
    expect(CompanyActions::run($this->company, new IssueDocumentContent($document, content: new DocumentContent([$line], $content->totals, $content->priceBasis, $content->taxableDate, $content->payment)))->ok())->toBeTrue();

    $rows = saidPricesOf($this->company, CueSubject::JOB, $job);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['said'])->toBe('380 Kč/m²')
        ->and($rows[0]['at'])->toStartWith('2026-11-09T11:00:00');
});

it('zakázka vidí jen své doklady, firma všechny', function () {
    $job = DocumentDrafts::job($this->company);
    $other = DocumentDrafts::job($this->company);
    $mine = SaidLines::draft($this->company, $this->item, $job);
    $theirs = SaidLines::draft($this->company, $this->item, $other, 39000);

    expect(array_column(saidPricesOf($this->company, CueSubject::JOB, $job), 'ref'))->toBe(["invoices/{$mine}"])
        ->and(array_column(saidPricesOf($this->company, CueSubject::COMPANY, $this->company->id), 'ref'))->toBe(["invoices/{$mine}", "invoices/{$theirs}"]);
});

it('co postřehem není: shodná cena, jiný původ, jiná jednotka, nepotvrzená položka, řádek bez položky', function () {
    $job = DocumentDrafts::job($this->company);
    SaidLines::draft($this->company, $this->item, $job, 35000);
    SaidLines::draft($this->company, $this->item, $job, 38000, 'price_list');
    SaidLines::draft($this->company, $this->item, $job, 38000, unit: 'metre');
    SaidLines::draft($this->company, PriceList::item($this->company, 'Nová položka', 20000), $job);
    SaidLines::draft($this->company, null, $job);

    expect(saidPricesOf($this->company, CueSubject::COMPANY, $this->company->id))->toBe([]);
});

it('cena v ceníku se mezitím změnila na řečenou: nic, porovnává se s ceníkem teď', function () {
    $job = DocumentDrafts::job($this->company);
    SaidLines::draft($this->company, $this->item, $job, 38000);
    expect(PriceList::changePrice($this->company, $this->item, 38000)->ok())->toBeTrue();

    expect(saidPricesOf($this->company, CueSubject::JOB, $job))->toBe([]);
});

it('doklad starší než okno složky se nezobrazí', function () {
    $job = DocumentDrafts::job($this->company);
    SaidLines::draft($this->company, $this->item, $job, 36000);
    $this->travelTo(Appointments::at('2026-11-30 10:00'));
    $newer = SaidLines::draft($this->company, $this->item, $job, 37000);

    $rows = saidPricesOf($this->company, CueSubject::JOB, $job, '2026-11-30 12:00');

    expect(array_column($rows, 'ref'))->toBe(["invoices/{$newer}"]);
});

it('doklad jiné firmy ve složce není', function () {
    $other = Companies::create('Cizí firma');
    $item = PriceList::confirmedItem($other, 'Pokládka vinylu', 35000);
    SaidLines::draft($other, $item);

    expect(saidPricesOf($this->company, CueSubject::COMPANY, $this->company->id))->toBe([]);
});

it('složka člověka nese doklady jeho zakázek, ne jiného zákazníka', function () {
    $scene = Appointments::scene();
    $item = PriceList::confirmedItem($scene->company, 'Pokládka vinylu', 35000, $scene->tradesman());
    $mine = SaidLines::draft($scene->company, $item, $scene->jobId);
    SaidLines::draft($scene->company, $item, DocumentDrafts::job($scene->company), 39000);
    $room = Dossiers::room($scene->company, $scene->customerId);

    expect(array_column(saidPricesOf($scene->company, CueSubject::ROOM, $room), 'ref'))->toBe(["invoices/{$mine}"]);
});

it('dobropis s řečeným řádkem postřehem není', function () {
    $job = DocumentDrafts::job($this->company);
    $invoice = DocumentDrafts::create($this->company, job: $job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice))->ok())->toBeTrue();
    $note = DocumentDrafts::create($this->company, CreditNoteType::NAME, $job, $invoice);
    SaidLines::add($this->company, $note, $this->item);

    expect(saidPricesOf($this->company, CueSubject::JOB, $job))->toBe([]);
});

it('vystavená faktura z doby jiného základu ceny, než má firma teď, postřehem není', function () {
    $job = DocumentDrafts::job($this->company);
    $document = DocumentDrafts::create($this->company, job: $job);
    $content = DocumentDrafts::content();
    $line = [...$content->lines[0], 'unit_price' => 38000, 'price_list_item_id' => $this->item];
    expect(CompanyActions::run($this->company, new IssueDocumentContent($document, content: new DocumentContent([$line], $content->totals, $content->priceBasis, $content->taxableDate, $content->payment)))->ok())->toBeTrue()
        ->and(saidPricesOf($this->company, CueSubject::JOB, $job))->toHaveCount(1);
    expect(CompanyActions::run($this->company, new RunStatement("update companies set price_basis = 'gross' where id = ?", [$this->company->id]))->ok())->toBeTrue();

    expect(saidPricesOf($this->company, CueSubject::JOB, $job))->toBe([]);
});
