<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\Events\PaidTrialEnded;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\Trial\Trial;
use Carbon\CarbonImmutable;

/**
 * Firma, která zaplatila, se po konci zkušebního období vede jako platící (#2496); bez platby přejde do úsporného režimu (#316).
 * Mění jen firmu ve zkušebním období: úsporný režim má jediný přepínač ({@see SwitchReducedMode}) a firma v něm
 * počká, až ji pustí. Podruhé nic nezmění. Zámky bere v pořadí jako platba: předplatné, pak firma.
 */
final readonly class EndPaidTrial implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    public function __construct(public string $subscriptionId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Mezi platící po konci zkušebního období převádí jen systém.');
        }
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        $company = LockedAggregate::find(Company::class, $context->companyId());
        if ($company->mode !== CompanyMode::Trial || ! Trial::endedPaid($subscription, CarbonImmutable::now())) {
            return ['activated' => false];
        }

        AggregateVersion::advance($company, $company->version);
        $company->update(['mode' => CompanyMode::Active]);
        $context->record(PaidTrialEnded::class, $company->id, ['version' => $company->version]);

        return ['activated' => true];
    }
}
