<?php

namespace App\Domain\Subscriptions\Gateways;

use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr poskytovatelů plateb (pod {@see SubscriptionsServiceProvider::GATEWAYS}). Jméno
 * poskytovatele je v adrese jeho webhooku; neznámé jméno tam nic nenajde ({@see find()}).
 *
 * @extends NamedRegistry<PaymentGateway>
 */
final class PaymentGateways extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Poskytovatel plateb';
    }

    protected function type(): string
    {
        return PaymentGateway::class;
    }
}
