<?php

use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

it('koncept nemá číslo, řadu ani okamžik vystavení a vystavený doklad má všechny tři', function (string $assignment) {
    $company = Companies::create('Hájek');
    $draft = DocumentDrafts::create($company);
    DocumentDrafts::take($company);

    expect(fn () => CompanyActions::run($company, new RunStatement("update documents set {$assignment} where id = ?", [$draft])))
        ->toThrow(QueryException::class, 'documents_issue_check');
})->with([
    'koncept s číslem' => ['number = 1'],
    'koncept s okamžikem vystavení' => ['issued_at = now()'],
    // Porušují jen prostřední rovnost: řada a číslo nesedí, krajní rovnosti platí.
    'koncept s číslem a okamžikem' => ['number = 1, issued_at = now()'],
    'vystavený jen s řadou' => ["state = 'issued', series_id = (select id from number_series limit 1)"],
    'vystavený bez čísla' => ["state = 'issued'"],
    'vystavený bez okamžiku' => ["state = 'issued', series_id = (select id from number_series limit 1), number = 1"],
]);

it('jedno číslo jde v řadě jen jednou', function () {
    $company = Companies::create('Hájek');
    $first = DocumentDrafts::create($company);
    DocumentDrafts::issue($company, $first);
    $second = DocumentDrafts::create($company, job: DocumentDrafts::job($company, '777123457'));
    DocumentDrafts::issue($company, $second);

    expect(fn () => CompanyActions::run($company, new RunStatement('update documents set number = 1 where id = ?', [$second])))
        ->toThrow(QueryException::class, 'unique constraint');
});

it('doklad nevezme číslo z řady jiného typu', function () {
    $company = Companies::create('Hájek');
    $invoice = DocumentDrafts::create($company);
    $creditNoteSeries = DocumentDrafts::taken($company, CreditNoteType::NAME)['series_id'];

    expect(fn () => CompanyActions::run($company, new RunStatement(
        "update documents set state = 'issued', series_id = ?, number = 1, issued_at = now() where id = ?",
        [$creditNoteSeries, $invoice],
    )))->toThrow(QueryException::class, 'foreign key');
});

it('doklad neodkazuje sám na sebe ani nemá neznámý stav', function (string $assignment) {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);

    expect(fn () => CompanyActions::run($company, new RunStatement("update documents set {$assignment} where id = ?", [$id])))
        ->toThrow(QueryException::class, 'check constraint');
})->with(['original_document_id = id', "state = 'cancelled'", "doc_type = 'Invoice'", 'version = 0']);

it('položka dokladu drží pořadí, pevný seznam jednotek a původů a vazbu na ceník jen u původu z ceníku', function (string $assignment) {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    DocumentDrafts::addLine($company, $id);

    expect(fn () => CompanyActions::run($company, new RunStatement("update document_lines set {$assignment} where document_id = ?", [$id])))
        ->toThrow(QueryException::class, 'check constraint');
})->with([
    "unit = 'bm'",
    "origin = 'invented'",
    'position = 0',
    "name = '  '",
    "vat_mode = 'Standard'",
    "vat_code = 'Standard'",
    'vat_rate_bp = 10001',
    "currency = 'EUR'",
    'unit_price = 9007199254740992',
    'unit_price = -9007199254740992',
    "price_list_item_id = gen_random_uuid(), origin = 'said'",
]);

it('položka dokladu má v dokladu jedinečné pořadí', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    DocumentDrafts::addLine($company, $id);

    expect(fn () => DocumentDrafts::addLine($company, $id))->toThrow(QueryException::class, 'unique constraint');
});
