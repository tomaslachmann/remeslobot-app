<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\BankAccountRemoved;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Support\Json\CanonicalJson;

/**
 * Odebere firmě bankovní účet (#82). Účet se nemaže, dostane explicitní stav odebraný (`removed_at`): ADR 0038 nezná
 * obecný soft delete a skutečně maže jen koncept a výmaz osobních údajů, odebraný účet není ani jedno. Odebraný účet
 * se nikde nenabízí ({@see BankAccount}), týž účet jde přidat znovu. Vystavené doklady nesou vlastní kopii účtu ve
 * snímku dodavatele ({@see BankAccount::snapshot()}, ADR 0003) a z ní vzniká i QR platba, takže je odebrání nezmění.
 * Změna čísla účtu není samostatná akce: je to přidat nový účet, nastavit ho výchozím a odebrat starý.
 *
 * Výchozí účet jde odebrat, jen když je jediný: firma se pak vrátí do stavu před prvním účtem (bezhotovostní doklad
 * odmítne `bank_account_required`, hotovostní projde). Když má firma další účty, výchozí se neodebere
 * (`bank_account_is_default`): na který účet budou zákazníci platit, určí řemeslník podepsaným
 * {@see SetDefaultBankAccount}, akce ho nevybírá sama.
 *
 * Vždy potvrzení a podpis zařízení, povolení oblasti podpis nenahradí. Zakladatel (22. 11. 2026 v #271) rozhodl podpis
 * u přidání účtu a změny výchozího účtu ({@see AddBankAccount}); u zrušení je podpis převzatý z této akce (#1842)
 * a čeká na rozhodnutí zakladatele.
 *
 * Z rozhovoru ji navrhne Bára kartou `remove_bank_account` (#1558, {@see self::fromApproved()}) a podepsaná je
 * zpráva souhlasu s kartou, stejně jako u {@see AddBankAccount}.
 */
final readonly class RemoveBankAccount implements AlwaysConfirm, ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    /** Kód odmítnutí výchozího účtu, když má firma i jiné účty. */
    public const string IS_DEFAULT = 'bank_account_is_default';

    private function __construct(public string $bankAccountId, public int $expectedVersion, public ?string $approvedMessage = null) {}

    /** Přímé odebrání: zařízení podepisuje obsah akce. */
    public static function direct(string $bankAccountId, int $expectedVersion): self
    {
        return new self($bankAccountId, $expectedVersion);
    }

    /**
     * Odebrání ze schválené karty `remove_bank_account`: vstup i podepsaná zpráva jsou z téhož návrhu; zvenku zprávu
     * souhlasu předat nejde. Vstup ověřil modul příkazu při vzniku karty.
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{bank_account_id: string, expected_version: int} $input */
        $input = $command->input;

        return new self($input['bank_account_id'], $input['expected_version'], $command->signedMessage());
    }

    /** Má firma kromě tohoto účtu jiný živý účet? Jedna definice pro odmítnutí výchozího i text karty zrušení. */
    public static function firmHasOthers(BankAccount $account): bool
    {
        return BankAccount::live()->whereKeyNot($account->id)->exists();
    }

    /**
     * Výchozí účet se neodebere, dokud má firma jiný živý účet: jedno pravidlo pro akci i kartu, která ji navrhuje.
     *
     * @throws Rejection `bank_account_is_default`
     */
    public static function refuseDefault(BankAccount $account): void
    {
        if ($account->is_default && self::firmHasOthers($account)) {
            throw new Rejection(self::IS_DEFAULT, 'Výchozí účet nejde zrušit, dokud je výchozí. Nejdřív nastav výchozí jiný účet.', ['bank_account_id' => $account->id]);
        }
    }

    /**
     * Účet jiné firmy nebo ID, které není UUID, není ničí (HTTP 404, {@see AggregateLookup}).
     *
     * @throws Rejection jen vlastník; `bank_account_is_default`, když je účet výchozí a firma má i jiné účty;
     *                   `bank_account_removed`, když je už odebraný
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        $account = BankAccount::chosen($this->bankAccountId);
        self::refuseDefault($account);
        $account->update(['removed_at' => now(), 'is_default' => false]);
        AggregateVersion::advance($company, $this->expectedVersion);
        $context->record(BankAccountRemoved::class, $company->id, ['version' => $company->version, 'bank_account_id' => $account->id]);

        return ['version' => $company->version];
    }

    /**
     * Podpis váže firmu, účet a verzi firmy: odebrání verzi posune, týž podpis se nedá použít znovu. Ze schválené
     * karty je to zpráva souhlasu s kartou.
     */
    public function signedMessage(Actor $actor): string
    {
        if ($this->approvedMessage !== null) {
            return $this->approvedMessage;
        }

        return CanonicalJson::encode([
            'action' => 'remove_bank_account',
            'company_id' => strtolower($actor->companyId ?? ''),
            'bank_account_id' => strtolower($this->bankAccountId),
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
