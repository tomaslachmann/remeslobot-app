<?php

namespace App\Domain\Subscriptions;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Subscriptions\Events\BillingPeriodChosen;
use App\Domain\Subscriptions\Events\SubscriptionStarted;
use App\Domain\Subscriptions\Periods\BillingPeriods;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Domain\Subscriptions\Plans\Plans;
use App\Domain\Subscriptions\PricePoints\PricePointDraw;
use App\Domain\Subscriptions\PricePoints\RandomPricePointDraw;
use Illuminate\Support\ServiceProvider;

/** Modul předplatného (#317): tarify, období platby, los cenového bodu a typy událostí. */
final class SubscriptionsServiceProvider extends ServiceProvider
{
    public const string PLANS = 'subscriptions.plans';

    public const string BILLING_PERIODS = 'subscriptions.billing_periods';

    public function register(): void
    {
        $this->app->tag([AssistantPlan::class], self::PLANS);
        Plans::bind($this->app, self::PLANS);
        $this->app->tag([MonthlyBilling::class, YearlyBilling::class], self::BILLING_PERIODS);
        BillingPeriods::bind($this->app, self::BILLING_PERIODS);
        $this->app->bind(PricePointDraw::class, RandomPricePointDraw::class);

        $this->app->tag([SubscriptionStarted::class, BillingPeriodChosen::class], EventsServiceProvider::TYPES);
    }
}
