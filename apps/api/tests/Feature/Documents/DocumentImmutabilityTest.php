<?php

use App\Domain\Documents\Document;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\People;

/*
 * Pojistky databáze kolem vystaveného dokladu (tabulka testů #48, ADR 0003 a 0039): zkouší se příkazem SQL
 * uvnitř akce, tedy mimo cestu vystavení, kterou by aplikace šla.
 */

/** Snímek dodavatele s bankovním účtem, jak ho bezhotovostní doklad potřebuje (`documents_cashless_bank_account_check`). */
const SNAPSHOT_WITH_ACCOUNT = "'{\"bank_account\": {\"number\": \"123/0600\", \"iban\": \"CZ9106000000000000000123\"}}'";

it('změnu vystaveného dokladu odmítne databáze, i návrat do konceptu', function (string $assignment) {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::issuedWithLine($company);
    $before = DocumentDrafts::load($company, $id)->getAttributes();

    expect(fn () => CompanyActions::run($company, new RunStatement("update documents set {$assignment} where id = ?", [$id])))
        ->toThrow(QueryException::class, 'issued_document_is_immutable')
        ->and(DocumentDrafts::load($company, $id)->getAttributes())->toBe($before);
})->with([
    'součty' => ["totals = '{\"payable\": 1}'"],
    'odběratel' => ["buyer_snapshot = '{\"name\": \"Jiný\"}'"],
    'den plnění' => ['taxable_date = taxable_date + 1'],
    'den vystavení' => ['issue_date = issue_date + 1'],
    'splatnost' => ['due_date = due_date + 1'],
    'způsob platby' => ["payment_method = 'cashless'"],
    'číslo' => ['number = number + 1'],
    'pečeť' => ["seal_hash = repeat('b', 64)"],
    'verze' => ['version = version + 1'],
    'zakázka' => ['job_id = job_id'],
    // Návrat do konceptu by číslo uvolnil a doklad by šel smazat.
    'návrat do konceptu' => ["state = 'draft', series_id = null, number = null, issued_at = null, taxable_date = null, price_basis = null, supplier_snapshot = null, buyer_snapshot = null, totals = null, seal_no = null, seal_hash = null, prev_seal_hash = null"],
]);

it('vystavený doklad nejde přepnout ze zakázky na člověka', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::issuedWithLine($company);
    $person = People::create($company, 'Petr Svoboda', '777100300');
    $before = DocumentDrafts::load($company, $id)->getAttributes();

    expect(fn () => CompanyActions::run($company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$person, $id])))
        ->toThrow(QueryException::class, 'issued_document_is_immutable')
        ->and(DocumentDrafts::load($company, $id)->getAttributes())->toBe($before);
});

it('změnu položky vystaveného dokladu odmítne databáze', function (string $sql) {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::issuedWithLine($company);

    expect(fn () => CompanyActions::run($company, new RunStatement($sql, [$id])))
        ->toThrow(QueryException::class, 'issued_document_lines_are_immutable')
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(1);
})->with([
    'cena' => ['update document_lines set unit_price = 1 where document_id = ?'],
    'název' => ["update document_lines set name = 'Jiná práce' where document_id = ?"],
    'smazání' => ['delete from document_lines where document_id = ?'],
    'další položka' => ["insert into document_lines (id, company_id, document_id, position, name, quantity, unit, unit_price, currency, vat_mode, vat_rate_bp, origin) select gen_random_uuid(), company_id, id, 2, 'Navíc', 1, 'hour', 65000, 'CZK', 'non_payer', 0, 'said' from documents where id = ?"],
]);

it('položku nejde přesunout k jinému dokladu', function () {
    $company = Companies::create('Hájek');
    $first = DocumentDrafts::create($company);
    DocumentDrafts::addLine($company, $first);
    $second = DocumentDrafts::create($company);

    expect(fn () => CompanyActions::run($company, new RunStatement('update document_lines set document_id = ? where document_id = ?', [$second, $first])))
        ->toThrow(QueryException::class, 'document_line_identity_is_immutable');
});

it('smazání vystaveného dokladu odmítne databáze, koncept smazat jde', function () {
    $company = Companies::create('Hájek');
    $issued = DocumentDrafts::issuedWithLine($company);
    $draft = DocumentDrafts::create($company);

    expect(fn () => CompanyActions::run($company, new RunStatement('delete from documents where id = ?', [$issued])))
        ->toThrow(QueryException::class, 'issued_document_is_immutable');
    CompanyActions::run($company, new RunStatement('delete from documents where id = ?', [$draft]));

    expect(DocumentDrafts::load($company, $issued)->state)->toBe(Document::ISSUED)
        ->and(DocumentDrafts::count($company))->toBe(1);
});

it('doklad nevznikne rovnou vystavený', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);

    expect(fn () => CompanyActions::run($company, new RunStatement(
        "insert into documents (id, company_id, job_id, doc_type, state) values (?, ?, ?, 'invoice', 'issued')",
        [(string) Str::uuid7(), $company->id, $job],
    )))->toThrow(QueryException::class, 'document_must_start_as_draft');
});

it('vystavit mimo cestu vystavení jde jen úplný doklad s vydaným číslem, rokem řady a místem v řetězu', function (array $columns, string $error, bool $withLine = true) {
    $company = Companies::create('Hájek');
    DocumentDrafts::issuedWithLine($company);
    $draft = DocumentDrafts::create($company);
    if ($withLine) {
        DocumentDrafts::addLine($company, $draft);
    }
    // Řada vydá číslo 2; koncept si ho vezme příkazem SQL.
    CompanyActions::run($company, new RunStatement('update number_series set next_no = next_no + 1'));
    $issue = fn (array $columns) => CompanyActions::run($company, new RunStatement(
        'update documents set '.DocumentDrafts::issued(['series_id' => '(select id from number_series)', 'number' => '2', ...$columns]).' where id = ?',
        [$draft],
    ));

    expect(fn () => $issue($columns))->toThrow(QueryException::class, $error)
        ->and(DocumentDrafts::load($company, $draft)->state)->toBe(Document::DRAFT);
    if ($withLine) {
        // Úplný doklad databáze pustí: odmítla jen to, co chybělo.
        $issue([]);
        expect(DocumentDrafts::load($company, $draft)->number)->toBe(2);
    }
})->with([
    'číslo, které řada nevydala' => [['number' => '3'], 'document_number_not_taken'],
    'okamžik vystavení v jiném roce než řada' => [['issued_at' => "now() + interval '1 year'"], 'document_series_year_mismatch'],
    'den vystavení jiný než místní den okamžiku vystavení' => [['issue_date' => "'2000-01-01'"], 'document_issue_date_mismatch'],
    'bez položek' => [[], 'document_lines_required', false],
    'mimo pořadí řetězu' => [['seal_no' => '5'], 'document_seal_out_of_chain'],
    'bez odkazu na předchozí pečeť' => [['prev_seal_hash' => 'null'], 'document_seal_out_of_chain'],
    'odkaz na jinou pečeť' => [['prev_seal_hash' => "repeat('c', 64)"], 'document_seal_out_of_chain'],
    'bez snapshotu' => [['totals' => 'null'], 'documents_snapshot_check'],
    'bez dne vystavení' => [['issue_date' => 'null'], 'documents_snapshot_check'],
    'bez splatnosti' => [['due_date' => 'null'], 'documents_snapshot_check'],
    'bez způsobu platby' => [['payment_method' => 'null'], 'documents_snapshot_check'],
    'neznámý způsob platby' => [['payment_method' => "'card'"], 'documents_payment_method_check'],
    'bezhotovostní se zaokrouhlením hotovosti' => [['payment_method' => "'cashless'", 'supplier_snapshot' => SNAPSHOT_WITH_ACCOUNT, 'totals' => "'{\"cash_rounding\": 2}'"], 'documents_cashless_rounding_check'],
    'bezhotovostní bez zaokrouhlení ve snímku součtů' => [['payment_method' => "'cashless'", 'supplier_snapshot' => SNAPSHOT_WITH_ACCOUNT], 'documents_cashless_rounding_check'],
    'bezhotovostní bez účtu dodavatele' => [['payment_method' => "'cashless'", 'totals' => "'{\"cash_rounding\": 0}'"], 'documents_cashless_bank_account_check'],
    'bezhotovostní s účtem bez IBAN' => [['payment_method' => "'cashless'", 'supplier_snapshot' => "'{\"bank_account\": {\"number\": \"123/0600\"}}'", 'totals' => "'{\"cash_rounding\": 0}'"], 'documents_cashless_bank_account_check'],
    'bezhotovostní s prázdným IBAN' => [['payment_method' => "'cashless'", 'supplier_snapshot' => "'{\"bank_account\": {\"number\": \"123/0600\", \"iban\": \"\"}}'", 'totals' => "'{\"cash_rounding\": 0}'"], 'documents_cashless_bank_account_check'],
    'bezhotovostní s prázdným účtem dodavatele' => [['payment_method' => "'cashless'", 'supplier_snapshot' => "'{\"bank_account\": null}'", 'totals' => "'{\"cash_rounding\": 0}'"], 'documents_cashless_bank_account_check'],
    // Výraz dne vystavení jako v `DocumentDrafts::ISSUED`: v příkazu `update` je `issue_date` ještě hodnota konceptu.
    'splatnost před dnem vystavení' => [['due_date' => '(now() at time zone (select timezone from companies where id = company_id))::date - 1'], 'documents_due_date_check'],
    'splatnost dál než 365 dní' => [['due_date' => '(now() at time zone (select timezone from companies where id = company_id))::date + 366'], 'documents_due_date_check'],
    'pečeť jiného tvaru' => [['seal_hash' => "repeat('X', 64)"], 'documents_seal_check'],
]);

it('za každým posunem řady je při commitu doklad', function () {
    $company = Companies::create('Hájek');
    DocumentDrafts::issuedWithLine($company);
    // Vystavení samo projde: odložená kontrola doklad najde.
    CompanyActions::run($company, new RunStatement('set constraints number_series_documented immediate'));
    CompanyActions::run($company, new RunStatement('set constraints number_series_documented deferred'));

    // Posun bez dokladu (číslo vzaté naprázdno) by commit odmítl.
    CompanyActions::run($company, new RunStatement('update number_series set next_no = next_no + 1'));

    expect(fn () => CompanyActions::run($company, new RunStatement('set constraints number_series_documented immediate')))
        ->toThrow(QueryException::class, 'number_series_moved_without_document');
});
