<?php

namespace App\Domain\Subscriptions\Plans;

use App\Domain\Actions\Rejection;
use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr tarifů (pod {@see SubscriptionsServiceProvider::PLANS}). Tarif přichází ze vstupu
 * příkazu, proto neznámý tarif je odmítnutí.
 *
 * @extends NamedRegistry<Plan>
 */
final class Plans extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Tarif';
    }

    protected function type(): string
    {
        return Plan::class;
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_plan', "Tarif {$name} neexistuje.");
    }
}
