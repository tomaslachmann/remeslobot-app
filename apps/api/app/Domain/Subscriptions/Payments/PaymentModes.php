<?php

namespace App\Domain\Subscriptions\Payments;

use App\Support\Registry\NamedRegistry;

/** @extends NamedRegistry<SubscriptionPayments> */
final class PaymentModes extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Režim plateb předplatného';
    }

    protected function type(): string
    {
        return SubscriptionPayments::class;
    }
}
