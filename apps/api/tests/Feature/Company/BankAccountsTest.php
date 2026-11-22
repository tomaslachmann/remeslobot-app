<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\AddBankAccount;
use App\Domain\Company\Actions\SetDefaultBankAccount;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;

/*
 * Bankovní účty firmy (#271, rozhodnutí zakladatele 22. 11. 2026): české číslo účtu s dopočteným IBAN, víc účtů,
 * nejvýš jeden výchozí, zapisuje jen vlastník a výchozí účet jde do snapshotu dodavatele a s ním do pečeti.
 */

const ACCOUNT = '19-2000145399/0800';

const ACCOUNT_IBAN = 'CZ6508000000192000145399';

const OTHER_ACCOUNT = '123/0600';

function accountOwner(Company $company, string $role = 'owner'): Actor
{
    $user = Companies::user();
    Companies::addMember($company, $user, $role);

    return Actor::tradesman($company->id, $user->id);
}

/** @return list<array{prefix: string|null, number: string, bank_code: string, iban: string, is_default: bool}> účty firmy podle IBAN */
function storedAccounts(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('company_bank_accounts')->orderBy('iban')
        ->get(['prefix', 'number', 'bank_code', 'iban', 'is_default'])->map(fn (object $row) => (array) $row)->all());
}

function companyVersion(Company $company): int
{
    return Companies::find($company->id)->version;
}

it('první účet je výchozí, IBAN se dopočítá a událost čísla účtu nenese', function () {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    $version = companyVersion($company);

    $result = app(Actions::class)->run($owner, new AddBankAccount(ACCOUNT, false, $version));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($result->data)->toMatchArray(['version' => $version + 1, 'default' => true])
        ->and(storedAccounts($company))->toBe([['prefix' => '19', 'number' => '2000145399', 'bank_code' => '0800', 'iban' => ACCOUNT_IBAN, 'is_default' => true]])
        ->and(CompanyActions::events($company, 'company.bank_account'))->toEqual([
            ['type' => 'company.bank_account_added', 'aggregate_id' => $company->id, 'payload' => ['version' => $version + 1, 'default' => true]],
        ]);
});

it('další účet výchozí není, s volbou výchozího převezme výchozí a výchozí je vždy jen jeden', function () {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    $actions = app(Actions::class);
    $actions->run($owner, new AddBankAccount(ACCOUNT, false, companyVersion($company)));

    expect($actions->run($owner, new AddBankAccount(OTHER_ACCOUNT, false, companyVersion($company)))->data['default'])->toBeFalse()
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => true, 'CZ9106000000000000000123' => false]);

    expect($actions->run($owner, new AddBankAccount('2000145399/0800', true, companyVersion($company)))->data['default'])->toBeTrue()
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => false, 'CZ7908000000002000145399' => true, 'CZ9106000000000000000123' => false]);
});

it('týž účet jiným zápisem, neplatné číslo, člen bez vlastnictví i stará verze se odmítnou a nic nezapíšou', function (Closure $run, Outcome $outcome, ?string $code) {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    app(Actions::class)->run($owner, new AddBankAccount(ACCOUNT, false, companyVersion($company)));
    $version = companyVersion($company);

    $result = $run($company, $owner, $version);

    expect($result->outcome)->toBe($outcome)
        ->and($code === null ? null : $result->rejectionCode(''))->toBe($code)
        ->and(storedAccounts($company))->toHaveCount(1)
        ->and(companyVersion($company))->toBe($version);
})->with([
    'týž účet s nulami zleva' => [fn (Company $c, Actor $o, int $v) => app(Actions::class)->run($o, new AddBankAccount('000019-2000145399/0800', true, $v)), Outcome::Rejected, 'bank_account_exists'],
    'neplatné číslo účtu' => [fn (Company $c, Actor $o, int $v) => app(Actions::class)->run($o, new AddBankAccount('2000145398/0800', false, $v)), Outcome::Rejected, 'invalid_account_number'],
    'člen, který není vlastník' => [fn (Company $c, Actor $o, int $v) => app(Actions::class)->run(accountOwner($c, 'member'), new AddBankAccount(OTHER_ACCOUNT, false, $v)), Outcome::Rejected, 'owner_required'],
    'stará verze firmy' => [fn (Company $c, Actor $o, int $v) => app(Actions::class)->run($o, new AddBankAccount(OTHER_ACCOUNT, false, $v - 1)), Outcome::Conflict, null],
]);

it('výchozí účet jde přepnout, stejné přepnutí nic nezmění a účet jiné firmy firma nemá', function () {
    [$company, $other] = Companies::two();
    $owner = accountOwner($company);
    $actions = app(Actions::class);
    $actions->run($owner, new AddBankAccount(ACCOUNT, false, companyVersion($company)));
    $added = $actions->run($owner, new AddBankAccount(OTHER_ACCOUNT, false, companyVersion($company)))->data['bank_account_id'];
    $foreign = $actions->run(accountOwner($other), new AddBankAccount(ACCOUNT, false, companyVersion($other)))->data['bank_account_id'];
    $version = companyVersion($company);

    expect($actions->run($owner, new SetDefaultBankAccount($added, $version))->data)->toBe(['version' => $version + 1])
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => false, 'CZ9106000000000000000123' => true])
        ->and($actions->run($owner, new SetDefaultBankAccount($added, $version + 1))->data)->toBe(['version' => $version + 1])
        ->and(CompanyActions::events($company, 'company.default_bank_account'))->toEqual([
            ['type' => 'company.default_bank_account_changed', 'aggregate_id' => $company->id, 'payload' => ['version' => $version + 1]],
        ])
        ->and(fn () => $actions->run($owner, new SetDefaultBankAccount($foreign, $version + 1)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $actions->run($owner, new SetDefaultBankAccount('není-uuid', $version + 1)))->toThrow(ModelNotFoundException::class);
});

it('databáze odmítne druhý výchozí účet a IBAN, který k číslu nepatří', function (string $sql, string $constraint) {
    $company = Companies::create('Hájek');
    app(Actions::class)->run(accountOwner($company), new AddBankAccount(ACCOUNT, false, companyVersion($company)));

    expect(fn () => CompanyActions::run($company, new RunStatement($sql, [$company->id])))->toThrow(QueryException::class, $constraint);
})->with([
    'druhý výchozí' => ["insert into company_bank_accounts (id, company_id, number, bank_code, iban, is_default, created_at, updated_at) values (gen_random_uuid(), ?, '123', '0600', 'CZ9106000000000000000123', true, now(), now())", 'company_bank_accounts_one_default'],
    'IBAN jiného účtu' => ["insert into company_bank_accounts (id, company_id, number, bank_code, iban, created_at, updated_at) values (gen_random_uuid(), ?, '123', '0600', 'CZ6508000000192000145399', now(), now())", 'company_bank_accounts_iban_check'],
    'číslo s nulami zleva' => ["insert into company_bank_accounts (id, company_id, number, bank_code, iban, created_at, updated_at) values (gen_random_uuid(), ?, '0123', '0600', 'CZ9106000000000000000123', now(), now())", 'company_bank_accounts_number_check'],
]);

it('výchozí účet jde do snapshotu dodavatele při vystavení, bez účtu je tam null', function () {
    $company = Companies::create('Hájek');
    $without = Issuing::issue($company, ['r1' => Issuing::freeRow()]);
    app(Actions::class)->run(accountOwner($company), new AddBankAccount(ACCOUNT, false, companyVersion($company)));
    $with = Issuing::issue($company, ['r1' => Issuing::freeRow()]);

    expect([$without->ok(), $with->ok()])->toBe([true, true])
        ->and(DocumentDrafts::load($company, $without->data['document_id'])->supplier_snapshot['bank_account'])->toBeNull()
        ->and(DocumentDrafts::load($company, $with->data['document_id'])->supplier_snapshot['bank_account'])->toEqual(['number' => ACCOUNT, 'iban' => ACCOUNT_IBAN]);
});
