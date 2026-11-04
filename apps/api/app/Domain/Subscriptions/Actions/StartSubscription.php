<?php

namespace App\Domain\Subscriptions\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Company;
use App\Domain\Subscriptions\Events\SubscriptionStarted;
use App\Domain\Subscriptions\Periods\BillingPeriods;
use App\Domain\Subscriptions\Plans\Plans;
use App\Domain\Subscriptions\PricePoints\PricePointDraw;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use App\Domain\Subscriptions\Trial\Trial;
use App\Support\Database\TransactionLock;

/**
 * Založí firmě její jediné předplatné při registraci: tarif, cenový bod losem (vize §9),
 * období platby a zkušební období od teď (CONTEXT: Zkušební období). Měsíc minut začíná teď
 * s nulou minut, měsíční strop doplatku je výchozí z tarifu. Druhé předplatné téže firmy odmítne.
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

        $start = now()->toImmutable()->setTimezone(Company::current()->timezone->name);
        // TODO(#318): zkušební období je jen pro veřejný launch (vize-v4.md:424). V pilotu mají
        // všech 10 telefon od prvního dne a platí ruční fakturou (vize-v4.md:423). Dokud jsou
        // platby vypnuté (pilot), firma nesmí na konci zkušebního období spadnout do úsporného
        // režimu a limit minut zkušebního období nesmí pilotní firmu omezit.
        $subscription = Subscription::query()->create([
            'plan' => $plan->name(),
            'price_point' => app(PricePointDraw::class)->draw($plan),
            'currency' => 'CZK',
            'billing_period' => $period->name(),
            'minutes_included' => Trial::MINUTES,
            'minutes_used_month' => 0,
            'overage_cap' => $plan->defaultOverageCap(),
            'minutes_month_start' => $start,
            'trial_ends_at' => Trial::endsAt($start),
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
