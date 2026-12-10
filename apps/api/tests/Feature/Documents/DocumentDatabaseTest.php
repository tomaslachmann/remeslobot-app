<?php

use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\People;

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
    $series = DocumentDrafts::load($company, DocumentDrafts::issuedWithLine($company))->series_id;
    $second = DocumentDrafts::create($company);
    DocumentDrafts::addLine($company, $second);

    expect(fn () => CompanyActions::run($company, new RunStatement('update documents set '.DocumentDrafts::issued(['series_id' => '?', 'number' => '1']).' where id = ?', [$series, $second])))
        ->toThrow(QueryException::class, 'unique constraint');
});

it('doklad nevezme číslo z řady jiného typu', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $invoice = DocumentDrafts::create($company, job: $job);
    DocumentDrafts::issue($company, $invoice);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice);
    DocumentDrafts::issue($company, $creditNote);
    $draft = DocumentDrafts::create($company);
    DocumentDrafts::addLine($company, $draft);

    $series = DocumentDrafts::load($company, $creditNote)->series_id;
    // Řada dobropisů vydá číslo 2 a vezme si ho koncept faktury.
    CompanyActions::run($company, new RunStatement('update number_series set next_no = next_no + 1 where id = ?', [$series]));

    expect(fn () => CompanyActions::run($company, new RunStatement(
        'update documents set '.DocumentDrafts::issued(['series_id' => '?', 'number' => '2']).' where id = ?',
        [$series, $draft],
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
    // Položku ceníku smí nést jen položka z ceníku a položka s řečenou cenou (#1224).
    "price_list_item_id = gen_random_uuid(), origin = 'measurement'",
]);

it('položka dokladu má v dokladu jedinečné pořadí', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    DocumentDrafts::addLine($company, $id);

    expect(fn () => DocumentDrafts::addLine($company, $id))->toThrow(QueryException::class, 'unique constraint');
});

it('doklad patří právě jedné straně: zakázce, nebo člověku', function (string $assignment) {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);

    expect(fn () => CompanyActions::run($company, new RunStatement("update documents set {$assignment} where id = ?", [$id])))
        ->toThrow(QueryException::class, 'documents_customer_check');
})->with([
    'se zakázkou i člověkem' => ['person_id = (select customer_person_id from jobs where jobs.id = documents.job_id)'],
    'bez zakázky i člověka' => ['job_id = null'],
]);

it('doklad na člověka bez zakázky databáze přijme, na člověka cizí firmy ne', function () {
    [$a, $b] = Companies::two();
    $id = DocumentDrafts::create($a);
    $own = People::create($a, 'Petr Svoboda', '777100200');
    $foreign = People::create($b, 'Eva Cizí', '777100201');
    $toPerson = fn (string $person) => CompanyActions::run($a, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$person, $id]));

    expect(fn () => $toPerson($foreign))->toThrow(QueryException::class, 'foreign key');
    $toPerson($own);
    expect(DocumentDrafts::load($a, $id))->job_id->toBeNull()->person_id->toBe($own);
});
