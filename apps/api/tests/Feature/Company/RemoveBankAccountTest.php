<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Actions\AddBankAccount;
use App\Domain\Company\Actions\RemoveBankAccount;
use App\Domain\Company\Actions\SetDefaultBankAccount;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Totals\PaymentMethod;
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
 * Odebrání bankovního účtu firmy (#82): účet dostane stav odebraný (ADR 0038) a nikde se nenabízí; vystavené doklady
 * nesou vlastní snímek účtu a nezmění se. Výchozí účet jde odebrat jen jako jediný (firma je pak bez účtu jako před
 * prvním); s dalšími účty napřed výchozí jiný. Stejně jako přidání vždy potvrzení a podpis zařízení.
 */

function removalOwner(Company $company, string $role = 'owner'): Actor
{
    $user = Companies::user();
    Companies::addMember($company, $user, $role);

    return Actor::tradesman($company->id, $user->id);
}

/** Akce účtu s podpisem, který test přijme ({@see AcceptSignatures}); skutečný klíč zkouší test podpisu. */
function removalRun(Actor $actor, RemoveBankAccount|AddBankAccount|SetDefaultBankAccount $action, ?string $signature = 'valid'): Result
{
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);

    return app(Actions::class)->run($actor, $action, signature: $signature);
}

/** Přidá účet akcí vlastníka a vrátí jeho ID. */
function removalAdd(Actor $owner, Company $company, string $number, bool $default = false): string
{
    return removalRun($owner, AddBankAccount::direct($number, $default, removalVersion($company)))->data['bank_account_id'];
}

function removalVersion(Company $company): int
{
    return Companies::find($company->id)->version;
}

/** @return array<string, bool> výchozí podle IBAN neodebraných účtů firmy */
function removalAccounts(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('company_bank_accounts')->whereNull('removed_at')->orderBy('iban')->pluck('is_default', 'iban')->all());
}

/** @return list<string> ID odebraných účtů firmy; řádek zůstává se stavem (ADR 0038) */
function removalRemoved(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('company_bank_accounts')->whereNotNull('removed_at')->orderBy('id')->pluck('id')->all());
}

/**
 * Bezhotovostní vystavení nového konceptu s výchozím účtem firmy, jak ho vidí náhled. Bez účtu náhled bezhotovostně
 * sestavit nejde, takže vstup nese hotovostní otisk: vystavení odmítne chybějící účet dřív, než otisk porovná.
 */
function removalIssueCashless(Company $company): Result
{
    $id = Issuing::draft($company, [Issuing::freeRow()]);
    try {
        return Issuing::run($company, Issuing::action($company, $id, payment: Issuing::terms($company, PaymentMethod::Cashless)));
    } catch (Rejection) {
        $cash = Issuing::action($company, $id);

        return Issuing::run($company, IssueDocument::direct($id, $cash->expectedVersion, $cash->payable, $cash->previewDigest, PaymentMethod::Cashless));
    }
}

it('vedlejší účet dostane stav odebraný, verze se posune a událost čísla účtu nenese', function () {
    $company = Companies::create('Hájek');
    $owner = removalOwner($company);
    removalAdd($owner, $company, '19-2000145399/0800');
    $other = removalAdd($owner, $company, '123/0600');
    $version = removalVersion($company);

    $result = removalRun($owner, RemoveBankAccount::direct($other, $version));

    expect($result->data)->toBe(['version' => $version + 1])
        ->and(removalAccounts($company))->toBe([Issuing::ACCOUNT_IBAN => true])
        ->and(removalRemoved($company))->toBe([$other])
        ->and(CompanyActions::events($company, 'company.bank_account_removed'))->toEqual([
            ['type' => 'company.bank_account_removed', 'aggregate_id' => $company->id, 'payload' => ['version' => $version + 1, 'bank_account_id' => $other]],
        ])
        // Odebraný účet se nenabízí: živé účty ho neobsahují, výchozím ho nastavit, zvolit u dokladu ani odebrat
        // znovu nejde (kód, ne 404).
        ->and(CompanyContext::run($company->id, fn () => BankAccount::live()->pluck('iban')->all()))->toBe([Issuing::ACCOUNT_IBAN])
        ->and(removalRun($owner, SetDefaultBankAccount::direct($other, $version + 1))->rejectionCode('none'))->toBe(BankAccount::REMOVED)
        ->and(removalRun($owner, RemoveBankAccount::direct($other, $version + 1))->rejectionCode('none'))->toBe(BankAccount::REMOVED)
        ->and(fn () => Issuing::terms($company, PaymentMethod::Cashless, bankAccountId: $other))->toThrow(Rejection::class, 'odebrala')
        ->and(removalVersion($company))->toBe($version + 1);
});

it('týž účet jde po odebrání přidat znovu, živý duplikát a odebraný výchozí databáze odmítne', function () {
    $company = Companies::create('Hájek');
    $owner = removalOwner($company);
    removalAdd($owner, $company, '19-2000145399/0800');
    $other = removalAdd($owner, $company, '123/0600');
    removalRun($owner, RemoveBankAccount::direct($other, removalVersion($company)));

    $again = removalRun($owner, AddBankAccount::direct('123/0600', false, removalVersion($company)));

    expect($again->ok())->toBeTrue($again->reason ?? '')
        ->and($again->data['bank_account_id'])->not->toBe($other)
        ->and(removalAccounts($company))->toBe([Issuing::ACCOUNT_IBAN => true, Issuing::OTHER_IBAN => false])
        ->and(removalRemoved($company))->toBe([$other])
        ->and(fn () => Issuing::bankAccount($company, Issuing::OTHER_IBAN, default: false))->toThrow(QueryException::class, 'company_bank_accounts_live_iban')
        ->and(fn () => CompanyActions::run($company, new RunStatement('update company_bank_accounts set is_default = false')))->not->toThrow(QueryException::class)
        ->and(fn () => CompanyActions::run($company, new RunStatement('update company_bank_accounts set is_default = true where id = ?', [$other])))->toThrow(QueryException::class, 'company_bank_accounts_removed_not_default_check');
});

it('jediný výchozí účet jde odebrat a vystavení pak dopadne stejně jako před prvním účtem', function () {
    $company = Companies::create('Hájek');
    $owner = removalOwner($company);
    $before = removalIssueCashless($company);
    $account = removalAdd($owner, $company, '19-2000145399/0800');

    $removed = removalRun($owner, RemoveBankAccount::direct($account, removalVersion($company)));
    $after = removalIssueCashless($company);
    $cash = Issuing::issue($company, ['r1' => Issuing::freeRow()]);

    expect($removed->ok())->toBeTrue($removed->reason ?? '')
        ->and(removalAccounts($company))->toBe([])
        ->and([$before->rejectionCode('none'), $after->rejectionCode('none')])->toBe(['bank_account_required', 'bank_account_required'])
        ->and($cash->ok())->toBeTrue($cash->reason ?? '')
        ->and(DocumentDrafts::load($company, $cash->data['document_id'])->supplier_snapshot['bank_account'])->toBeNull();
});

it('vystavený doklad si po odebrání účtu nechá svůj snímek účtu i QR platbu a pečeť sedí', function () {
    $company = Companies::create('Hájek');
    $owner = removalOwner($company);
    $account = removalAdd($owner, $company, '19-2000145399/0800');
    $issued = removalIssueCashless($company);

    removalRun($owner, RemoveBankAccount::direct($account, removalVersion($company)));
    $document = DocumentDrafts::load($company, $issued->data['document_id']);

    expect($issued->ok())->toBeTrue($issued->reason ?? '')
        ->and(removalAccounts($company))->toBe([])
        ->and($document->supplier_snapshot['bank_account'])->toEqual(['number' => '19-2000145399/0800', 'iban' => Issuing::ACCOUNT_IBAN])
        ->and(CompanyContext::run($company->id, fn () => IssuedPayment::of($document))->account?->iban->value)->toBe(Issuing::ACCOUNT_IBAN)
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('výchozí účet vedle dalších, člen bez vlastnictví i stará verze se odmítnou a nic nesmažou', function (Closure $run, Outcome $outcome, ?string $code) {
    $company = Companies::create('Hájek');
    $owner = removalOwner($company);
    $default = removalAdd($owner, $company, '19-2000145399/0800');
    $other = removalAdd($owner, $company, '123/0600');
    $version = removalVersion($company);

    $result = $run($company, $owner, $version, $default, $other);

    expect($result->outcome)->toBe($outcome)
        ->and($code === null ? null : $result->rejectionCode(''))->toBe($code)
        ->and(removalAccounts($company))->toBe([Issuing::ACCOUNT_IBAN => true, Issuing::OTHER_IBAN => false])
        ->and(removalVersion($company))->toBe($version)
        ->and(CompanyActions::events($company, 'company.bank_account_removed'))->toBe([]);
})->with([
    'výchozí, když má firma i jiný účet' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => removalRun($o, RemoveBankAccount::direct($d, $v)), Outcome::Rejected, 'bank_account_is_default'],
    'člen, který není vlastník' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => removalRun(removalOwner($c, 'member'), RemoveBankAccount::direct($x, $v)), Outcome::Rejected, 'owner_required'],
    'stará verze firmy' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => removalRun($o, RemoveBankAccount::direct($x, $v - 1)), Outcome::Conflict, null],
    'bez podpisu' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => removalRun($o, RemoveBankAccount::direct($x, $v), null), Outcome::RejectedSignature, null],
    'neplatný podpis' => [fn (Company $c, Actor $o, int $v, string $d, string $x) => removalRun($o, RemoveBankAccount::direct($x, $v), 'forged'), Outcome::RejectedSignature, null],
]);

it('účet jiné firmy ani ID, které není UUID, firma nemá', function () {
    [$company, $foreign] = Companies::two();
    $owner = removalOwner($company);
    $theirs = removalAdd(removalOwner($foreign), $foreign, '123/0600');

    expect(fn () => removalRun($owner, RemoveBankAccount::direct($theirs, removalVersion($company))))->toThrow(ModelNotFoundException::class)
        ->and(fn () => removalRun($owner, RemoveBankAccount::direct('není-uuid', removalVersion($company))))->toThrow(ModelNotFoundException::class)
        ->and(removalAccounts($foreign))->toBe([Issuing::OTHER_IBAN => true]);
});

it('platí jen podpis téhož účtu a verze firmy klíčem vlastníka', function () {
    $company = Companies::create('Hájek');
    $owner = removalOwner($company);
    // Účty rovnou do tabulky: akce s testovým ověřením podpisu by ho tu nahradila za skutečné.
    $default = Issuing::bankAccount($company);
    $other = Issuing::bankAccount($company, Issuing::OTHER_IBAN, default: false);
    $key = DeviceKey::registeredFor((string) $owner->id);
    $version = removalVersion($company);
    $remove = fn (RemoveBankAccount $signed) => app(Actions::class)->run($owner, RemoveBankAccount::direct($other, $version), signature: $key->sign($signed->signedMessage($owner)));

    expect($remove(RemoveBankAccount::direct($default, $version))->outcome)->toBe(Outcome::RejectedSignature)
        ->and($remove(RemoveBankAccount::direct($other, $version + 1))->outcome)->toBe(Outcome::RejectedSignature)
        ->and(removalAccounts($company))->toHaveCount(2)
        ->and($remove(RemoveBankAccount::direct(strtoupper($other), $version))->outcome)->toBe(Outcome::Ok)
        ->and(removalAccounts($company))->toBe([Issuing::ACCOUNT_IBAN => true]);
});

it('povolená oblast potvrzení ani podpis nevypne a parťák odebrání jen navrhne', function (bool $granted) {
    GrantedAreas::install($granted);
    $company = Companies::create('Hájek');
    $owner = removalOwner($company);
    $assistant = Actor::assistantFor($company->id, (string) $owner->id);
    $policy = app(RiskPolicy::class);
    $account = removalAdd($owner, $company, '19-2000145399/0800');

    expect($policy->decideFor($assistant, RemoveBankAccount::class, [])->verdict)->toBe(Verdict::Propose)
        ->and($policy->decideFor($owner, RemoveBankAccount::class, [])->verdict)->toBe(Verdict::Execute)
        ->and($policy->decideFor(Actor::assistant($company->id), RemoveBankAccount::class, [])->verdict)->toBe(Verdict::Reject)
        ->and($policy->decideFor(Actor::customerLink($company->id, (string) $owner->id), RemoveBankAccount::class, [])->verdict)->toBe(Verdict::Reject)
        ->and(RemoveBankAccount::direct('x', 1))->toBeInstanceOf(RequiresSignature::class)->not->toBeInstanceOf(GrantReplacesSignature::class)
        ->and(removalRun($assistant, RemoveBankAccount::direct($account, removalVersion($company)), null)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(removalAccounts($company))->toBe([Issuing::ACCOUNT_IBAN => true]);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('čtení účtů v aplikaci jde přes živé účty, ne přes holý dotaz modelu', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    $bare = [];
    foreach ($files as $file) {
        preg_match_all('/BankAccount::query\(\)(->\w+)?/', (string) file_get_contents((string) $file), $calls);
        foreach ($calls[1] as $next) {
            // Založení účtu není čtení; jinak čtení začíná `BankAccount::live()` nebo `chosen()`.
            if ($next !== '->create') {
                $bare[] = str_replace(app_path().'/', '', (string) $file).": BankAccount::query(){$next}";
            }
        }
    }

    expect($bare)->toBe([]);
});
