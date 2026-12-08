<?php

namespace App\Domain\Subscriptions\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\CompanyRoles;
use App\Domain\Subscriptions\Events\BillingPeriodChosen;
use App\Domain\Subscriptions\Periods\BillingPeriods;
use App\Domain\Subscriptions\Subscription;

/**
 * Období platby předplatného: měsíc, nebo rok (vize §9). Předplatné smí měnit jen vlastník
 * (CONTEXT: Vlastník). Předplatné jiné firmy je 404.
 */
final readonly class ChooseBillingPeriod implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, WithoutArea
{
    public function __construct(
        public string $subscriptionId,
        public string $billingPeriod,
        public int $expectedVersion,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $period = app(BillingPeriods::class)->get($this->billingPeriod);
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        AggregateVersion::expect($subscription, $this->expectedVersion);
        if ($subscription->billing_period === $period->name()) {
            return ['version' => $subscription->version];
        }

        AggregateVersion::advance($subscription, $this->expectedVersion);
        $subscription->update(['billing_period' => $period->name()]);
        $context->record(BillingPeriodChosen::class, $subscription->id, ['billing_period' => $period->name(), 'version' => $subscription->version]);

        return ['version' => $subscription->version];
    }
}
