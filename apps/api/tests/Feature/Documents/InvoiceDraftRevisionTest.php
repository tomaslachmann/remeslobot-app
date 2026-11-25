<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Units\Unit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\PriceList;

/*
 * Položky konceptu faktury s verzí (#1487; zakladatel 25. 11. 2026: „polozky faktury musi jit i upravit
 * verzovanim, ne ?“). Úprava přepíše celý seznam, částky spočítá `DocumentTotals` a verze se posune.
 */

it('úprava se správnou verzí přepíše položky, spočítá sazby a posune verzi', function () {
    $company = Companies::create('Hájek');
    DraftRevisions::payer($company);
    $id = DocumentDrafts::create($company);
    DraftRevisions::revise($company, $id, 1, [DraftRevisions::line('standard'), DraftRevisions::line('standard', 'Lišty', '12', 9000, Unit::Metre)]);

    $result = DraftRevisions::revise($company, $id, 2, [
        DraftRevisions::line('standard', quantity: '22.5'),
        DraftRevisions::line('reduced', 'Doprava', '1', 50000, Unit::LumpSum, 'measurement'),
    ]);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($result->data)->toMatchArray(['document_id' => $id, 'version' => 3])
        ->and(DocumentDrafts::load($company, $id))->version->toBe(3)->state->toBe(Document::DRAFT)
        ->and(DraftRevisions::stored($company, $id))->toBe([
            ['position' => 1, 'name' => 'Pokládka vinylu', 'quantity' => '22.500', 'unit' => 'square_metre', 'unit_price' => 35000, 'vat_code' => 'standard', 'vat_mode' => 'standard', 'vat_rate_bp' => 2100, 'origin' => 'said', 'price_list_item_id' => null, 'vat_estimated' => false],
            ['position' => 2, 'name' => 'Doprava', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => 50000, 'vat_code' => 'reduced', 'vat_mode' => 'standard', 'vat_rate_bp' => 1200, 'origin' => 'measurement', 'price_list_item_id' => null, 'vat_estimated' => false],
        ]);
});

it('událost úpravy nese verzi a počet položek, ne jejich obsah', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);

    DraftRevisions::revise($company, $id, 1, [DraftRevisions::line(), DraftRevisions::line(name: 'Lišty')]);
    $job = DocumentDrafts::load($company, $id)->job_id;

    expect(CompanyActions::events($company, 'document.draft_revised'))->toEqual([
        ['type' => 'document.draft_revised', 'aggregate_id' => $id, 'payload' => ['job_id' => $job, 'doc_type' => InvoiceType::NAME, 'version' => 2, 'line_count' => 2]],
    ])->and(CompanyActions::events($company, 'document.draft_revised'))->toContainNoPersonalData(['Pokládka vinylu', 'Lišty']);
});

it('zastaralá verze skončí konfliktem a nic nezapíše', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    DraftRevisions::revise($company, $id, 1, [DraftRevisions::line()]);

    $stale = DraftRevisions::revise($company, $id, 1, [DraftRevisions::line(name: 'Pokládka koberce')]);

    expect($stale->outcome)->toBe(Outcome::Conflict)
        ->and(DocumentDrafts::load($company, $id)->version)->toBe(2)
        ->and(array_column(DraftRevisions::stored($company, $id), 'name'))->toBe(['Pokládka vinylu'])
        ->and(CompanyActions::events($company, 'document.draft_revised'))->toHaveCount(1);
});

it('stejný klíč úpravu zopakuje bez další verze a události', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    $key = (string) Str::uuid7();

    $first = DraftRevisions::revise($company, $id, 1, [DraftRevisions::line()], $key);
    $replay = DraftRevisions::revise($company, $id, 1, [DraftRevisions::line()], $key);

    expect($first->ok())->toBeTrue($first->reason ?? '')
        ->and($replay->data)->toBe($first->data)
        ->and(DocumentDrafts::load($company, $id)->version)->toBe(2)
        ->and(DraftRevisions::stored($company, $id))->toHaveCount(1)
        ->and(CompanyActions::events($company, 'document.draft_revised'))->toHaveCount(1);
});

it('vystavený doklad úprava odmítne, doklad zůstane, jak byl', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::issuedWithLine($company);
    $before = DraftRevisions::stored($company, $id);

    $result = DraftRevisions::revise($company, $id, 2, [DraftRevisions::line(name: 'Pokládka koberce')]);

    expect($result->rejectionCode('none'))->toBe('document_issued')
        ->and(DocumentDrafts::load($company, $id))->state->toBe(Document::ISSUED)->version->toBe(2)
        ->and(DraftRevisions::stored($company, $id))->toBe($before);
});

it('koncept dobropisu se úplným seznamem neupravuje: jeho položky jsou opravy faktury', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $invoice = DocumentDrafts::create($company, job: $job);
    DocumentDrafts::issue($company, $invoice);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice);

    $result = DraftRevisions::revise($company, $creditNote, 1, [DraftRevisions::line()]);

    expect($result->rejectionCode('none'))->toBe('corrective_document_not_supported')
        ->and(DraftRevisions::stored($company, $creditNote))->toBe([])
        ->and(DocumentDrafts::load($company, $creditNote)->version)->toBe(1);
});

it('plátce: položka bez sazby, se sazbou, která ke dnešku neplatí, nebo s neplatným tvarem se odmítne a nic nezapíše', function (Closure $line, string $code) {
    $company = Companies::create('Hájek');
    DraftRevisions::payer($company);
    $id = DocumentDrafts::create($company);

    $result = DraftRevisions::revise($company, $id, 1, [DraftRevisions::line('standard'), $line()]);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe($code)
        // Odmítnutí řekne, která položka to je.
        ->and($result->data['line'] ?? null)->toBe(2)
        ->and(DraftRevisions::stored($company, $id))->toBe([])
        ->and(DocumentDrafts::load($company, $id)->version)->toBe(1);
})->with([
    'plátce bez sazby' => [fn () => DraftRevisions::line(), 'vat_code_required'],
    // Druhá snížená sazba od roku 2024 neplatí.
    'sazba, kterou firma ke dnešku použít nesmí' => [fn () => DraftRevisions::line('second_reduced'), 'vat_rate_not_found'],
    'odhad bez sazby' => [fn () => DraftRevisions::line(estimated: true), 'invalid_document_line'],
    'nulové množství' => [fn () => DraftRevisions::line('standard', quantity: '0'), 'invalid_quantity'],
    'množství na čtyři desetinná místa' => [fn () => DraftRevisions::line('standard', quantity: '1.2345'), 'invalid_quantity'],
    'záporná cena' => [fn () => DraftRevisions::line('standard', unitPrice: -100), 'invalid_price'],
    'prázdný název' => [fn () => DraftRevisions::line('standard', name: '  '), 'invalid_document_line'],
    'název delší než 500 znaků' => [fn () => DraftRevisions::line('standard', name: str_repeat('a', 501)), 'invalid_document_line'],
    'neznámý původ' => [fn () => DraftRevisions::line('standard', origin: 'guess'), 'invalid_document_line'],
    'položka ceníku u měření' => [fn () => DraftRevisions::line('standard', origin: 'measurement', itemId: (string) Str::uuid7()), 'invalid_document_line'],
    'neexistující položka ceníku' => [fn () => DraftRevisions::line('standard', origin: 'price_list', itemId: (string) Str::uuid7()), 'unknown_price_list_item'],
]);

it('neplátce položku se sazbou nemá: odmítne se', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);

    $result = DraftRevisions::revise($company, $id, 1, [DraftRevisions::line('standard')]);

    expect($result->rejectionCode('none'))->toBe('vat_code_not_applicable')
        ->and(DraftRevisions::stored($company, $id))->toBe([]);
});

it('prázdný seznam položek se odmítne: koncept se maže zvlášť', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    DraftRevisions::revise($company, $id, 1, [DraftRevisions::line()]);

    $result = DraftRevisions::revise($company, $id, 2, []);

    expect($result->rejectionCode('none'))->toBe('document_lines_required')
        ->and(DraftRevisions::stored($company, $id))->toHaveCount(1);
});

it('položka s odhadnutou sazbou se uloží i s příznakem a položka ceníku s odkazem', function () {
    $company = Companies::create('Hájek');
    // Položka ceníku vznikne ještě u neplátce, její sazba úpravu nezajímá.
    $item = PriceList::confirmedItem($company);
    DraftRevisions::payer($company);
    $id = DocumentDrafts::create($company);

    $result = DraftRevisions::revise($company, $id, 1, [
        DraftRevisions::line('standard', estimated: true),
        DraftRevisions::line('standard', origin: 'price_list', itemId: $item),
    ]);

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and(array_column(DraftRevisions::stored($company, $id), 'vat_estimated'))->toBe([true, false])
        ->and(array_column(DraftRevisions::stored($company, $id), 'price_list_item_id'))->toBe([null, $item]);
});

it('obsah z konceptu vrací přesně uložené položky a jejich součty', function () {
    $company = Companies::create('Hájek');
    DraftRevisions::payer($company);
    $id = DocumentDrafts::create($company);
    DraftRevisions::revise($company, $id, 1, [
        DraftRevisions::line('standard'),
        DraftRevisions::line('reduced', 'Práce', '3', 50000, Unit::Hour),
    ]);

    $content = DraftRevisions::content($company, $id);
    $stored = array_map(fn (array $line) => array_diff_key($line, array_flip(['position', 'vat_estimated'])), DraftRevisions::stored($company, $id));

    // 20 m² po 350 Kč v základní sazbě a 3 h po 500 Kč ve snížené, ceny bez DPH.
    expect($content->lines)->toBe($stored)
        ->and($content->priceBasis)->toBe('net')
        ->and($content->totals)->base->toBe(850000)->vat->toBe(165000)->total->toBe(1015000)->payable->toBe(1015000)
        ->and(array_column($content->totals->lines, 'vat_rate_bp'))->toBe([2100, 1200]);
});

it('obsah z konceptu bez položek nebo s odhadnutou sazbou není úplný', function (array $lines, array $data) {
    $company = Companies::create('Hájek');
    DraftRevisions::payer($company);
    $id = DocumentDrafts::create($company);
    if ($lines !== []) {
        DraftRevisions::revise($company, $id, 1, $lines);
    }

    expect(fn () => DraftRevisions::content($company, $id))->toThrow(function (Rejection $rejection) use ($data) {
        expect($rejection->reasonCode)->toBe('document_incomplete')->and($rejection->data)->toBe($data);
    });
})->with([
    'koncept bez položek' => [[], []],
    'druhá položka s odhadnutou sazbou' => [[DraftRevisions::line('standard'), DraftRevisions::line('standard', estimated: true)], ['unknown_lines' => [2]]],
]);

it('smazání konceptu smaže i jeho upravené položky', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    DraftRevisions::revise($company, $id, 1, [DraftRevisions::line(), DraftRevisions::line(name: 'Lišty')]);

    $deleted = CompanyActions::run($company, new DeleteDocumentDraft($id, 2));

    expect($deleted->ok())->toBeTrue($deleted->reason ?? '')
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(0)
        ->and(DocumentDrafts::count($company))->toBe(0);
});

it('cizí firma koncept nevidí ani nezmění: vrátí 404', function () {
    [$a, $b] = Companies::two();
    $id = DocumentDrafts::create($a);
    DraftRevisions::revise($a, $id, 1, [DraftRevisions::line()]);

    expect(fn () => DraftRevisions::revise($b, $id, 2, [DraftRevisions::line(name: 'Pokládka koberce')]))->toThrow(ModelNotFoundException::class)
        ->and(DocumentDrafts::load($a, $id)->version)->toBe(2)
        ->and(array_column(DraftRevisions::stored($a, $id), 'name'))->toBe(['Pokládka vinylu'])
        ->and(DocumentDrafts::count($b, 'document_lines'))->toBe(0)
        ->and(CompanyActions::events($b, 'document.'))->toBe([]);
});
