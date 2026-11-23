<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

/*
 * Platby a alokace (#52) jsou data firmy: RLS, složené klíče a pojistka součtů v databázi, kterou neobejde
 * ani zápis mimo akci `RecordManualPayment`.
 */

const PAYMENT_TABLES = ['payments', 'payment_allocations'];

/**
 * Firma s vlastníkem, vystavenou fakturou na 2 375 Kč a ruční platbou 1 000 Kč na ni.
 *
 * @return array{company: Company, owner: string, document: string, payment: string}
 */
function paidCompany(string $name = 'Hájek'): array
{
    $company = Companies::create($name);
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $document = DocumentDrafts::create($company);
    CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: 237500));
    $result = CompanyActions::run($company, new RecordManualPayment($document, 100000), actor: Actor::tradesman($company->id, $owner->id));

    return ['company' => $company, 'owner' => $owner->id, 'document' => $document, 'payment' => CompanyActions::string($result->data['payment_id'] ?? null, 'Platba nevznikla: '.$result->reason)];
}

/** Alokace zapsaná přímo příkazem SQL v akci, mimo `RecordManualPayment`. */
function allocateDirectly(Company $company, string $payment, string $document, int $amount): void
{
    CompanyActions::run($company, new RunStatement(
        'insert into payment_allocations (id, company_id, payment_id, document_id, amount) values (?, ?, ?, ?, ?)',
        [(string) Str::uuid7(), $company->id, $payment, $document, $amount],
    ));
}

/** Ruční platba zapsaná přímo příkazem SQL; vrátí její ID. */
function paymentDirectly(Company $company, string $owner, int $amount): string
{
    $id = (string) Str::uuid7();
    CompanyActions::run($company, new RunStatement(
        "insert into payments (id, company_id, source, amount, currency, paid_on, told_by, told_at) values (?, ?, 'manual', ?, 'CZK', current_date, ?, now())",
        [$id, $company->id, $amount, $owner],
    ));

    return $id;
}

it('RLS skryje platby i alokace cizí firmě i bez kontextu', function (string $table) {
    $a = paidCompany()['company'];
    $b = Companies::create('Dvořák');

    expect(CompanyActions::count($a, $table))->toBe(1)
        ->and(CompanyActions::count($b, $table))->toBe(0)
        ->and(DB::table($table)->count())->toBe(0);
    $rls = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
    expect($rls->relrowsecurity)->toBeTrue()->and($rls->relforcerowsecurity)->toBeTrue();
})->with(PAYMENT_TABLES);

it('platbu k cizímu dokladu akce nezapíše: vrátí 404', function () {
    $a = paidCompany();
    $b = paidCompany('Dvořák');

    expect(fn () => CompanyActions::run($b['company'], new RecordManualPayment($a['document']), actor: Actor::tradesman($b['company']->id, $b['owner'])))->toThrow(ModelNotFoundException::class)
        ->and(CompanyActions::count($a['company'], 'payments'))->toBe(1)
        ->and(CompanyActions::count($b['company'], 'payments'))->toBe(1);
});

it('alokaci na cizí doklad ani cizí platbu databáze nepřijme', function (Closure $pick, string $error) {
    $a = paidCompany();
    $b = paidCompany('Dvořák');
    [$payment, $document] = $pick($a, $b);

    expect(fn () => allocateDirectly($a['company'], $payment, $document, 1))->toThrow(QueryException::class, $error);
})->with([
    // Pojistka součtů běží před cizím klíčem a cizí doklad pod RLS nenajde.
    'cizí doklad' => [fn (array $a, array $b) => [$a['payment'], $b['document']], 'allocation_requires_issued_document'],
    'cizí platba' => [fn (array $a, array $b) => [$b['payment'], $a['document']], 'oreign key'],
]);

it('databáze odmítne alokace nad částku dokladu, nad částku platby a na koncept', function (Closure $write, string $error) {
    $paid = paidCompany();

    expect(fn () => $write($paid))->toThrow(QueryException::class, $error)
        ->and(CompanyActions::count($paid['company'], 'payment_allocations'))->toBe(1);
})->with([
    'nad zbytek dokladu' => [fn (array $p) => allocateDirectly($p['company'], paymentDirectly($p['company'], $p['owner'], 137501), $p['document'], 137501), 'allocations_exceed_document'],
    'nad částku platby' => [fn (array $p) => allocateDirectly($p['company'], paymentDirectly($p['company'], $p['owner'], 100), $p['document'], 101), 'allocations_exceed_payment'],
    'druhá alokace téže platby nad její částku' => [fn (array $p) => allocateDirectly($p['company'], $p['payment'], DocumentDrafts::issuedWithLine($p['company']), 1), 'allocations_exceed_payment'],
    'zvýšení alokace nad doklad' => [fn (array $p) => CompanyActions::run($p['company'], new RunStatement('update payment_allocations set amount = 237501')), 'allocations_exceed_document'],
    'koncept' => [fn (array $p) => allocateDirectly($p['company'], paymentDirectly($p['company'], $p['owner'], 100), DocumentDrafts::create($p['company']), 100), 'allocation_requires_issued_document'],
]);

it('databáze přijme alokaci přesně do zbytku dokladu a alokace jiného dokladu se do něj nepočítají', function () {
    $paid = paidCompany();
    $other = DocumentDrafts::issuedWithLine($paid['company']);
    allocateDirectly($paid['company'], paymentDirectly($paid['company'], $paid['owner'], 500000), $other, 500000);

    allocateDirectly($paid['company'], paymentDirectly($paid['company'], $paid['owner'], 137500), $paid['document'], 137500);

    expect(CompanyActions::count($paid['company'], 'payment_allocations'))->toBe(3);
});

it('snížení existující alokace projde: její stará částka se do součtu nepočítá', function () {
    $paid = paidCompany();
    $rest = CompanyActions::run($paid['company'], new RecordManualPayment($paid['document']), actor: Actor::tradesman($paid['company']->id, $paid['owner']));

    CompanyActions::run($paid['company'], new RunStatement('update payment_allocations set amount = 100000 where payment_id = ?', [$rest->data['payment_id'] ?? null]));

    expect(CompanyContext::run($paid['company']->id, fn () => DB::table('payment_allocations')->orderBy('amount')->pluck('amount')->all()))->toBe([100000, 100000]);
});

it('zapsanou platbu nejde změnit ani smazat, ani v akci', function (string $sql) {
    $paid = paidCompany();

    expect(fn () => CompanyActions::run($paid['company'], new RunStatement($sql, [$paid['payment']])))->toThrow(QueryException::class, 'payment_is_immutable')
        ->and(CompanyContext::run($paid['company']->id, fn () => DB::table('payments')->value('amount')))->toBe(100000);
})->with([
    'snížení částky pod alokace' => ['update payments set amount = 1 where id = ?'],
    'změna původu' => ['update payments set told_at = now() - interval \'1 day\' where id = ?'],
    'smazání' => ['delete from payments where id = ?'],
]);

it('ruční platba bez původu, s nekladnou částkou nebo jiným zdrojem neprojde', function (string $columns, string $values) {
    $company = Companies::create('Hájek');

    expect(fn () => CompanyActions::run($company, new RunStatement("insert into payments (id, company_id, currency, paid_on, {$columns}) values (gen_random_uuid(), ?, 'CZK', current_date, {$values})", [$company->id])))
        ->toThrow(QueryException::class, 'check constraint');
})->with([
    'bez toho, kdo to řekl' => ['source, amount, told_at', "'manual', 100, now()"],
    'bez času' => ['source, amount, told_by', "'manual', 100, gen_random_uuid()"],
    'nulová částka' => ['source, amount, told_by, told_at', "'manual', 0, gen_random_uuid(), now()"],
    'neznámý zdroj' => ['source, amount', "'cash_box', 100"],
]);

it('mimo Actions::run nelze platby ani alokace zapsat ani v kontextu správné firmy', function (Closure $write) {
    $paid = paidCompany();

    expect(fn () => CompanyContext::run($paid['company']->id, fn () => $write($paid)))
        ->toThrow(QueryException::class, 'row-level security');
})->with([
    // Změnu platby by dřív než RLS odmítl trigger neměnnosti, proto nová platba.
    'platba' => [fn (array $p) => DB::table('payments')->insert(['id' => (string) Str::uuid7(), 'company_id' => $p['company']->id, 'source' => 'manual', 'amount' => 100, 'currency' => 'CZK', 'paid_on' => '2026-11-23', 'told_by' => $p['owner'], 'told_at' => now()])],
    'alokace' => [fn () => DB::statement('update payment_allocations set updated_at = now()')],
]);
