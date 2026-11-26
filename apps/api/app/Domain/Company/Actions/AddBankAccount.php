<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\BankAccounts\InvalidAccountNumber;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\BankAccountAdded;
use App\Support\Json\CanonicalJson;

/**
 * Přidá firmě bankovní účet z českého čísla účtu; IBAN se dopočítá (rozhodnutí zakladatele 22. 11. 2026 v #271).
 * Firma může mít víc účtů. První účet je výchozí vždy, další jen s `$makeDefault`, a výchozí jde do snapshotu
 * dodavatele na dokladu. Účet je údaj firmy pro doklady: smí ho měnit jen vlastník a chrání ho verze firmy.
 *
 * Účet určuje, kam zákazníci platí, proto akce vždy chce potvrzení a podpis zařízení (zakladatel 22. 11. 2026 v #271:
 * „Vždy potvrdit + podpis“): parťák ji jen navrhne i s povolenou oblastí, zákazník nikdy, a povolení podpis
 * nenahradí, akce nenese `GrantReplacesSignature` (stejně jako `SendQuote`, ADR 0033).
 *
 * Z rozhovoru ji navrhne Bára kartou `add_bank_account` (#1557): podepsaná je pak zpráva souhlasu s kartou
 * (`$approvedMessage`), takže souhlas nejde přenést na jiný účet ani jinou kartu.
 */
final readonly class AddBankAccount implements AlwaysConfirm, ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature
{
    public function __construct(public string $accountNumber, public bool $makeDefault, public int $expectedVersion, public ?string $approvedMessage = null) {}

    /** @throws Rejection `invalid_account_number`, `bank_account_exists` */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $account = CzechAccountNumber::parse($this->accountNumber);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        // Zámek firmy řadí souběžné zápisy účtů, takže duplikát je odmítnutí, ne chyba unikátu.
        $existing = BankAccount::query()->where('iban', $account->iban->value)->value('id');
        if ($existing !== null) {
            throw new Rejection('bank_account_exists', 'Tenhle účet už firma má.', ['bank_account_id' => $existing]);
        }
        $default = $this->makeDefault || BankAccount::defaultAccount() === null;
        if ($default) {
            BankAccount::query()->where('is_default', true)->update(['is_default' => false]);
        }
        $created = BankAccount::query()->create([...BankAccount::columns($account), 'is_default' => $default]);
        AggregateVersion::advance($company, $this->expectedVersion);
        $context->record(BankAccountAdded::class, $company->id, ['version' => $company->version, 'bank_account_id' => $created->id, 'default' => $default]);

        return ['version' => $company->version, 'bank_account_id' => $created->id, 'default' => $default];
    }

    /**
     * Podpis váže firmu, IBAN účtu, volbu výchozího a verzi firmy, kterou řemeslník viděl: zápis verzi posune,
     * takže týž podpis účet nepřidá podruhé ani po jiné změně údajů firmy. Týž účet jiným zápisem (nuly zleva,
     * mezery) je týž podpis. Neplatné číslo účtu podpis váže, jak bylo zapsané; akce ho pak odmítne. Ze schválené
     * karty je to zpráva souhlasu s kartou.
     */
    public function signedMessage(Actor $actor): string
    {
        if ($this->approvedMessage !== null) {
            return $this->approvedMessage;
        }
        try {
            $account = ['iban' => CzechAccountNumber::parse($this->accountNumber)->iban->value];
        } catch (InvalidAccountNumber) {
            $account = ['account_number' => $this->accountNumber];
        }

        return CanonicalJson::encode([
            'action' => 'add_bank_account',
            'company_id' => strtolower($actor->companyId ?? ''),
            ...$account,
            'make_default' => $this->makeDefault,
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
