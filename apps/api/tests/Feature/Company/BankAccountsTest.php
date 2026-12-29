<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Actions\AddBankAccount;
use App\Domain\Company\Actions\SetDefaultBankAccount;
use App\Domain\Company\Company;
use App\Domain\Documents\Seal\SealChain;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Bankovní účty firmy (#271, rozhodnutí zakladatele 22. 11. 2026): české číslo účtu s dopočteným IBAN, víc účtů,
 * nejvýš jeden výchozí, zapisuje jen vlastník a výchozí účet jde do snapshotu dodavatele a s ním do pečeti.
 * Obě akce chtějí vždy potvrzení a podpis zařízení („Vždy potvrdit + podpis“), povolení oblasti nic z toho nevypne.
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

/** Akce účtu s podpisem, který test přijme ({@see AcceptSignatures}); skutečný klíč zkouší test podpisu. */
function bankRun(Actor $actor, Action $action, ?string $signature = 'valid'): Result
{
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);

    return app(Actions::class)->run($actor, $action, signature: $signature);
}

function companyVersion(Company $company): int
{
    return Companies::find($company->id)->version;
}

it('první účet je výchozí, IBAN se dopočítá a událost čísla účtu nenese', function () {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    $version = companyVersion($company);

    $result = bankRun($owner, AddBankAccount::direct(ACCOUNT, false, $version));

    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($result->data)->toMatchArray(['version' => $version + 1, 'default' => true])
        ->and(storedAccounts($company))->toBe([['prefix' => '19', 'number' => '2000145399', 'bank_code' => '0800', 'iban' => ACCOUNT_IBAN, 'is_default' => true]])
        ->and(CompanyActions::events($company, 'company.bank_account'))->toEqual([
            ['type' => 'company.bank_account_added', 'aggregate_id' => $company->id, 'payload' => ['version' => $version + 1, 'bank_account_id' => $result->data['bank_account_id'], 'default' => true]],
        ]);
});

it('další účet výchozí není, s volbou výchozího převezme výchozí a výchozí je vždy jen jeden', function () {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    bankRun($owner, AddBankAccount::direct(ACCOUNT, false, companyVersion($company)));
    $second = bankRun($owner, AddBankAccount::direct(OTHER_ACCOUNT, false, companyVersion($company)));

    expect($second->data['default'])->toBeFalse()
        ->and(array_column(CompanyActions::events($company, 'company.bank_account_added'), 'payload')[1])->toEqual(['version' => companyVersion($company), 'bank_account_id' => $second->data['bank_account_id'], 'default' => false])
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => true, 'CZ9106000000000000000123' => false]);

    expect(bankRun($owner, AddBankAccount::direct('2000145399/0800', true, companyVersion($company)))->data['default'])->toBeTrue()
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => false, 'CZ7908000000002000145399' => true, 'CZ9106000000000000000123' => false]);
});

it('týž účet jiným zápisem, neplatné číslo, člen bez vlastnictví i stará verze se odmítnou a nic nezapíšou', function (Closure $run, Outcome $outcome, ?string $code) {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    bankRun($owner, AddBankAccount::direct(ACCOUNT, false, companyVersion($company)));
    $version = companyVersion($company);

    $result = $run($company, $owner, $version);

    expect($result->outcome)->toBe($outcome)
        ->and($code === null ? null : $result->rejectionCode(''))->toBe($code)
        ->and(storedAccounts($company))->toHaveCount(1)
        ->and(companyVersion($company))->toBe($version);
})->with([
    'týž účet s nulami zleva' => [fn (Company $c, Actor $o, int $v) => bankRun($o, AddBankAccount::direct('000019-2000145399/0800', true, $v)), Outcome::Rejected, 'bank_account_exists'],
    'neplatné číslo účtu' => [fn (Company $c, Actor $o, int $v) => bankRun($o, AddBankAccount::direct('2000145398/0800', false, $v)), Outcome::Rejected, 'invalid_account_number'],
    'člen, který není vlastník' => [fn (Company $c, Actor $o, int $v) => bankRun(accountOwner($c, 'member'), AddBankAccount::direct(OTHER_ACCOUNT, false, $v)), Outcome::Rejected, 'owner_required'],
    'stará verze firmy' => [fn (Company $c, Actor $o, int $v) => bankRun($o, AddBankAccount::direct(OTHER_ACCOUNT, false, $v - 1)), Outcome::Conflict, null],
]);

it('výchozí účet jde přepnout, stejné přepnutí nic nezmění a účet jiné firmy firma nemá', function () {
    [$company, $other] = Companies::two();
    $owner = accountOwner($company);
    bankRun($owner, AddBankAccount::direct(ACCOUNT, false, companyVersion($company)));
    $added = bankRun($owner, AddBankAccount::direct(OTHER_ACCOUNT, false, companyVersion($company)))->data['bank_account_id'];
    $foreign = bankRun(accountOwner($other), AddBankAccount::direct(ACCOUNT, false, companyVersion($other)))->data['bank_account_id'];
    $version = companyVersion($company);

    expect(bankRun($owner, SetDefaultBankAccount::direct($added, $version))->data)->toBe(['version' => $version + 1])
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => false, 'CZ9106000000000000000123' => true])
        ->and(bankRun($owner, SetDefaultBankAccount::direct($added, $version + 1))->data)->toBe(['version' => $version + 1])
        ->and(CompanyActions::events($company, 'company.default_bank_account'))->toEqual([
            ['type' => 'company.default_bank_account_changed', 'aggregate_id' => $company->id, 'payload' => ['version' => $version + 1, 'bank_account_id' => $added]],
        ])
        ->and(fn () => bankRun($owner, SetDefaultBankAccount::direct($foreign, $version + 1)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => bankRun($owner, SetDefaultBankAccount::direct('není-uuid', $version + 1)))->toThrow(ModelNotFoundException::class);
});

it('přepnutí výchozího členem bez vlastnictví i se starou verzí se odmítne, i na účet, který už výchozí je', function (Closure $run, Outcome $outcome, ?string $code) {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    $default = bankRun($owner, AddBankAccount::direct(ACCOUNT, false, companyVersion($company)))->data['bank_account_id'];
    $other = bankRun($owner, AddBankAccount::direct(OTHER_ACCOUNT, false, companyVersion($company)))->data['bank_account_id'];
    $version = companyVersion($company);

    $result = $run($company, $owner, $version, $default, $other);

    expect($result->outcome)->toBe($outcome)
        ->and($code === null ? null : $result->rejectionCode(''))->toBe($code)
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => true, 'CZ9106000000000000000123' => false])
        ->and(companyVersion($company))->toBe($version)
        ->and(CompanyActions::events($company, 'company.default_bank_account'))->toBe([]);
})->with([
    'člen, který není vlastník' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => bankRun(accountOwner($c, 'member'), SetDefaultBankAccount::direct($x, $v)), Outcome::Rejected, 'owner_required'],
    'stará verze firmy' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => bankRun($o, SetDefaultBankAccount::direct($x, $v - 1)), Outcome::Conflict, null],
    'stará verze na účet, který už výchozí je' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => bankRun($o, SetDefaultBankAccount::direct($d, $v - 1)), Outcome::Conflict, null],
]);

it('databáze odmítne druhý výchozí účet a IBAN, který k číslu nepatří', function (string $sql, string $constraint) {
    $company = Companies::create('Hájek');
    bankRun(accountOwner($company), AddBankAccount::direct(ACCOUNT, false, companyVersion($company)));

    expect(fn () => CompanyActions::run($company, new RunStatement($sql, [$company->id])))->toThrow(QueryException::class, $constraint);
})->with([
    'druhý výchozí' => ["insert into company_bank_accounts (id, company_id, number, bank_code, iban, is_default, created_at, updated_at) values (gen_random_uuid(), ?, '123', '0600', 'CZ9106000000000000000123', true, now(), now())", 'company_bank_accounts_one_default'],
    'IBAN jiného účtu' => ["insert into company_bank_accounts (id, company_id, number, bank_code, iban, created_at, updated_at) values (gen_random_uuid(), ?, '123', '0600', 'CZ6508000000192000145399', now(), now())", 'company_bank_accounts_iban_check'],
    'IBAN se špatnou kontrolní číslicí' => ["insert into company_bank_accounts (id, company_id, number, bank_code, iban, created_at, updated_at) values (gen_random_uuid(), ?, '123', '0600', 'CZ9206000000000000000123', now(), now())", 'company_bank_accounts_iban_mod97_check'],
    'číslo s nulami zleva' => ["insert into company_bank_accounts (id, company_id, number, bank_code, iban, created_at, updated_at) values (gen_random_uuid(), ?, '0123', '0600', 'CZ9106000000000000000123', now(), now())", 'company_bank_accounts_number_check'],
]);

it('výchozí účet jde do snapshotu dodavatele při vystavení, bez účtu je tam null', function () {
    $company = Companies::create('Hájek');
    $without = Issuing::issue($company, ['r1' => Issuing::freeRow()]);
    bankRun(accountOwner($company), AddBankAccount::direct(ACCOUNT, false, companyVersion($company)));
    $with = Issuing::issue($company, ['r1' => Issuing::freeRow()]);

    expect([$without->ok(), $with->ok()])->toBe([true, true])
        ->and(DocumentDrafts::load($company, $without->data['document_id'])->supplier_snapshot['bank_account'])->toBeNull()
        ->and(DocumentDrafts::load($company, $with->data['document_id'])->supplier_snapshot['bank_account'])->toEqual(['number' => ACCOUNT, 'iban' => ACCOUNT_IBAN])
        // Vnořený účet projde kanonickým JSON pečeti i zpět z jsonb: řetěz pečetí sedí.
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('do snapshotu jde výchozí účet, ne první přidaný', function () {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    bankRun($owner, AddBankAccount::direct(ACCOUNT, false, companyVersion($company)));
    bankRun($owner, AddBankAccount::direct(OTHER_ACCOUNT, true, companyVersion($company)));

    $issued = Issuing::issue($company, ['r1' => Issuing::freeRow()]);

    expect($issued->ok())->toBeTrue($issued->reason ?? '')
        ->and(DocumentDrafts::load($company, $issued->data['document_id'])->supplier_snapshot['bank_account'])->toEqual(['number' => OTHER_ACCOUNT, 'iban' => 'CZ9106000000000000000123']);
});

it('bez platného podpisu zařízení účet nepřibude ani se nepřepne výchozí', function (?string $signature) {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    $added = bankRun($owner, AddBankAccount::direct(ACCOUNT, false, companyVersion($company)))->data['bank_account_id'];
    bankRun($owner, AddBankAccount::direct(OTHER_ACCOUNT, false, companyVersion($company)));
    $version = companyVersion($company);

    expect(bankRun($owner, AddBankAccount::direct('2000145399/0800', true, $version), $signature)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(bankRun($owner, SetDefaultBankAccount::direct($added, $version), $signature)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(array_column(storedAccounts($company), 'is_default', 'iban'))->toBe([ACCOUNT_IBAN => true, 'CZ9106000000000000000123' => false])
        ->and(companyVersion($company))->toBe($version);
})->with(['bez podpisu' => [null], 'neplatný podpis' => ['forged']]);

it('platí jen podpis téhož účtu (IBAN), volby a verze firmy klíčem vlastníka', function () {
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    $key = DeviceKey::registeredFor((string) $owner->id);
    $version = companyVersion($company);
    $add = fn (AddBankAccount $signed) => app(Actions::class)->run($owner, AddBankAccount::direct(ACCOUNT, false, $version), signature: $key->sign($signed->signedMessage($owner)));

    expect($add(AddBankAccount::direct(OTHER_ACCOUNT, false, $version))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($add(AddBankAccount::direct(ACCOUNT, true, $version))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($add(AddBankAccount::direct(ACCOUNT, false, $version + 1))->outcome)->toBe(Outcome::RejectedSignature)
        ->and(storedAccounts($company))->toBe([])
        // Podpis váže IBAN, ne zápis: týž účet s nulami zleva je týž podpis.
        ->and($add(AddBankAccount::direct('000019-2000145399/0800', false, $version))->outcome)->toBe(Outcome::Ok)
        ->and(array_column(storedAccounts($company), 'iban'))->toBe([ACCOUNT_IBAN]);
});

it('povolená oblast potvrzení ani podpis nevypne a parťák sám akci jen navrhne', function (bool $granted) {
    GrantedAreas::install($granted);
    $company = Companies::create('Hájek');
    $owner = accountOwner($company);
    $assistant = Actor::assistantFor($company->id, (string) $owner->id);
    $policy = app(RiskPolicy::class);

    foreach ([AddBankAccount::class, SetDefaultBankAccount::class] as $type) {
        expect($policy->decideFor($assistant, $type, [])->verdict)->toBe(Verdict::Propose, $type)
            ->and($policy->decideFor($owner, $type, [])->verdict)->toBe(Verdict::Execute, $type)
            ->and($policy->decideFor(Actor::assistant($company->id), $type, [])->verdict)->toBe(Verdict::Reject, $type)
            ->and($policy->decideFor(Actor::customerLink($company->id, (string) $owner->id), $type, [])->verdict)->toBe(Verdict::Reject, $type);
    }
    expect(AddBankAccount::direct(ACCOUNT, false, 1))->toBeInstanceOf(RequiresSignature::class)->not->toBeInstanceOf(GrantReplacesSignature::class)
        ->and(SetDefaultBankAccount::direct('x', 1))->toBeInstanceOf(RequiresSignature::class)->not->toBeInstanceOf(GrantReplacesSignature::class)
        // Parťák za vlastníka bez podpisu účet nezapíše ani s povolenou oblastí.
        ->and(bankRun($assistant, AddBankAccount::direct(ACCOUNT, false, companyVersion($company)), null)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(storedAccounts($company))->toBe([]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);
