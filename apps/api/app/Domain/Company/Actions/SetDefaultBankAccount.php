<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\DefaultBankAccountChanged;

/**
 * Udělá z účtu firmy výchozí (#271): ten pak jde do snapshotu dodavatele na dalších dokladech, vystavené doklady
 * se nemění. Výchozí je vždy nejvýš jeden. Jiný účet u jedné faktury je věc vystavení, ne téhle akce.
 *
 * TODO(#271): UI ani nástroj parťáka zatím nejsou, stejně jako u {@see AddBankAccount}.
 */
final readonly class SetDefaultBankAccount implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion
{
    public function __construct(public string $bankAccountId, public int $expectedVersion) {}

    /**
     * Účet jiné firmy nebo ID, které není UUID, není ničí (HTTP 404, {@see AggregateLookup}).
     *
     * @throws Rejection jen vlastník
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        $account = AggregateLookup::find(BankAccount::class, $this->bankAccountId);
        if ($account->is_default) {
            return ['version' => $company->version];
        }
        BankAccount::query()->where('is_default', true)->update(['is_default' => false]);
        $account->update(['is_default' => true]);
        AggregateVersion::advance($company, $this->expectedVersion);
        $context->record(DefaultBankAccountChanged::class, $company->id, ['version' => $company->version]);

        return ['version' => $company->version];
    }
}
