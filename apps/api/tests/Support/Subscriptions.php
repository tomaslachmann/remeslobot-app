<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Subscriptions\Actions\ChooseBillingPeriod;
use App\Domain\Subscriptions\Actions\StartSubscription;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Domain\Subscriptions\Plans\Plan;
use App\Domain\Subscriptions\PricePoints\PricePointDraw;
use App\Domain\Subscriptions\Subscription;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;

/** Předplatné v testech (#317): založení jako při registraci, volba období za vlastníka a čtení. */
final class Subscriptions
{
    public static function start(Company $company, string $plan = AssistantPlan::NAME, string $period = MonthlyBilling::NAME): Result
    {
        return CompanyActions::run($company, new StartSubscription($plan, $period));
    }

    public static function choose(Company $company, User $user, string $subscriptionId, string $period, int $expectedVersion): Result
    {
        return CompanyActions::run($company, new ChooseBillingPeriod($subscriptionId, $period, $expectedVersion), actor: Actor::tradesman($company->id, $user->id));
    }

    public static function of(Company $company): Subscription
    {
        return CompanyContext::run($company->id, fn () => Subscription::query()->sole());
    }

    /** Los vrátí vždy daný cenový bod. */
    public static function drawAlways(int $pricePoint): void
    {
        app()->instance(PricePointDraw::class, new class($pricePoint) implements PricePointDraw
        {
            public function __construct(private int $pricePoint) {}

            public function draw(Plan $plan): int
            {
                return $this->pricePoint;
            }
        });
    }
}
