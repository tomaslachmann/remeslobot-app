<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\BankAccountAdded;

/**
 * Přidá firmě bankovní účet z českého čísla účtu; IBAN se dopočítá (rozhodnutí zakladatele 22. 11. 2026 v #271).
 * Firma může mít víc účtů. První účet je výchozí vždy, další jen s `$makeDefault`, a výchozí jde do snapshotu
 * dodavatele na dokladu. Účet je údaj firmy pro doklady: smí ho měnit jen vlastník a chrání ho verze firmy.
 *
 * TODO(#271): kde řemeslník účet zadá (seznámení, nastavení, nástroj parťáka), zatím žádné UI ani nástroj nemá.
 */
final readonly class AddBankAccount implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion
{
    public function __construct(public string $accountNumber, public bool $makeDefault, public int $expectedVersion) {}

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
        $context->record(BankAccountAdded::class, $company->id, ['version' => $company->version, 'default' => $default]);

        return ['version' => $company->version, 'bank_account_id' => $created->id, 'default' => $default];
    }
}
