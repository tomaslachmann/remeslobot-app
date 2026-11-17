<?php

namespace App\Domain\Push\Gateways;

use App\Domain\Push\PushGateway;
use App\Domain\Push\PushServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr bran push podle platformy zařízení (pod {@see PushServiceProvider::GATEWAYS}).
 *
 * @extends NamedRegistry<PushGateway>
 */
final class PushGateways extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Brána push';
    }

    protected function type(): string
    {
        return PushGateway::class;
    }
}
