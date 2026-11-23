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
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Events\DefaultBankAccountChanged;
use App\Support\Json\CanonicalJson;

/**
 * Udělá z účtu firmy výchozí (#271): ten pak jde do snapshotu dodavatele na dalších dokladech, vystavené doklady
 * se nemění. Výchozí je vždy nejvýš jeden. Jiný účet u jedné faktury je věc vystavení, ne téhle akce.
 *
 * Vždy potvrzení a podpis zařízení, povolení oblasti podpis nenahradí, stejně jako u {@see AddBankAccount}
 * (zakladatel 22. 11. 2026 v #271: „Vždy potvrdit + podpis“).
 *
 * TODO(#303): UI ani nástroj parťáka zatím nejsou, stejně jako u {@see AddBankAccount}.
 */
final readonly class SetDefaultBankAccount implements AlwaysConfirm, ConcernsNoCustomer, CustomerNever, ExpectsVersion, RequiresSignature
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
        $context->record(DefaultBankAccountChanged::class, $company->id, ['version' => $company->version, 'bank_account_id' => $account->id]);

        return ['version' => $company->version];
    }

    /** Podpis váže firmu, účet a verzi firmy: přepnutí verzi posune, týž podpis se nedá použít znovu. */
    public function signedMessage(Actor $actor): string
    {
        return CanonicalJson::encode([
            'action' => 'set_default_bank_account',
            'company_id' => strtolower($actor->companyId ?? ''),
            'bank_account_id' => strtolower($this->bankAccountId),
            'expected_version' => $this->expectedVersion,
        ]);
    }
}
