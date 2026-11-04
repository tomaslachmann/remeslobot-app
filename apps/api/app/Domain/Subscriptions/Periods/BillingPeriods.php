<?php

namespace App\Domain\Subscriptions\Periods;

use App\Domain\Actions\Rejection;
use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr období platby (pod {@see SubscriptionsServiceProvider::BILLING_PERIODS}). Období
 * přichází ze vstupu příkazu, proto neznámé období je odmítnutí.
 *
 * @extends NamedRegistry<BillingPeriod>
 */
final class BillingPeriods extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Období platby';
    }

    protected function type(): string
    {
        return BillingPeriod::class;
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_billing_period', "Období platby {$name} neexistuje.");
    }
}
