<?php

namespace App\Domain\Subscriptions\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Subscriptions\Events\SubscriptionStarted;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Periods\BillingPeriods;
use App\Domain\Subscriptions\Plans\Plans;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use App\Support\Database\TransactionLock;

/**
 * Právě jedno předplatné při registraci. Počáteční stav, cenu a minuty určí modul plateb.
 */
final readonly class StartSubscription implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    public function __construct(public string $plan, public string $billingPeriod) {}

    /** Výchozí předplatné nové firmy; tarif a období vybírá jen modul předplatného. */
    public static function forNewCompany(): self
    {
        return new self(SubscriptionsServiceProvider::DEFAULT_PLAN, SubscriptionsServiceProvider::DEFAULT_BILLING_PERIOD);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $plan = app(Plans::class)->get($this->plan);
        $period = app(BillingPeriods::class)->get($this->billingPeriod);
        TransactionLock::acquire('subscriptions', $context->companyId());
        if (Subscription::query()->exists()) {
            throw new Rejection('subscription_exists', 'Firma už předplatné má.');
        }

        $payments = SubscriptionPayments::current();
        $company = LockedAggregate::find(Company::class, $context->companyId());
        $start = now()->toImmutable()->setTimezone($company->timezone->name);
        // První předplatné dokončuje založení firmy v téže transakci. První verze firmy zůstává 1.
        if ($company->mode !== CompanyMode::Reduced) {
            $company->mode = $payments->initialMode();
            $company->save();
        }
        $subscription = Subscription::query()->create([
            'plan' => $plan->name(),
            ...$payments->start($plan, $start, $context->actor->id),
            'currency' => 'CZK',
            'billing_period' => $period->name(),
            'minutes_used_month' => 0,
            'overage_cap' => $plan->defaultOverageCap(),
            'minutes_month_start' => $start,
            'version' => 1,
        ]);
        $context->record(SubscriptionStarted::class, $subscription->id, [
            'plan' => $subscription->plan,
            'price_point' => $subscription->price_point,
            'billing_period' => $subscription->billing_period,
        ]);

        return ['subscription_id' => $subscription->id, 'version' => $subscription->version];
    }
}
