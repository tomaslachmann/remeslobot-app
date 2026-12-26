<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\JobDetails\Documents\JobDocuments;
use App\Domain\Assistant\ToolTimes\WrittenToolTimes;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;

/*
 * Obsah vystaveného dokladu (součty, k úhradě, položky) má jeden převod (#292) a dva pohledy na něj: nástroje Báry
 * (`JobDocuments`, položka s cenou celé položky a názvem v jednom odstavci) a detail dobropisu v Šuplíku
 * (`credit_notes`, položka s názvem, jak je uložený, a sazbou DPH). Sjednocení výstup nemění: hodnoty tu jsou doslova
 * ty, které obě místa dávala před ním.
 *
 * Faktura `CreditNotes::INVOICE` (neplátce, 15 130 Kč, splatná 19. 11. 2026) s koncem řádku v názvu první položky
 * a dobropis na celou první položku a hodinu práce (-10 580 Kč); „dnes“ je 9. 11. 2026.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->invoice = CreditNotes::invoice($this->company, [...CreditNotes::INVOICE, 'lines' => [
        [...CreditNotes::INVOICE['lines'][0], 'description' => "Pokládka podlahy\nvčetně lišt"],
        CreditNotes::INVOICE['lines'][1],
    ]]);
    $credit = CreditNotes::issue($this->company, $this->invoice, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '1')], -1058000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $this->credit = (string) $credit->data['document_id'];
    $this->job = (string) DocumentDrafts::load($this->company, $this->invoice)->job_id;
});

it('nástroje Báry dostanou součty, k úhradě, zbytek, splatnost a položky s cenou celé položky', function () {
    $documents = CompanyContext::run($this->company->id, fn () => JobDocuments::ofJob($this->job, LocalDate::fromString('2026-11-09'), new WrittenToolTimes));

    expect(array_map(array_keys(...), $documents))->toBe([
        ['id', 'doc_type', 'number', 'state', 'totals', 'payable', 'outstanding', 'due_date', 'lines'],
        // Dobropis vlastní úhradu nemá: zbytek chybí.
        ['id', 'doc_type', 'number', 'state', 'totals', 'payable', 'due_date', 'lines'],
    ])
        ->and(array_map(fn (array $document) => array_diff_key($document, array_flip(['id', 'doc_type', 'number', 'state'])), $documents))->toBe([
            [
                'totals' => ['base' => '15 130 Kč', 'vat' => '0 Kč', 'total' => '15 130 Kč'],
                'payable' => '15 130 Kč',
                'outstanding' => '4 550 Kč',
                'due_date' => '2026-11-19',
                'lines' => [
                    ['name' => 'Pokládka podlahy včetně lišt', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => '9 930 Kč', 'total' => '9 930 Kč'],
                    ['name' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'total' => '5 200 Kč'],
                ],
            ],
            [
                'totals' => ['base' => '-10 580 Kč', 'vat' => '0 Kč', 'total' => '-10 580 Kč'],
                'payable' => '-10 580 Kč',
                'due_date' => '2026-11-23',
                'lines' => [
                    ['name' => 'Pokládka podlahy včetně lišt', 'quantity' => '-1.000', 'unit' => 'lump_sum', 'unit_price' => '9 930 Kč', 'total' => '-9 930 Kč'],
                    ['name' => 'Práce', 'quantity' => '-1.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'total' => '-650 Kč'],
                ],
            ],
        ]);
});

it('položky pro tvrzení invoice_lines jsou tytéž jako ve výstupu nástrojů', function () {
    $lines = CompanyContext::run($this->company->id, fn () => JobDocuments::lines(DocumentDrafts::load($this->company, $this->invoice), 'CZK'));

    expect($lines)->toBe([
        ['name' => 'Pokládka podlahy včetně lišt', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => '9 930 Kč', 'total' => '9 930 Kč'],
        ['name' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'total' => '5 200 Kč'],
    ]);
});

it('detail dobropisu v Šuplíku nese k úhradě, součty a položky s názvem, jak je uložený, a sazbou DPH místo ceny celé položky', function () {
    $read = CompanyContext::run($this->company->id, fn () => app(RecordKinds::class)->read("credit_notes/{$this->credit}", Actor::assistantFor($this->company->id, $this->owner->id)));

    expect(array_keys($read))->toBe(['address', 'number', 'buyer', 'issue_date', 'taxable_date', 'correction_reason', 'payable', 'totals', 'lines', 'invoice', 'job', 'customer'])
        ->and($read['payable'])->toBe('-10 580 Kč')
        ->and($read['totals'])->toBe(['base' => '-10 580 Kč', 'vat' => '0 Kč', 'total' => '-10 580 Kč'])
        ->and($read['lines'])->toBe([
            ['name' => "Pokládka podlahy\nvčetně lišt", 'quantity' => '-1.000', 'unit' => 'lump_sum', 'unit_price' => '9 930 Kč', 'vat_code' => null, 'vat_rate' => '0 %'],
            ['name' => 'Práce', 'quantity' => '-1.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'vat_code' => null, 'vat_rate' => '0 %'],
        ]);
});

it('haléře v jednotkové ceně zůstanou v nástrojích Báry i v detailu dobropisu', function () {
    $invoice = CreditNotes::invoice($this->company, [...CreditNotes::INVOICE, 'lines' => [
        [...CreditNotes::INVOICE['lines'][0], 'unit_price' => 123450],
    ]]);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(1, '1')], -123450);
    expect($credit->ok())->toBeTrue((string) $credit->reason);

    [$lines, $read] = CompanyContext::run($this->company->id, fn () => [
        JobDocuments::lines(DocumentDrafts::load($this->company, $invoice), 'CZK'),
        app(RecordKinds::class)->read("credit_notes/{$credit->data['document_id']}", Actor::assistantFor($this->company->id, $this->owner->id)),
    ]);

    expect([$lines[0]['unit_price'], $lines[0]['total']])->toBe(['1 234,50 Kč', '1 234,50 Kč'])
        ->and($read['lines'][0]['unit_price'])->toBe('1 234,50 Kč');
});

it('bez částky položky ve snímku součtů nástroje skončí chybou, neřeknou nulu ani položku bez ceny', function () {
    $document = DocumentDrafts::load($this->company, $this->invoice);
    // Vystavený doklad je v databázi neměnný: poškozený snímek se podstrčí jen v paměti.
    $document->totals = [...$document->totals, 'lines' => [[], []]];

    expect(fn () => CompanyContext::run($this->company->id, fn () => JobDocuments::lines($document, 'CZK')))
        ->toThrow(LogicException::class, 'Snímek součtů nemá částku položky dokladu.');
});
