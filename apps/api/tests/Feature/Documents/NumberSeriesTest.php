<?php

use App\Domain\Actions\Outcome;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use Illuminate\Database\QueryException;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

it('řada čísluje po jedné zvlášť pro každý typ, rok a firmu', function () {
    [$a, $b] = Companies::two();
    $job = DocumentDrafts::job($a);
    $invoice = DocumentDrafts::create($a, job: $job);

    $numbers = [DocumentDrafts::issue($a, $invoice), DocumentDrafts::take($a), DocumentDrafts::issue($a, DocumentDrafts::create($a, CreditNoteType::NAME, $job, $invoice)), DocumentDrafts::take($b)];
    $this->travelTo(now()->addYear());
    $nextYear = [DocumentDrafts::take($a), DocumentDrafts::take($a)];
    $this->travelBack();

    expect([...$numbers, ...$nextYear, DocumentDrafts::take($a)])->toBe([1, 2, 1, 1, 1, 2, 3])
        ->and(CompanyActions::count($a, 'number_series'))->toBe(3)
        ->and(CompanyActions::count($b, 'number_series'))->toBe(1);
});

it('vrácené vystavení číslo nespotřebuje: další vystavení dostane totéž číslo', function () {
    $company = Companies::create('Hájek');
    DocumentDrafts::take($company);
    $draft = DocumentDrafts::create($company);

    $failed = CompanyActions::run($company, new IssueDocumentContent($draft, reject: true));

    expect($failed->outcome)->toBe(Outcome::Rejected)
        ->and(DocumentDrafts::load($company, $draft)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(1)
        ->and(DocumentDrafts::issue($company, $draft))->toBe(2);
});

it('databáze řadu jen posune o jedna: nepřeskočí, nevrátí, nepřejmenuje ani nesmaže', function (string $sql, string $error) {
    $company = Companies::create('Hájek');
    DocumentDrafts::take($company);

    expect(fn () => CompanyActions::run($company, new RunStatement($sql)))->toThrow(QueryException::class, $error)
        ->and(DocumentDrafts::take($company))->toBe(2);
})->with([
    'přeskočení' => ['update number_series set next_no = next_no + 2', 'number_series_moves_by_one'],
    'vrácení' => ['update number_series set next_no = next_no - 1', 'number_series_moves_by_one'],
    'jiný rok' => ['update number_series set year = year + 1', 'number_series_identity_is_immutable'],
    'jiný typ' => ["update number_series set doc_type = 'credit_note'", 'number_series_identity_is_immutable'],
    'smazání' => ['delete from number_series', 'number_series_cannot_be_deleted'],
]);

it('řada má ve firmě pro typ a rok jediný řádek', function () {
    $company = Companies::create('Hájek');
    DocumentDrafts::take($company);

    expect(fn () => CompanyActions::run($company, new RunStatement(
        'insert into number_series (id, company_id, doc_type, year, next_no) select gen_random_uuid(), company_id, doc_type, year, 1 from number_series',
    )))->toThrow(QueryException::class, 'unique constraint');
});

it('nová řada začíná jedničkou a jen v rozsahu let', function (int $year, int $nextNo, string $error) {
    $company = Companies::create('Hájek');

    expect(fn () => CompanyActions::run($company, new RunStatement(
        "insert into number_series (id, company_id, doc_type, year, next_no) values (gen_random_uuid(), ?, 'invoice', ?, ?)",
        [$company->id, $year, $nextNo],
    )))->toThrow(QueryException::class, $error)
        ->and(DocumentDrafts::take($company))->toBe(1);
})->with([
    'začátek za jedničkou' => [2026, 5, 'number_series_must_start_at_one'],
    // `next_no >= 1` je pojistka pro budoucí jiný začátek řady; dnes nulu odmítne už trigger.
    'nulový začátek' => [2026, 0, 'number_series_must_start_at_one'],
    'rok před 2000' => [1999, 1, 'check constraint'],
    'rok za 9999' => [10000, 1, 'check constraint'],
]);
